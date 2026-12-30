<?php

namespace NeoTransposerTests\Acceptance;

use AcceptanceTester;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

/**
 * Songs are inserted very seldom, and the insertion writes to two tables (song and
 * song_chord) within one transaction. This covers that path end to end: if the chords
 * were lost, or the song row were left orphaned, the transposition page would not print
 * the original chords.
 */
class InsertSongCest
{
    private const CHORDS = ['C', 'G', 'Am', 'F'];

    private string $title;

    public function _before(AcceptanceTester $I)
    {
        $I->haveHttpHeader('X-Admin-Bypass', 'local-dev');
        $this->title = 'Test song ' . uniqid();
    }

    /**
     * Locally the suite runs against the developer's own database, so the inserted song
     * must not be left behind. The app is booted only to reach that same database.
     */
    public function _after(AcceptanceTester $I)
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        $idSongs = DB::table('song')->where('title', $this->title)->pluck('id_song');
        DB::table('song_chord')->whereIn('id_song', $idSongs)->delete();
        DB::table('song')->whereIn('id_song', $idSongs)->delete();
    }

    public function insertedSongShouldBeShownCorrectlyInTransposeSongPage(AcceptanceTester $I)
    {
        $this->whenIFillTheInsertSongForm($I, $this->title);
        Shared::clickAndWaitForNewPage($I, '#submit');
        $I->see('Song inserted', '.notification.success');

        Shared::givenASpanishNewUserWithManualRangeInBookPage($I);

        $I->amOnPage('/transpose/' . str_replace(' ', '-', strtolower($this->title)));
        Shared::removeDebugBar($I);
        $I->see($this->title, 'h1');

        // The page prints several transpositions, all with the same original chords, except
        // the "as-book" one, which prints none.
        $firstTranspositionOriginalChords =
            '(//table[contains(@class, "transposition") and not(contains(@class, "as-book"))])[1]'
            . '//td[@class="original"]';

        // One cell per original chord: proves the song_chord rows were persisted too.
        $I->seeNumberOfElements($firstTranspositionOriginalChords, count(self::CHORDS));

        foreach (self::CHORDS as $chord) {
            $I->see($chord, $firstTranspositionOriginalChords);
        }
    }

    /**
     * A repeated chord violates song_chord's UNIQUE(id_song, chord), so the chord insert
     * fails after the song row has already been written. That is exactly the partial write
     * the transaction exists to prevent: no song must be left behind.
     */
    public function aFailedChordInsertShouldLeaveNoSongBehind(AcceptanceTester $I)
    {
        $this->whenIFillTheInsertSongForm($I, $this->title);

        // Duplicate chords are only rejected by the form's own JS, which runs on typing;
        // setting the value directly is what any client that skips it would send, and the
        // point of the test is that the server survives it.
        $I->executeJS('document.querySelector(\'input[name="chords[3]"]\').value = "C"');
        Shared::clickAndWaitForNewPage($I, '#submit');
        $I->dontSee('Song inserted');

        Shared::givenASpanishNewUserWithManualRangeInBookPage($I);

        $I->amOnPage('/transpose/' . str_replace(' ', '-', strtolower($this->title)));
        $I->seeElement('.error-page');
    }

    public function clearingARepeatedChordShouldLetTheSongBeInserted(AcceptanceTester $I)
    {
        $this->whenIFillTheInsertSongForm($I, $this->title);

        $I->fillField('input[name="chords[4]"]', 'C');
        $I->click('#submit');
        Assert::assertSame('Duplicate chord', $this->chordError($I, 4));
        $I->dontSee('Song inserted');

        $I->pressKey('input[name="chords[4]"]', WebDriverKeys::BACKSPACE);
        Assert::assertSame('', $this->chordError($I, 4));
        Shared::clickAndWaitForNewPage($I, '#submit');
        $I->see('Song inserted', '.notification.success');
    }

    /**
     * In Edit song the chords are not in the first form of the page, so the check has to
     * be proved there too. The song is not saved: it belongs to the database in use.
     */
    public function correctingEitherRepeatedChordShouldClearTheErrorInEditSong(AcceptanceTester $I)
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        $I->amOnPage('/admin/edit-song/' . DB::table('song')->min('id_song'));
        Shared::removeDebugBar($I);

        foreach ([[0, ''], [0, 'F'], [2, ''], [2, 'F']] as [$corrected, $newValue]) {
            // From the last to the first, so that what the song had does not matter.
            for ($position = 9; $position >= 0; $position--) {
                $this->typeChord($I, $position, ['C', 'G', 'C'][$position] ?? '');
            }
            Assert::assertSame('Duplicate chord', $this->chordError($I, 2));

            $this->typeChord($I, $corrected, $newValue);
            Assert::assertSame('', $this->chordError($I, 0));
            Assert::assertSame('', $this->chordError($I, 2));
        }
    }

    /** Types over the chord with the keyboard: fillField('') sends no input event. */
    private function typeChord(AcceptanceTester $I, int $position, string $chord): void
    {
        $I->pressKey(
            'input[name="chords[' . $position . ']"]',
            ...array_fill(0, 8, WebDriverKeys::BACKSPACE),
            ...str_split($chord)
        );
    }

    private function chordError(AcceptanceTester $I, int $position): string
    {
        return $I->executeJS(
            'return document.querySelector(\'input[name="chords[' . $position . ']"]\').validationMessage'
        );
    }

    private function whenIFillTheInsertSongForm(AcceptanceTester $I, string $title): void
    {
        $I->amOnPage('/admin/insert-song');
        Shared::removeDebugBar($I);

        $I->selectOption('#book', 'English');
        $I->fillField('#title', $title);
        $I->fillField('#lowest_note', 'C2');
        $I->fillField('#highest_note', 'C3');
        $I->fillField('#people_lowest_note', 'C2');
        $I->fillField('#people_highest_note', 'C3');

        foreach (self::CHORDS as $position => $chord) {
            $I->fillField('input[name="chords[' . $position . ']"]', $chord);
        }
    }
}
