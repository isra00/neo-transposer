<?php

namespace NeoTransposerTests\Acceptance;

use AcceptanceTester;
use Codeception\Attribute\Examples;
use Codeception\Example;
use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use PHPUnit\Framework\Assert;

class EncourageFeedbackCest
{
    private const BOOK_URLS = [
        'sw' => '/nyimbo-njia-neokatekumenato',
        'es' => '/cantos-camino-neocatecumenal',
        'en' => '/songs-neocatechumenal-way',
        'pt' => '/cantos-caminho-neocatecumenal',
        'it' => '/canti-cammino-neocatecumenale',
        'fr' => '/chants-chemin-neocatechumenal',
    ];

    public function newUserWithManualRangeShouldSeeEncourageFeedbackBanner(AcceptanceTester $I)
    {
        Shared::givenASpanishNewUserWithManualRangeInBookPage($I);
        $I->seeElement('.encourage-feedback');
    }

    public function bannerShouldShowItsPictureNextToTheTextInEveryLanguage(AcceptanceTester $I)
    {
        Shared::givenASpanishNewUserWithManualRangeInBookPage($I);

        foreach (self::BOOK_URLS as $locale => $url) {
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

    #[Examples('#feedback-yes')]
    #[Examples('#feedback-no')]
    public function bannerAfterOneSongShouldShowItsPictureBesideTheTitleAndTheTextInEveryLanguage(AcceptanceTester $I, Example $answer)
    {
        Shared::givenASpanishNewUserWithManualRangeInBookPage($I);
        Shared::whenIGoToNthSongAndClickButton($I, 1, $answer[0]);

        foreach (self::BOOK_URLS as $locale => $url) {
            $I->amOnPage($url);

            // Width of the screen => size of the picture and how much of its width is visible
            foreach ([390 => [100, .7], 1024 => [215, .85]] as $width => [$size, $visible]) {
                $this->setScreenWidth($I, $width);

                $banner = $I->executeJS(<<<'JS'
                    const box = selector => document.querySelector('.encourage-feedback.img-left' + selector).getBoundingClientRect();
                    return {
                        loaded: document.querySelector('.encourage-feedback img').naturalWidth > 0,
                        size: box(' img').height,
                        visible: (box(' img').right - box('').left) / box(' img').width,
                        spaceToTitle: box(' h2').left - box(' img').right,
                        spaceToText: box(' p').left - box(' img').right,
                        spaceBelowText: box('').bottom - box(' p').bottom,
                    };
                JS);

                $where = "in $locale, $width px wide";
                Assert::assertTrue($banner['loaded'], "The picture loads $where");
                Assert::assertEqualsWithDelta($size, $banner['size'], 1, "Size of the picture $where");
                Assert::assertEqualsWithDelta($visible, $banner['visible'], .01, "Visible part of the picture $where");
                Assert::assertEqualsWithDelta(16, $banner['spaceToTitle'], 1, "Space between picture and title $where");
                Assert::assertEqualsWithDelta(16, $banner['spaceToText'], 1, "Space between picture and text $where");
                Assert::assertEqualsWithDelta(16, $banner['spaceBelowText'], 1, "The picture does not make the banner taller $where");
            }
        }
    }

    #[Examples('#feedback-yes')]
    #[Examples('#feedback-no')]
    public function bannerAfterOneSongShouldShowItsPictureBelowTheTextOnVeryNarrowScreensInEveryLanguage(AcceptanceTester $I, Example $answer)
    {
        Shared::givenASpanishNewUserWithManualRangeInBookPage($I);
        Shared::whenIGoToNthSongAndClickButton($I, 1, $answer[0]);

        foreach (self::BOOK_URLS as $locale => $url) {
            $I->amOnPage($url);
            $this->setScreenWidth($I, 280);

            $banner = $I->executeJS(<<<'JS'
                const box = selector => document.querySelector('.encourage-feedback.img-left' + selector).getBoundingClientRect();
                const contentWidth = box('').width - 32;
                return {
                    loaded: document.querySelector('.encourage-feedback img').naturalWidth > 0,
                    titleWidth: box(' h2').width / contentWidth,
                    textWidth: box(' p').width / contentWidth,
                    pictureWidth: box(' img').width / contentWidth,
                    offCentre: (box(' img').left + box(' img').right - box('').left - box('').right) / 2,
                    spaceBelowText: box(' img').top - box(' p').bottom,
                    visible: (box('').bottom - box(' img').top) / box(' img').height,
                };
            JS);

            $where = "in $locale, 280 px wide";
            Assert::assertTrue($banner['loaded'], "The picture loads $where");
            Assert::assertEqualsWithDelta(1, $banner['titleWidth'], .01, "The title takes the full width $where");
            Assert::assertEqualsWithDelta(1, $banner['textWidth'], .01, "The text takes the full width $where");
            Assert::assertEqualsWithDelta(.75, $banner['pictureWidth'], .01, "Width of the picture $where");
            Assert::assertEqualsWithDelta(0, $banner['offCentre'], 1, "The picture is centred $where");
            Assert::assertEqualsWithDelta(16, $banner['spaceBelowText'], 1, "Space between text and picture $where");
            Assert::assertEqualsWithDelta(2 / 3, $banner['visible'], .01, "The banner cuts the last third of the picture $where");
        }
    }

    // The browser is shared, so the next test must not get the screen of this one, even if it failed.
    public function _after(AcceptanceTester $I)
    {
        $this->devTools($I, 'Emulation.clearDeviceMetricsOverride');
    }

    private function setScreenWidth(AcceptanceTester $I, int $width): void
    {
        $this->devTools($I, 'Emulation.setDeviceMetricsOverride', ['width' => $width, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false]);
        $I->waitForJS("return innerWidth === $width && document.readyState === 'complete'", 10);
    }

    // Chrome does not let a window be as narrow as a phone, so the screen is emulated.
    private function devTools(AcceptanceTester $I, string $command, array $parameters = []): void
    {
        $I->executeInSelenium(fn (RemoteWebDriver $browser) => (new ChromeDevToolsDriver($browser))->execute($command, $parameters));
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
