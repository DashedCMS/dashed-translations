<?php

declare(strict_types=1);

namespace Dashed\DashedTranslations\Jobs;

use Dashed\DashedCore\Models\BackgroundTask;
use Dashed\DashedTranslations\Classes\Translatables\TranslatableRegistry;
use Dashed\DashedTranslations\Classes\Translatables\TranslationStateUpdater;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Nulmeting: loopt alle geregistreerde modellen af en vertrouwt wat al
 * vertaald is. Bestaande stempels blijven staan (zie
 * TranslationStateUpdater::baseline()).
 *
 * Eén job per geregistreerd model in plaats van één job over het hele
 * register: zonder $modelClass waaiert handle() uit naar één dispatch per
 * klasse. Een trage of grote tabel (of een tabel die de gestelde timeout
 * overschrijdt) blokkeert zo de andere modellen niet, en een mislukte klasse
 * is met `queue:retry` los opnieuw te proberen in plaats van de hele
 * nulmeting van voren af aan te moeten doen. Voorheen: één job, timeout 3600,
 * tries 1, over het complete register.
 *
 * De hele nulmeting staat als één taak in het takenicoon van dashed-core:
 * de verdeler maakt hem aan met het aantal modellen als totaal en geeft het
 * id mee, elke job per model telt er een af.
 */
class BaselineTranslationStatesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout = 600;

    public const TASK_TYPE = 'translation-baseline';

    public int $tries = 1;

    public function __construct(public ?string $modelClass = null, public ?int $taskId = null)
    {
    }

    public function handle(): void
    {
        if ($this->modelClass === null) {
            $entries = app(TranslatableRegistry::class)->alles();
            $taskId = $this->beginTask(count($entries));

            foreach ($entries as $entry) {
                self::dispatch($entry->modelClass(), $taskId);
            }

            return;
        }

        $class = $this->modelClass;

        if (! class_exists($class)) {
            $this->advanceTask();

            return;
        }

        if (! Schema::hasTable((new $class())->getTable())) {
            Log::info("Vertaalstatus-nulmeting: tabel van {$class} bestaat niet, overgeslagen.");
            $this->advanceTask();

            return;
        }

        $verwerkt = 0;

        $class::query()->chunkById(200, function ($models) use (&$verwerkt, $class) {
            foreach ($models as $model) {
                rescue(fn () => TranslationStateUpdater::baseline($model), report: true);
                $verwerkt++;
            }

            Log::info("Vertaalstatus-nulmeting: {$class}, {$verwerkt} rijen verwerkt tot nu toe.");
        });

        Log::info("Vertaalstatus-nulmeting klaar voor {$class}: {$verwerkt} rijen.");
        $this->advanceTask();
    }

    /**
     * Een model dat stukloopt zet de hele taak op mislukt, met de klasse erbij:
     * de andere modellen lopen gewoon door, maar de beheerder moet zien dat de
     * nulmeting niet compleet is.
     */
    public function failed(Throwable $e): void
    {
        // Alleen de eigen taak: een losse job zonder taskId (met de hand
        // klaargezet voor één model) hoort een lopende nulmeting niet op
        // mislukt te zetten.
        if ($this->taskId === null || ! class_exists(BackgroundTask::class)) {
            return;
        }

        rescue(function () use ($e) {
            $task = BackgroundTask::query()->whereKey($this->taskId)->active()->first();

            $task?->fail(trim(($this->modelClass ? class_basename($this->modelClass) . ': ' : '') . $e->getMessage()));
        }, report: false);
    }

    /**
     * Achter class_exists, want een oudere dashed-core kent BackgroundTask
     * nog niet. Zonder starter en zonder melding: de nulmeting komt uit een
     * migratie of een commando.
     */
    protected function beginTask(int $total): ?int
    {
        if ($total < 1 || ! class_exists(BackgroundTask::class)) {
            return null;
        }

        return rescue(
            fn () => BackgroundTask::begin(self::TASK_TYPE, __('Vertaalstatus: nulmeting'), $total, notify: false)->getKey(),
            null,
            report: false,
        );
    }

    /**
     * Telt in de database op en niet op het model: de jobs per model lopen
     * naast elkaar op meerdere workers.
     */
    protected function advanceTask(): void
    {
        if ($this->taskId === null || ! class_exists(BackgroundTask::class)) {
            return;
        }

        rescue(function () {
            BackgroundTask::query()->whereKey($this->taskId)->active()->increment('done');

            $task = BackgroundTask::query()->whereKey($this->taskId)->active()->first();

            if ($task && $task->total && $task->done >= $task->total) {
                $task->finish(__(':aantal modellen nagelopen.', ['aantal' => $task->total]));
            }
        }, report: false);
    }
}
