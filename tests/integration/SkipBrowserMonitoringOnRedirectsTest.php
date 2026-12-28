<?php

namespace Tests\Integration {
    use Illuminate\Foundation\Testing\TestCase;

    /**
     * See App\Http\Middleware\SkipBrowserMonitoringOnRedirects. This checks when the agent is told
     * not to inject its script; the injection itself only happens in production.
     */
    final class SkipBrowserMonitoringOnRedirectsTest extends TestCase
    {
        protected function setUp(): void
        {
            parent::setUp();
            config(['abuse.rate_limit_mode' => 'off']);
            $GLOBALS['autorumDisabledCalls'] = 0;
        }

        public function test_redirects_skip_the_browser_script(): void
        {
            $this->get('/')->assertStatus(302);

            $this->assertSame(1, $GLOBALS['autorumDisabledCalls']);
        }

        public function test_pages_keep_the_browser_script(): void
        {
            $this->get('/es/login')->assertStatus(200);

            $this->assertSame(0, $GLOBALS['autorumDisabledCalls']);
        }

        public function test_error_pages_keep_the_browser_script(): void
        {
            $this->get('/this-page-does-not-exist')->assertStatus(404);

            $this->assertSame(0, $GLOBALS['autorumDisabledCalls']);
        }
    }
}

namespace {
    // Stand-in for the New Relic extension, which the dev image doesn't have.
    if (!function_exists('newrelic_disable_autorum')) {
        function newrelic_disable_autorum(): bool
        {
            $GLOBALS['autorumDisabledCalls'] = ($GLOBALS['autorumDisabledCalls'] ?? 0) + 1;

            return true;
        }
    }
}
