<?php

namespace Tests\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;

/**
 * Only logged-in users keep a session file. See App\Http\Middleware\ForgetAnonymousSession.
 */
final class ForgetAnonymousSessionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['abuse.rate_limit_mode' => 'off']);
    }

    public function test_a_cookieless_anonymous_hit_leaves_no_session_file(): void
    {
        $this->get('/es/login')->assertStatus(200);

        $this->assertFileDoesNotExist($this->sessionFile());
    }

    public function test_a_guest_browsing_with_a_cookie_leaves_no_session_file_either(): void
    {
        $this->withCookie(config('session.cookie'), 'returning-guest')->get('/es/login')->assertStatus(200);

        $this->assertFileDoesNotExist($this->sessionFile());
    }

    public function test_logging_in_keeps_the_session_file_across_requests(): void
    {
        $this->post('/es/login', ['email' => 'forget-anonymous-session@example.com'])->assertStatus(302);
        $idSession = $this->app['session']->getId();
        $this->assertFileExists($this->sessionFile());

        $this->withCookie(config('session.cookie'), $idSession)->get('/es/user/voice')->assertStatus(200);

        $this->assertSame($idSession, $this->app['session']->getId());
        $this->assertTrue($this->app['session']->get('user')->isLoggedIn());
        $this->assertFileExists($this->sessionFile());
    }

    public function test_logging_out_deletes_the_session_file(): void
    {
        $this->post('/es/login', ['email' => 'forget-anonymous-session@example.com']);
        $idSession = $this->app['session']->getId();

        // The login page logs out.
        $this->withCookie(config('session.cookie'), $idSession)->get('/es/login')->assertStatus(200);

        $this->assertFileDoesNotExist(config('session.files') . '/' . $idSession);
    }

    public function test_a_guest_session_with_a_flash_message_is_kept_for_the_next_request(): void
    {
        // Admin pages use basic auth, so the admin is a guest here; a missing song is flashed.
        $this->withHeader('X-Admin-Bypass', 'local-dev')->get('/admin/edit-song/999999999')->assertStatus(200);

        $this->assertFileExists($this->sessionFile());
    }

    private function sessionFile(): string
    {
        return config('session.files') . '/' . $this->app['session']->getId();
    }
}
