<?php

namespace Tests\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use NeoTransposer\Domain\Entity\User;
use NeoTransposer\Domain\ValueObject\NotesRange;

/**
 * The report marks with a ✔ the transposition that worked for the user, or the song title if they did not choose one.
 */
final class AllSongsReportTest extends TestCase
{
    // Its fixtures stay uncommitted, so the acceptance tests running alongside never see them.
    use DatabaseTransactions;

    private const ID_SONG_WITH_NOT_EQUIVALENT = 900301;

    private const ID_SONG_WITHOUT_NOT_EQUIVALENT = 900302;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $idBook = DB::table('book')->where('locale', 'es')->value('id_book');

        $idUser = DB::table('user')->insertGetId([
            'email'        => 'all-songs-report-test@example.com',
            'lowest_note'  => 'A1',
            'highest_note' => 'E3',
            'id_book'      => $idBook,
        ]);
        $this->user = new User('all-songs-report-test@example.com', $idUser, new NotesRange('A1', 'E3'), $idBook);

        $this->insertSong(self::ID_SONG_WITH_NOT_EQUIVALENT, $idBook, 'A2', 'F3', ['Am', 'E', 'C', 'F', 'Dm']);
        $this->insertSong(self::ID_SONG_WITHOUT_NOT_EQUIVALENT, $idBook, 'F#2', 'C3', ['Em', 'Am', 'B7', 'C']);
    }

    /**
     * Codeception ignores the #[DataProvider] attribute, so the annotation is needed.
     *
     * @dataProvider provideFeedback
     *
     * @param  string[]  $expectedMarks
     */
    public function test_what_worked_is_marked(int $idSong, bool $worked, ?string $transposition, array $expectedMarks): void
    {
        $this->insertFeedback($idSong, $worked, $transposition);

        $this->assertSame($expectedMarks, $this->marks($idSong, '/es/all-songs-report'));
        $this->assertSame($expectedMarks, $this->marks($idSong, '/es/all-songs-report?dl=1'), 'downloaded version');
    }

    public static function provideFeedback(): array
    {
        return [
            'worked, none chosen'                    => [self::ID_SONG_WITH_NOT_EQUIVALENT, true, null, ['title']],
            'worked, first chosen'                   => [self::ID_SONG_WITH_NOT_EQUIVALENT, true, 'centered1', ['centered1']],
            'worked, second chosen'                  => [self::ID_SONG_WITH_NOT_EQUIVALENT, true, 'centered2', ['centered2']],
            'worked, not equivalent chosen'          => [self::ID_SONG_WITH_NOT_EQUIVALENT, true, 'notEquivalent', ['notEquivalent']],
            'worked, chosen one no longer exists'    => [self::ID_SONG_WITHOUT_NOT_EQUIVALENT, true, 'notEquivalent', []],
            'did not work'                           => [self::ID_SONG_WITH_NOT_EQUIVALENT, false, null, []],
            'did not work, but has a transposition'  => [self::ID_SONG_WITH_NOT_EQUIVALENT, false, 'centered1', []],
        ];
    }

    /**
     * Codeception ignores the #[DataProvider] attribute, so the annotation is needed.
     *
     * @dataProvider provideTitleTooltips
     */
    public function test_the_tooltip_of_the_title_talks_about_the_song(string $locale, string $tooltip): void
    {
        $idSong = self::ID_SONG_WITH_NOT_EQUIVALENT;
        DB::table('song')->where('id_song', $idSong)
            ->update(['id_book' => DB::table('book')->where('locale', $locale)->value('id_book')]);
        $this->insertFeedback($idSong, true, null);

        $this->withSession(['user' => $this->user])
            ->get("/$locale/all-songs-report")
            ->assertOk()
            ->assertSee('title="' . $tooltip . '"', false);
    }

    public static function provideTitleTooltips(): array
    {
        return [
            ['en', 'You have reported this song as fitting your voice'],
            ['es', 'Has marcado este canto como apropiado para tu voz'],
            ['fr', 'Vous avez indiqué ce chant comme adapté à votre voix'],
            ['it', 'Hai segnato questo canto come adatto alla tua voce'],
            ['pt', 'Você indicou este canto como adequado à sua voz'],
            ['sw', 'Umethibitisha wimbo huu unafaa sauti yako'],
        ];
    }

    public function test_the_assembly_transposition_is_not_listed_so_nothing_is_marked(): void
    {
        $idSong = 900303;
        $this->insertSong($idSong, $this->user->id_book, 'C2', 'C3', ['Am', 'E', 'C']);
        DB::table('song')->where('id_song', $idSong)->update(['people_lowest_note' => 'C2', 'people_highest_note' => 'C3']);
        $this->insertFeedback($idSong, true, 'peopleCompatible');

        $this->assertSame([], $this->marks($idSong, '/es/all-songs-report'));

        // The song does have that transposition: it is only hidden.
        config(['nt.show_people_compatible_in_report' => true]);
        $this->assertSame(['peopleCompatible'], $this->marks($idSong, '/es/all-songs-report'));
    }

    public function test_a_song_without_feedback_is_not_marked(): void
    {
        $this->assertSame([], $this->marks(self::ID_SONG_WITH_NOT_EQUIVALENT, '/es/all-songs-report'));
    }

    /**
     * @return string[] Where the song has a ✔: 'title' or the type of the transposition.
     */
    private function marks(int $idSong, string $url): array
    {
        $html = $this->withSession(['user' => $this->user])->get($url)->assertOk()->getContent();

        $titlePosition = strpos($html, 'Test song ' . $idSong);
        $this->assertNotFalse($titlePosition, 'the test song is not in the report');
        $start = strrpos(substr($html, 0, $titlePosition), '<h2>');
        $songHtml = substr($html, $start, strpos($html, '</ul>', $start) - $start);
        $this->assertStringContainsString('trans-centered1', $songHtml);

        preg_match_all('~<(?:h2|li class="trans-(\w+)[^>]*)>\s*<span class="feedback~', $songHtml, $matches);
        $this->assertSame(substr_count($songHtml, '✔') + substr_count($songHtml, '&#10004;'), count($matches[0]), 'a ✔ is somewhere else');

        return array_map(fn (string $type) => $type ?: 'title', $matches[1]);
    }

    private function insertFeedback(int $idSong, bool $worked, ?string $transposition): void
    {
        DB::table('transposition_feedback')->insert([
            'id_song'           => $idSong,
            'id_user'           => $this->user->id_user,
            'worked'            => $worked,
            'user_lowest_note'  => 'A1',
            'user_highest_note' => 'E3',
            'transposition'     => $transposition,
        ]);
    }

    /**
     * @param  string[]  $chords
     */
    private function insertSong(int $idSong, int $idBook, string $lowest, string $highest, array $chords): void
    {
        DB::table('song')->insert([
            'id_song'             => $idSong,
            'id_book'             => $idBook,
            'title'               => 'Test song ' . $idSong,
            'slug'                => 'test-song-' . $idSong,
            'lowest_note'         => $lowest,
            'highest_note'        => $highest,
            'first_chord_is_tone' => 1,
        ]);

        foreach ($chords as $position => $chord) {
            DB::table('song_chord')->insert(['id_song' => $idSong, 'chord' => $chord, 'position' => $position + 1]);
        }
    }
}
