<?php

namespace Dashed\DashedTranslations\Jobs;

use Dashed\DashedCore\Jobs\Concerns\HandlesQueueFailures;
use Dashed\DashedTranslations\Classes\AutomatedTranslation;
use Dashed\DashedTranslations\Jobs\Middleware\ThrottleDeepl;
use Dashed\DashedTranslations\Models\AutomatedTranslationString;
use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class TranslateString implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;
    use HandlesQueueFailures;

    public AutomatedTranslationString $automatedTranslationString;

    /**
     * Override the trait defaults via methods (Laravel reads these and
     * they take precedence over the trait $tries/$timeout properties).
     * This avoids the PHP trait composition conflict that fires when
     * both trait and class declare the same property with different
     * defaults / type hints.
     */
    public function tries(): int
    {
        return 10;
    }

    public function timeout(): int
    {
        return 300;
    }

    /**
     * The number of seconds after which the job's unique lock will be released.
     *
     * @var int
     */
    public $uniqueFor = 3600;

    /**
     * Get the unique ID for the job.
     */
    public function uniqueId(): string
    {
        return $this->automatedTranslationString->id;
    }

    /**
     * Create a new job instance.
     */
    public function __construct(AutomatedTranslationString $automatedTranslationString)
    {
        $this->automatedTranslationString = $automatedTranslationString;

        // Eigen wachtrij, zodat DeepL-werk (en zijn rate limit) mail, checkout en feeds op `default` niet ophoudt.
        // Leeg of null in de config is de standaardwachtrij: de terugval voor een project zonder worker hiervoor.
        if ($queue = config('dashed-translations.queue')) {
            $this->onQueue($queue);
        }
    }

    /**
     * Wachten op de limiter of de stroomonderbreker telt niet als poging: een achterstand van duizenden jobs
     * zou anders na tien rondes allemaal op "mislukt" staan. Met `retryUntil` telt alleen de tijd.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(max(1, (int) config('dashed-translations.deepl.retry_hours', 48)));
    }

    public function middleware(): array
    {
        return [new ThrottleDeepl()];
    }

    /**
     * Zet deze job terug in de wachtrij, na `$seconds` plus een kleine willekeurige spreiding.
     *
     * Een job met `retryUntil` in zijn payload gaat met release() terug en behoudt zijn unieke slot. Een job
     * die vóór deze versie is gedispatcht heeft die niet (alleen `tries`: tien) en zou na tien rondes langs
     * de limiter als mislukt eindigen, dus die krijgt een verse kopie op de ingestelde wachtrij.
     */
    public function holdBack(int $seconds): void
    {
        $seconds = max(1, $seconds) + random_int(0, max(0, (int) config('dashed-translations.deepl.release_spread_seconds', 60)));

        if ($this->job && ! $this->job->hasFailed() && ! $this->job->isDeleted() && $this->job->retryUntil()) {
            $this->release($seconds);

            return;
        }

        $this->requeue($seconds);
    }

    /**
     * Een nieuwe job in plaats van een bestaande: ShouldBeUnique laat een dispatch binnen de draaiende job niet
     * toe, want die houdt zijn eigen slot nog vast. Dat slot gaat dus eerst los. Daardoor valt het slot van de
     * kopie na afloop van deze job ook weg; een dubbele dispatch is dan mogelijk, maar handle() slaat een
     * reeds vertaalde string over.
     */
    protected function requeue(int $seconds): void
    {
        (new UniqueLock(app(CacheRepository::class)))->release($this);

        static::dispatch($this->automatedTranslationString)->delay(now()->addSeconds($seconds));

        $this->job?->delete();
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        try {
            if (! $this->automatedTranslationString->translated) {
                if (is_numeric($this->automatedTranslationString->from_string) || is_bool($this->automatedTranslationString->from_string)) {
                    $this->automatedTranslationString->to_string = $this->automatedTranslationString->from_string;
                } else {
                    $this->automatedTranslationString->to_string = AutomatedTranslation::translate($this->automatedTranslationString->from_string, $this->automatedTranslationString->to_locale, $this->automatedTranslationString->from_locale);
                }
                $this->automatedTranslationString->translated = true;
                $this->automatedTranslationString->save();
            }

            foreach ($this->automatedTranslationString->progress as $automatedTranslationProgress) {
                $automatedTranslationProgress->updateStats();
            }
        } catch (\Exception $exception) {
            $this->failed($exception);
        }
    }

    public function failed($exception)
    {
        if (str($exception->getMessage())->contains('Too many requests')) {
            foreach ($this->automatedTranslationString->progress as $automatedTranslationProgress) {
                $automatedTranslationProgress->status = 'retrying';
                $automatedTranslationProgress->error = 'Opnieuw proberen i.v.m. rate limiting';
                $automatedTranslationProgress->save();
            }

            // Eén keer dichtzetten voor alle jobs, niet elke job apart twee minuten laten wachten.
            ThrottleDeepl::trip();
            $this->holdBack(ThrottleDeepl::breakerSecondsLeft() ?: 120);
        } else {
            foreach ($this->automatedTranslationString->progress as $automatedTranslationProgress) {
                $automatedTranslationProgress->status = 'error';
                $automatedTranslationProgress->error = $exception->getMessage();
                $automatedTranslationProgress->save();
            }
            // Rate-limit retries are expected - skip admin alert in that branch.
            // This else branch is a real terminal failure so notify admins.
            $this->reportFailure($exception);
        }
    }
}
