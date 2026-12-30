<?php

namespace Tests\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use NeoTransposer\Domain\Entity\User;
use NeoTransposer\Domain\ValueObject\NotesRange;

/**
 * The report marks with a ✔ the transposition that worked for the user.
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
    public function test_the_transposition_that_worked_is_marked(int $idSong, bool $worked, ?string $transposition, array $expectedMarks): void
    {
        DB::table('transposition_feedback')->insert([
            'id_song'           => $idSong,
            'id_user'           => $this->user->id_user,
            'worked'            => $worked,
            'user_lowest_note'  => 'A1',
            'user_highest_note' => 'E3',
            'transposition'     => $transposition,
        ]);

        $this->assertSame($expectedMarks, $this->markedTranspositions($idSong, '/es/all-songs-report'));
        $this->assertSame($expectedMarks, $this->markedTranspositions($idSong, '/es/all-songs-report?dl=1'), 'downloaded version');
    }

    public static function provideFeedback(): array
    {
        return [
            'worked, none chosen'                    => [self::ID_SONG_WITH_NOT_EQUIVALENT, true, null, ['centered1']],
            'worked, first chosen'                   => [self::ID_SONG_WITH_NOT_EQUIVALENT, true, 'centered1', ['centered1']],
            'worked, second chosen'                  => [self::ID_SONG_WITH_NOT_EQUIVALENT, true, 'centered2', ['centered2']],
            'worked, not equivalent chosen'          => [self::ID_SONG_WITH_NOT_EQUIVALENT, true, 'notEquivalent', ['notEquivalent']],
            'worked, chosen one no longer exists'    => [self::ID_SONG_WITHOUT_NOT_EQUIVALENT, true, 'notEquivalent', []],
            'did not work'                           => [self::ID_SONG_WITH_NOT_EQUIVALENT, false, null, []],
            'did not work, but has a transposition'  => [self::ID_SONG_WITH_NOT_EQUIVALENT, false, 'centered1', []],
        ];
    }

    public function test_a_song_without_feedback_is_not_marked(): void
    {
        $this->assertSame([], $this->markedTranspositions(self::ID_SONG_WITH_NOT_EQUIVALENT, '/es/all-songs-report'));
    }

    /**
     * @return string[] Types of the transpositions of the song that have a ✔.
     */
    private function markedTranspositions(int $idSong, string $url): array
    {
        $html = $this->withSession(['user' => $this->user])->get($url)->assertOk()->getContent();

        $start = strpos($html, 'Test song ' . $idSong);
        $this->assertNotFalse($start, 'the test song is not in the report');
        $songHtml = substr($html, $start, (int) (strpos($html, '</ul>', $start) - $start));
        $this->assertStringContainsString('trans-centered1', $songHtml);

        preg_match_all('~<li class="trans-(\w+)[^>]*>\s*<span class="feedback~', $songHtml, $matches);

        return $matches[1];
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
