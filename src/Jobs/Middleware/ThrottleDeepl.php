<?php

namespace Dashed\DashedTranslations\Jobs\Middleware;

use Dashed\DashedTranslations\Classes\TranslationQueueHealth;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Houdt DeepL-jobs binnen de limiet `deepl` en achter de stroomonderbreker.
 *
 * Een tegengehouden job gaat via `holdBack()` van de job zelf terug in de
 * wachtrij, zonder dat `handle()` draait: dus geen foutstatus op de
 * voortgangsrij en (bij jobs met `retryUntil`) geen verbruikte poging.
 */
class ThrottleDeepl
{
    public const LIMITER = 'deepl';

    public const BREAKER_KEY = 'dashed-translations:deepl-breaker';

    public function handle(object $job, callable $next): mixed
    {
        TranslationQueueHealth::beat();

        if (! method_exists($job, 'holdBack') || self::runsSynchronously($job)) {
            return $next($job);
        }

        if (($wait = self::breakerSecondsLeft()) > 0) {
            $job->holdBack($wait);

            return null;
        }

        $limit = RateLimiter::limiter(self::LIMITER)?->__invoke($job);

        if ($limit instanceof Limit && ! $limit instanceof Unlimited) {
            $key = md5(self::LIMITER . $limit->key);

            if (RateLimiter::tooManyAttempts($key, $limit->maxAttempts)) {
                $job->holdBack(max(1, RateLimiter::availableIn($key)));

                return null;
            }

            RateLimiter::hit($key, $limit->decaySeconds);
        }

        return $next($job);
    }

    /**
     * DeepL zei "Too many requests": alle jobs wachten, niet elke job apart.
     */
    public static function trip(): void
    {
        $seconds = (int) config('dashed-translations.deepl.breaker_seconds', 60);

        if ($seconds > 0) {
            Cache::put(self::BREAKER_KEY, now()->addSeconds($seconds)->getTimestamp(), $seconds);
        }
    }

    public static function breakerSecondsLeft(): int
    {
        $until = (int) Cache::get(self::BREAKER_KEY, 0);

        return max(0, $until - now()->getTimestamp());
    }

    public static function reset(): void
    {
        Cache::forget(self::BREAKER_KEY);
        RateLimiter::clear(md5(self::LIMITER . self::LIMITER));
    }

    private static function runsSynchronously(object $job): bool
    {
        return ($job->job ?? null) instanceof SyncJob;
    }
}
