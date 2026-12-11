<?php

declare(strict_types=1);

namespace Dashed\DashedTranslations\Commands;

use Dashed\DashedCore\Classes\Sites;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedTranslations\Classes\AutomatedTranslation;
use Dashed\DashedTranslations\Classes\Translatables\TranslationStateUpdater;
use Dashed\DashedTranslations\Jobs\TranslateOutdatedJob;
use Illuminate\Console\Command;

class TranslateOutdated extends Command
{
    protected $signature = 'dashed:translate-outdated';

    protected $description = 'Vertaal ontbrekende en verouderde inhoud automatisch (nachtelijke ronde, alleen als de instelling aanstaat)';

    public function handle(): int
    {
        $dispatched = 0;

        // Elke site met de nachtronde aan draait met zijn eigen sleutel en
        // zijn eigen plafond. Inhoud zonder site doet in de eerste ronde mee.
        foreach (Sites::getSites() as $site) {
            $siteId = (string) $site['id'];

            if (! Customsetting::get('auto_translate_outdated', $siteId, null, null, 'default', true)) {
                continue;
            }

            if (! AutomatedTranslation::automatedTranslationsEnabled($siteId)) {
                $this->warn("Geen vertaalprovider actief voor site {$siteId}.");

                continue;
            }

            $limit = max(1, (int) Customsetting::get('auto_translate_max_per_run', $siteId, '200', null, 'default', true));

            TranslateOutdatedJob::dispatch(
                TranslationStateUpdater::toLocales(),
                false,
                $limit,
                siteId: $siteId,
                includeSiteless: $dispatched === 0,
            );
            $dispatched++;
            $this->info("Vertaalronde voor site {$siteId} in de wachtrij gezet (maximaal {$limit} items).");
        }

        if ($dispatched === 0) {
            $this->info('Automatisch bijwerken staat uit.');
        }

        return self::SUCCESS;
    }
}
