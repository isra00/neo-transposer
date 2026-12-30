<?php

namespace NeoTransposerTests\Acceptance;

use AcceptanceTester;
use PHPUnit\Framework\Assert;

class EncourageFeedbackCest
{
    public function newUserWithManualRangeShouldSeeEncourageFeedbackBanner(AcceptanceTester $I)
    {
        Shared::givenASpanishNewUserWithManualRangeInBookPage($I);
        $I->seeElement('.encourage-feedback');
    }

    public function bannerShouldShowItsPictureNextToTheTextInEveryLanguage(AcceptanceTester $I)
    {
        Shared::givenASpanishNewUserWithManualRangeInBookPage($I);

        $bookUrls = [
            'sw' => '/nyimbo-njia-neokatekumenato',
            'es' => '/cantos-camino-neocatecumenal',
            'en' => '/songs-neocatechumenal-way',
            'pt' => '/cantos-caminho-neocatecumenal',
            'it' => '/canti-cammino-neocatecumenale',
            'fr' => '/chants-chemin-neocatechumenal',
        ];

        foreach ($bookUrls as $locale => $url) {
            $I->amOnPage($url);
            $I->waitForJS('return document.readyState === "complete"', 10);

            $banner = $I->executeJS(<<<'JS'
                const box = selector => document.querySelector('.encourage-feedback' + selector).getBoundingClientRect();
                const picture = document.querySelector('.encourage-feedback img');
                return {
                    src: picture.getAttribute('src'),
                    loaded: picture.naturalWidth > 0,
                    besideText: box(' img').top < box(' p').bottom && box(' img').left >= box(' p').right,
                    insideHeight: box(' img').top >= box('').top && box(' img').bottom <= box('').bottom,
                    spaceBelowText: box('').bottom - box(' .advice').bottom,
                };
            JS);

            Assert::assertStringEndsWith("encourage-feedback-$locale.png", $banner['src']);
            Assert::assertTrue($banner['loaded'], "The picture loads in $locale");
            Assert::assertTrue($banner['besideText'], "The picture is next to the text in $locale");
            Assert::assertTrue($banner['insideHeight'], "The picture does not make the banner taller in $locale");
            Assert::assertLessThan(25, $banner['spaceBelowText'], "No blank space below the text in $locale");
        }
    }

    public function newUserWithManualRangeShouldNotSeeEncourageFeedbackBannerAfterReportingFeedback3Times(AcceptanceTester $I)
    {
        Shared::givenASpanishNewUserWithManualRangeInBookPage($I);

        Shared::whenIGoToNthSongAndClickButton($I, 1, '#feedback-yes');
        Shared::whenIGoToNthSongAndClickButton($I, 2, '#feedback-yes');
        Shared::whenIGoToNthSongAndClickButton($I, 3, '#feedback-yes');

        $I->amOnPage('/cantos-camino-neocatecumenal');
        $I->dontSeeElement('.encourage-feedback');
    }
}
