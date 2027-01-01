<?php

namespace Tests\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use NeoTransposer\Domain\Entity\User;
use NeoTransposer\Domain\ValueObject\NotesRange;
use NeoTransposer\Domain\ValueObject\UserPerformance;

/**
 * The data about the user that every page sends to Google Analytics.
 */
final class AnalyticsTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'analytics-test@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        // With debug on, the page leaves out the analytics code.
        config(['app.debug' => false]);
    }

    private function logIn(?NotesRange $range): int
    {
        $idUser = DB::table('user')->insertGetId([
            'email'        => self::EMAIL,
            'lowest_note'  => $range?->lowest,
            'highest_note' => $range?->highest,
            'id_book'      => 2,
        ]);

        $this->withSession(['user' => new User(self::EMAIL, $idUser, $range, 2, performance: new UserPerformance(0, 0))]);

        return $idUser;
    }

    private function assertUserProperties(string $score, array $notes, string $html): void
    {
        $this->assertStringContainsString("const performanceScore = $score;", $html);
        $this->assertSame(1, preg_match("/gtag\('set', 'user_properties', \{(.*?)\}\);\s+gtag\('config'/s", $html, $block), 'No user properties before config');
        preg_match_all("/(\w+): '(.*?)'/", $block[1], $properties);

        $this->assertStringContainsString('performance: performanceGroup,', $block[1]);
        $this->assertSame($notes, array_combine($properties[1], $properties[2]));
    }

    private function assertNoIdentity(int $idUser, string $html): void
    {
        $this->assertStringNotContainsString('user_id', $html);
        $this->assertStringNotContainsString(self::EMAIL, $html);
        $this->assertDoesNotMatchRegularExpression("/gtag\([^;]*\b$idUser\b/", $html);
    }

    public function test_a_logged_in_user_sends_performance_and_the_real_notes_but_no_identity(): void
    {
        $idUser = $this->logIn(new NotesRange('A#1', 'E3'));

        $html = $this->get('/es/user/voice')->assertOk()->getContent();

        $this->assertUserProperties('null', ['lowestNote' => 'A#1', 'highestNote' => 'E3'], $html);
        $this->assertStringNotContainsString('dimensions.', $html);
        $this->assertStringContainsString("gtag('event', 'IKnowMyVoiceRange', {'event_category': 'Actions'});", $html);
        $this->assertNoIdentity($idUser, $html);
    }

    public function test_a_user_without_voice_range_sends_a_dash_for_the_notes(): void
    {
        $noNotes = ['lowestNote' => '-', 'highestNote' => '-'];

        // A user who has just registered has no range at all; one read from the DB has an empty one.
        $this->logIn(null);
        $this->assertUserProperties('null', $noNotes, $this->get('/es/user/voice')->assertOk()->getContent());

        session('user')->range = new NotesRange(null, null);
        $this->assertUserProperties('null', $noNotes, $this->get('/es/user/voice')->assertOk()->getContent());
    }

    public function test_the_page_after_giving_feedback_sends_the_updated_performance(): void
    {
        $this->logIn(new NotesRange('A1', 'E3'));

        $idSongs = DB::table('song')->limit(2)->pluck('id_song');

        // First 1 of 1 worked, then 1 of 2.
        foreach ([[1, '1'], [0, '0.5']] as $i => [$worked, $expected]) {
            $this->post('/feedback', ['id_song' => $idSongs[$i], 'worked' => $worked], ['X-Requested-With' => 'XMLHttpRequest'])
                ->assertOk();

            $this->assertUserProperties(
                $expected,
                ['lowestNote' => 'A1', 'highestNote' => 'E3'],
                $this->get('/es/user/voice')->assertOk()->getContent()
            );
        }
    }

    public function test_a_logged_out_visitor_sends_no_data_about_the_user(): void
    {
        $html = $this->get('/es/login')->assertOk()->getContent();

        $this->assertStringContainsString("gtag('config'", $html);
        $this->assertMatchesRegularExpression(
            "/let dimensions = \{\s+colorSchemePref: window\.colorSchemePref,\s+external: ''\s+\};/",
            $html
        );

        foreach (['user_properties', 'performance:', 'lowestNote', 'highestNote', 'user_id'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
    }

    public function test_the_wizard_events_do_not_send_the_user_number(): void
    {
        $idUser = $this->logIn(new NotesRange('C1', 'B4'));

        // The wizard needs songs that the test DB doesn't have, so its views are rendered directly.
        foreach (['wizard_empiric_lowest' => 'LowestFirst', 'wizard_empiric_highest' => 'HighestTooHigh'] as $view => $event) {
            $html = view($view, [
                'song'       => '',
                'song_title' => '',
                'song_key'   => '',
                'song_capo'  => '',
                'show_audio' => false,
                'action_yes' => null,
                'action_no'  => null,
            ])->render();

            $this->assertStringContainsString("gtag('event', '$event', {'event_category': 'WizardError'});", $html);
            $this->assertNoIdentity($idUser, $html);
        }
    }
}
