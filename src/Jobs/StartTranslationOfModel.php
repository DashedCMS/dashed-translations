<?php

namespace Dashed\DashedTranslations\Jobs;

use Dashed\DashedTranslations\Models\AutomatedTranslationProgress;
use Dashed\DashedTranslations\Models\AutomatedTranslationString;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class StartTranslationOfModel implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public $timeout = 3000;
    public $tries = 10;
    public $model;
    public $fromLocale;
    public $toLocales;
    public $overwriteColumns;
    public ?AutomatedTranslationProgress $automatedTranslationProgress;
    public ?array $automatedTranslationProgresses = [];

    /**
     * Create a new job instance.
     */
    public function __construct(Model $model, string $fromLocale, array $toLocales, array $overwriteColumns = [], ?AutomatedTranslationProgress $automatedTranslationProgress = null)
    {
        $this->model = $model;
        $this->fromLocale = $fromLocale;
        $this->toLocales = $toLocales;
        $this->overwriteColumns = $overwriteColumns;
        $this->automatedTranslationProgress = $automatedTranslationProgress;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $model = $this->model;
        $fromLocale = $this->fromLocale;
        $toLocales = $this->toLocales;
        $overwriteColumns = $this->overwriteColumns;
        $automatedTranslationProgress = $this->automatedTranslationProgress;

        //        try {
        //            $waitMinutes = 0;

        //            $totalStringsToTranslate = 0;
        //        if ($automatedTranslationProgress) {
        //            $automatedTranslationProgress->status = 'in_progress';
        //            $automatedTranslationProgress->total_strings_to_translate = 0;
        //            $automatedTranslationProgress->total_strings_translated = 0;
        //            $automatedTranslationProgress->error = null;
        //            $automatedTranslationProgress->save();
        //        }

        $this->automatedTranslationProgresses = [];

        if (count($toLocales) == 1) {
            if (! $automatedTranslationProgress) {
                $automatedTranslationProgress = AutomatedTranslationProgress::where('model_type', $model::class)
                    ->where('model_id', $model->id)
                    ->where('from_locale', $fromLocale)
                    ->where('to_locale', $toLocales[array_key_first($toLocales)])
                    ->delete();
                //                    ->where('status', '!=', 'finished')
                //                    ->latest()
                //                    ->first();
                //                if (! $automatedTranslationProgress) {
                $automatedTranslationProgress = new AutomatedTranslationProgress();
                $automatedTranslationProgress->model_type = $model::class;
                $automatedTranslationProgress->model_id = $model->id;
                $automatedTranslationProgress->from_locale = $fromLocale;
                $automatedTranslationProgress->to_locale = $toLocales[array_key_first($toLocales)];
                //                }
            }
            $automatedTranslationProgress->status = 'in_progress';
            $automatedTranslationProgress->error = null;
            $automatedTranslationProgress->total_strings_to_translate = 0;
            $automatedTranslationProgress->total_strings_translated = 0;
            $automatedTranslationProgress->save();
            //            $automatedTranslationProgress->strings()->delete();

            $this->automatedTranslationProgresses[$toLocales[array_key_first($toLocales)]] = $automatedTranslationProgress;
        } else {
            foreach ($toLocales as $toLocale) {
                $automatedTranslationProgress = AutomatedTranslationProgress::where('model_type', $model::class)
                    ->where('model_id', $model->id)
                    ->where('from_locale', $fromLocale)
                    ->where('to_locale', $toLocale)
                    ->delete();
                //                    ->where('status', '!=', 'finished')
                //                    ->latest()
                //                    ->first();
                //                if (! $automatedTranslationProgress) {
                $automatedTranslationProgress = new AutomatedTranslationProgress();
                $automatedTranslationProgress->model_type = $model::class;
                $automatedTranslationProgress->model_id = $model->id;
                $automatedTranslationProgress->from_locale = $fromLocale;
                $automatedTranslationProgress->to_locale = $toLocale;
                //                }
                $automatedTranslationProgress->status = 'in_progress';
                $automatedTranslationProgress->error = null;
                $automatedTranslationProgress->total_strings_to_translate = 0;
                $automatedTranslationProgress->total_strings_translated = 0;
                $automatedTranslationProgress->save();
                //                $automatedTranslationProgress->strings()->delete();
                $this->automatedTranslationProgresses[$toLocale] = $automatedTranslationProgress;
            }
        }

        $ignorableColumns = method_exists(cms(), 'ignorableColumnsForTranslations')
            ? cms()->ignorableColumnsForTranslations($model)
            : (array) cms()->builder('ignorableColumnsForTranslations');

        foreach ($model->translatable as $column) {
            // Elke kolom in $translatable is een echte kolom. Een methode met dezelfde naam (MenuItem::name()
            // geeft de weergavenaam) mag hem niet overslaan: de naam van menu-items is daardoor nooit
            // vertaald, alleen de url.
            if (in_array($column, (array) $model->translatable, true) || in_array($column, $overwriteColumns)) {
                if (in_array($column, $ignorableColumns)) {
                    foreach ($toLocales as $locale) {
                        $model->setTranslation($column, $locale, $this->model->getTranslation($column, $fromLocale));
                    }
                    $model->saveQuietly();
                } else {
                    //                    $totalStringsToTranslate++;
                    $textToTranslate = $model->getTranslation($column, $fromLocale);

                    foreach ($toLocales as $locale) {
                        if ($this->automatedTranslationProgresses[$locale] ?? false) {
                            ExtractStringsToTranslate::dispatchSync($model, $column, $textToTranslate, $locale, $fromLocale, [], $this->automatedTranslationProgresses[$locale]);
                        }
                        //                            ->delay(now()->addMinutes($waitMinutes));
                        //                        $waitMinutes++;
                    }
                }
            }
        }

        foreach (AutomatedTranslationString::where('translated', 0)->get() as $string) {
            TranslateString::dispatch($string);
        }

        foreach ($this->automatedTranslationProgresses as $key => $progress) {
            $progress->updateStats();
        }

        ReplaceStringsInModel::dispatch($this->automatedTranslationProgresses[array_key_first($this->automatedTranslationProgresses)]);

        //        if ($model->metadata) {
        //            $translatableMetaColumns = [
        //                'title',
        //                'description',
        //            ];
        //
        //            foreach ($translatableMetaColumns as $column) {
        //                //                    $totalStringsToTranslate++;
        //                $textToTranslate = $model->metadata->getTranslation($column, $fromLocale);
        //                foreach ($toLocales as $locale) {
        //                    ExtractStringsToTranslate::dispatch($model->metadata, $column, $textToTranslate, $locale, $fromLocale, [], $this->automatedTranslationProgresses[$locale]);
        //                    //                            ->delay(now()->addMinutes($waitMinutes));
        //                    //                        $waitMinutes++;
        //                }
        //            }
        //        }
        //
        //        if ($model->customBlocks) {
        //            $translatableCustomBlockColumns = [
        //                'blocks',
        //            ];
        //
        //            foreach ($translatableCustomBlockColumns as $column) {
        //                //                    $totalStringsToTranslate++;
        //                $textToTranslate = $model->customBlocks->getTranslation($column, $fromLocale);
        //                foreach ($toLocales as $locale) {
        //                    ExtractStringsToTranslate::dispatch($model->customBlocks, $column, $textToTranslate, $locale, $fromLocale, [
        //                        'customBlock' => str($model::class . 'Blocks')->explode('\\')->last(),
        //                    ], $this->automatedTranslationProgresses[$locale]);
        //                    //                            ->delay(now()->addMinutes($waitMinutes));
        //                    //                        $waitMinutes++;
        //                }
        //            }
        //        }

        //            foreach ($toLocales as $toLocale) {
        //                $automatedTranslationProgress = AutomatedTranslationProgress::where('model_type', $model::class)
        //                    ->where('model_id', $model->id)
        //                    ->where('from_locale', $fromLocale)
        //                    ->where('to_locale', $toLocale)
        //                    ->latest()
        //                    ->first();
        //                $automatedTranslationProgress->total_strings_to_translate = $totalStringsToTranslate;
        //                $automatedTranslationProgress->save();
        //            }
        //        } catch (\Exception $exception) {
        //            $this->failed($exception);
        //        }
    }

    //    public function failed($exception)
    //    {
    //        $automatedTranslationProgress = $this->automatedTranslationProgresses[array_key_first($this->automatedTranslationProgresses)] ?? $this->automatedTranslationProgress;
    //        if (str($exception->getMessage())->contains('Too many requests')) {
    //            $automatedTranslationProgress->status = 'retrying';
    //            $automatedTranslationProgress->error = 'Opnieuw proberen i.v.m. rate limiting';
    //            $automatedTranslationProgress->save();
    //            StartTranslationOfModel::dispatch($this->model, $this->column, $this->value, $this->toLanguage, $this->fromLanguage, $this->attributes, $automatedTranslationProgress)
    //                ->delay(now()->addMinutes(2));
    //        } else {
    //            $automatedTranslationProgress->status = 'error';
    //            $automatedTranslationProgress->error = $exception->getMessage();
    //            $automatedTranslationProgress->save();
    //        }
    //    }
}
