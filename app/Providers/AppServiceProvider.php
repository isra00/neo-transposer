<?php

namespace App\Providers;

use App\View\Composers\PageTitleComposer;
use GeoIp2\Database\Reader;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use NeoTransposer\Domain\AdminTasks\CheckMissingTranslations;
use NeoTransposer\Domain\ChordPrinter\ChordPrinter;
use NeoTransposer\Domain\Entity\User;
use NeoTransposer\Domain\GeoIp\GeoIpResolver;
use NeoTransposer\Domain\Repository\AdminMetricsRepository;
use NeoTransposer\Domain\Repository\BookRepository;
use NeoTransposer\Domain\Repository\FeedbackRepository;
use NeoTransposer\Domain\Repository\SongChordRepository;
use NeoTransposer\Domain\Repository\SongRepository;
use NeoTransposer\Domain\Repository\UnhappyUserRepository;
use NeoTransposer\Domain\Repository\UniqueSongRepository;
use NeoTransposer\Domain\Repository\UserRepository;
use NeoTransposer\Infrastructure\AdminMetricsRepositoryMysql;
use NeoTransposer\Infrastructure\BookRepositoryMysql;
use NeoTransposer\Infrastructure\FeedbackRepositoryMysql;
use NeoTransposer\Infrastructure\GeoIpResolverGeoIp2;
use NeoTransposer\Infrastructure\SongChordRepositoryMysql;
use NeoTransposer\Infrastructure\SongRepositoryMysql;
use NeoTransposer\Infrastructure\UnhappyUserRepositoryMysql;
use NeoTransposer\Infrastructure\UniqueSongRepositoryMysql;
use NeoTransposer\Infrastructure\UserRepositoryMysql;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Keep throttle counters out of MySQL (Laravel's default cache store is the DB), so a
        // login flood doesn't add DB writes on top of the ones it already causes.
        config(['cache.limiter' => 'file']);

        $this->app->bind(BookRepository::class, BookRepositoryMysql::class);
        $this->app->bind(SongRepository::class, SongRepositoryMysql::class);
        $this->app->bind(SongChordRepository::class, SongChordRepositoryMysql::class);
        $this->app->bind(UserRepository::class, UserRepositoryMysql::class);
        $this->app->bind(FeedbackRepository::class, FeedbackRepositoryMysql::class);
        $this->app->bind(UnhappyUserRepository::class, UnhappyUserRepositoryMysql::class);
        $this->app->bind(AdminMetricsRepository::class, AdminMetricsRepositoryMysql::class);
        $this->app->bind(UniqueSongRepository::class, UniqueSongRepositoryMysql::class);

        $this->app->bind(CheckMissingTranslations::class, function () {
            return new CheckMissingTranslations(config('nt.languages'));
        });

        $this->app->singleton(GeoIpResolver::class, function (Application $app) {
            return $app->make(GeoIpResolverGeoIp2::class, ['reader' => new Reader(base_path() . '/' . config('nt.mmdb'))]);
        });

        $this->app->bind('factory.ChordPrinter', function () {
            return function ($printer) {
                $printer = ChordPrinter::class . $printer;

                return new $printer();
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {

        View::composer('_base', PageTitleComposer::class);

        $this->configureRateLimiting();

        config(['session.domain' => request()->getHost()]);

        // Cloudflare talks plain HTTP to the origin, so Laravel would generate http:// URLs
        // (redirects, og:url...) that browsers block as mixed content. Force HTTPS if we're in prod.
        if (request()->getHost() === config('nt.canonical_domain')) {
            URL::forceScheme('https');
        }

        $this->initializeSession();
    }

    /**
     * Login and /set-user-data each hit MySQL and create sessions; a single IP looping over
     * them took the server down on 2026-11-21. Limits (config/abuse.php) are generous enough
     * for a group of people logging in together behind one church/home router.
     */
    private function configureRateLimiting(): void
    {
        $windows = ['per_minute' => 60, 'per_hour' => 3600];

        foreach (config('abuse.rate_limits') as $name => $maxPerWindow) {
            RateLimiter::for($name, function (Request $request) use ($name, $maxPerWindow, $windows) {
                // The visitor IP, resolved through the trusted proxies (App\Support\TrustedProxies).
                // Not CF-Connecting-IP: a client bypassing Cloudflare could set that header freely.
                $ip = (string) $request->ip();
                $limits = [];

                foreach ($maxPerWindow as $window => $max) {
                    // Laravel keeps one counter per limiter and key, so each window needs its own key.
                    $limits[] = match (config('abuse.rate_limit_mode')) {
                        'enforce' => (new Limit("$window:$ip", $max, $windows[$window]))
                            ->response(fn (Request $request, array $headers) => self::blocked($name, $window, $max, $ip, $request, $headers)),
                        'shadow'  => self::shadowLimit($name, $window, $max, $windows[$window], $ip, $request),
                        default   => Limit::none(),
                    };
                }

                return $limits;
            });
        }
    }

    /**
     * Counts like the real limit but never blocks: logs once per IP and window when the
     * limit would have kicked in, so we can check for false positives before enforcing.
     */
    private static function shadowLimit(string $name, string $window, int $max, int $decaySeconds, string $ip, Request $request): Limit
    {
        $hits = RateLimiter::hit("shadow:$name:$window:" . sha1($ip), $decaySeconds);

        if ($hits === $max + 1) {
            Log::warning('Rate limit would block', self::logContext($name, $window, $max, $ip, $request));
        }

        return Limit::none();
    }

    /**
     * Logs the first blocked request per IP and window (a flood would otherwise flood the log
     * too), then lets Laravel answer the usual 429, rendered by errors/429.
     */
    private static function blocked(string $name, string $window, int $max, string $ip, Request $request, array $headers): never
    {
        if (RateLimiter::hit("blocked:$name:$window:" . sha1($ip), (int) $headers['Retry-After']) === 1) {
            Log::warning('Rate limit blocked', self::logContext($name, $window, $max, $ip, $request) + ['retry_after' => $headers['Retry-After']]);
        }

        throw new ThrottleRequestsException('Too Many Attempts.', null, $headers);
    }

    private static function logContext(string $name, string $window, int $max, string $ip, Request $request): array
    {
        return [
            'limiter'    => $name,
            'window'     => $window,
            'max'        => $max,
            'ip'         => $ip,
            // Should equal 'ip'; a mismatch means the request didn't come through Cloudflare.
            'cf_ip'      => $request->header('CF-Connecting-IP'),
            'path'       => $request->path(),
            'user_agent' => $request->userAgent(),
        ];
    }

    private function initializeSession(): void
    {
        if (!session('user')) {
            session(['user' => new User()]);
        }
    }
}
