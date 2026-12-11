<?php

namespace Dashed\DashedTranslations\Classes;

use Dashed\DashedTranslations\Models\AutomatedTranslationString;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Systeemstatus: wacht er vertaalwerk op de eigen wachtrij zonder dat er een worker voor draait?
 *
 * De jobs zetten bij elke oppak een hartslag (`ThrottleDeepl`), ook als de limiter ze meteen weer
 * teruggeeft. Staan er onvertaalde zinnen die al langer wachten dan `STALE_MINUTES` en is er in
 * die tijd geen enkele job opgepakt, dan luistert niemand naar de wachtrij.
 */
class TranslationQueueHealth
{
    public const HEARTBEAT_KEY = 'dashed-translations:queue-heartbeat';

    public const STALE_MINUTES = 15;

    public static function beat(): void
    {
        Cache::put(self::HEARTBEAT_KEY, now()->getTimestamp(), now()->addDay());
    }

    /**
     * @return array<int, array{key: string, label: string, status: string, detail: string}>
     */
    public static function items(): array
    {
        $queue = (string) config('dashed-translations.queue');

        if ($queue === '' || $queue === 'default' || config('queue.default') === 'sync') {
            return [];
        }

        if (! Schema::hasTable((new AutomatedTranslationString())->getTable())) {
            return [];
        }

        $oldest = AutomatedTranslationString::query()->where('translated', false)->min('created_at');

        if (! $oldest || now()->parse($oldest)->gt(now()->subMinutes(self::STALE_MINUTES))) {
            return [];
        }

        $beat = (int) Cache::get(self::HEARTBEAT_KEY, 0);

        if ($beat >= now()->subMinutes(self::STALE_MINUTES)->getTimestamp()) {
            return [];
        }

        return [[
            'key' => 'translations_queue',
            'label' => __('Vertaalwachtrij'),
            'status' => 'warning',
            'detail' => __('Er wachten vertaalzinnen op de wachtrij :queue, maar er is al :minuten minuten geen vertaaljob opgepakt. Voeg een Horizon-supervisor voor die wachtrij toe (zie docs/claude/vertaalqueue.md), of zet DASHED_TRANSLATIONS_QUEUE leeg om de standaardwachtrij te gebruiken.', ['queue' => $queue, 'minuten' => self::STALE_MINUTES]),
        ]];
    }
}
