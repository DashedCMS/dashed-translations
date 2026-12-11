<?php

declare(strict_types=1);

namespace Dashed\DashedTranslations\Jobs;

use Dashed\DashedCore\Models\BackgroundTask;
use Dashed\DashedTranslations\Classes\AutomatedTranslation;
use Dashed\DashedTranslations\Classes\Translatables\TranslationStarter;
use Dashed\DashedTranslations\Classes\Translatables\TranslationStateUpdater;
use Dashed\DashedTranslations\Models\AutomatedTranslationProgress;
use Dashed\DashedTranslations\Models\TranslationState;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Throwable;

/**
 * Zet voor elk item dat vertaling nodig heeft één translateModel()-aanroep
 * klaar, met alle doeltalen van dat item gebundeld. Wordt door het scherm
 * (met of zonder handmatig aangepaste items, zonder plafond) en door de
 * nachtelijke ronde (zonder handwerk, met plafond) gebruikt; zo doen knop
 * en cron precies hetzelfde.
 */
class TranslateOutdatedJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    /**
     * @param  array<int, string>  $toLocales
     * @param  array<int, int>|null  $stateIds  Alleen deze statusrijen (selectie in het scherm)
     */
    public function __construct(
        public array $toLocales,
        public bool $includeManual = false,
        public ?int $limit = null,
        public ?array $stateIds = null,
        public ?int $userId = null,
        public ?string $siteId = null,
        public bool $includeSiteless = true,
    ) {
        $this->taskKey = (string) Str::uuid();
    }

    public const TASK_TYPE = 'translations-queue';

    /**
     * Vindt de taak terug in failed(), dat op een verse kopie van de job
     * draait. Een job die van voor deze eigenschap in de wachtrij stond,
     * krijgt er in handle() alsnog een.
     */
    public ?string $taskKey = null;

    /**
     * De nachtelijke ronde loopt per site met de sleutel en het plafond van
     * die site. Inhoud die aan een andere site hangt is dan van die andere
     * ronde; inhoud zonder site doet precies één ronde mee (includeSiteless).
     * Zonder siteId (het scherm, de knop) geldt alles.
     */
    protected function belongsToThisRound(TranslationState $state): bool
    {
        if ($this->siteId === null) {
            return true;
        }

        $modelSite = AutomatedTranslation::siteIdForModel($state->model);

        return $modelSite === null ? $this->includeSiteless : $modelSite === $this->siteId;
    }

    public function handle(): void
    {
        // Het klaarzetten zelf als taak in het takenicoon van dashed-core; het
        // vertalen daarna toont TranslationTaskMirror als "Vertalen". Zonder
        // deze taak was een vastgelopen job (timeout 600, tries 1) nergens te
        // zien. Al vóór de query, zodat ook een fout daarin bij de taak landt.
        $task = $this->beginTask();

        $from = TranslationStateUpdater::fromLocale();
        $statuses = [TranslationState::STATUS_MISSING, TranslationState::STATUS_OUTDATED];

        if ($this->includeManual) {
            $statuses[] = TranslationState::STATUS_MANUAL;
        }

        $query = TranslationState::query()
            // Dezelfde afbakening als het scherm en de statswidget: alleen
            // soorten die nu geregistreerd staan. Zonder dit vreten rijen van
            // een verwijderd pakket het plafond op zonder dat er iets vertaald
            // wordt, en telt de bevestigingsmodal iets anders dan de knop doet.
            ->inRegister()
            ->where('from_locale', $from)
            ->whereIn('to_locale', $this->toLocales)
            ->whereIn('status', $statuses)
            ->orderBy('checked_at')
            ->orderBy('id');

        if ($this->stateIds !== null) {
            $query->whereIn('id', $this->stateIds);
        }

        // Per model bundelen, in volgorde van het langst niet bekeken.
        $perModel = [];

        foreach ($query->cursor() as $state) {
            $key = $state->model_type . '|' . $state->model_id;

            if (! isset($perModel[$key])) {
                if (! $this->belongsToThisRound($state)) {
                    continue;
                }

                if ($this->limit !== null && count($perModel) >= $this->limit) {
                    continue;
                }

                $perModel[$key] = ['state' => $state, 'locales' => []];
            }

            $perModel[$key]['locales'][] = $state->to_locale;
        }

        $task?->progress(0, count($perModel) ?: null);
        $klaargezet = 0;
        $verwerkt = 0;

        foreach ($perModel as $item) {
            // In porties van tien naar de taak, niet per item.
            if (++$verwerkt % 10 === 0) {
                $task?->progress($verwerkt);
            }

            $model = $item['state']->model;

            if (! $model) {
                continue;
            }

            $loopt = AutomatedTranslationProgress::query()
                ->where('model_type', $model::class)
                ->where('model_id', $model->getKey())
                ->whereNotIn('status', ['finished', 'error'])
                ->exists();

            if ($loopt) {
                continue;
            }

            // Via TranslationStarter en niet rechtstreeks via translateModel():
            // die laatste stuurt alleen het model, zijn metadata en zijn
            // customBlocks weg, en laat geregistreerde kinderen als
            // Form->fields onvertaald. Zie TranslationStarter.
            TranslationStarter::start($model, $from, array_values(array_unique($item['locales'])));
            $klaargezet++;
        }

        $task?->finish(__(':aantal items klaargezet voor vertaling, :overgeslagen overgeslagen.', [
            'aantal' => $klaargezet,
            'overgeslagen' => count($perModel) - $klaargezet,
        ]));
    }

    /**
     * Na de enige poging (tries 1), ook bij een time-out.
     */
    public function failed(Throwable $e): void
    {
        if ($this->taskKey === null || ! class_exists(BackgroundTask::class)) {
            return;
        }

        rescue(fn () => BackgroundTask::query()
            ->where('subject_type', self::TASK_TYPE)
            ->where('subject_id', $this->taskKey)
            ->active()
            ->first()
            ?->fail($e), report: false);
    }

    /**
     * Achter class_exists, want een oudere dashed-core kent BackgroundTask
     * nog niet. Een knop in het scherm geeft de beheerder mee, de nachtelijke
     * ronde niet. Zonder eigen melding: de knop meldt zelf dat het loopt, en
     * de vertalingen zelf volgen pas daarna.
     */
    protected function beginTask(): ?BackgroundTask
    {
        if (! class_exists(BackgroundTask::class)) {
            return null;
        }

        $this->taskKey ??= (string) Str::uuid();

        return rescue(function () {
            $task = BackgroundTask::begin(
                self::TASK_TYPE,
                $this->userId !== null ? __('Vertalingen klaarzetten') : __('Nachtelijke vertaalronde klaarzetten'),
                null,
                $this->userId,
                notify: false,
            );

            if ($task->exists) {
                $task->update(['subject_type' => self::TASK_TYPE, 'subject_id' => $this->taskKey]);
            }

            return $task;
        }, null, report: false);
    }
}
