<?php

namespace Dashed\DashedTranslations\Classes;

use ChrisKonnertz\DeepLy\DeepLy;
use Dashed\DashedCore\Classes\Sites;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedTranslations\Jobs\ExtractStringsToTranslate;
use Dashed\DashedTranslations\Jobs\StartTranslationOfModel;
use Dashed\DashedTranslations\Models\AutomatedTranslationProgress;
use Illuminate\Database\Eloquent\Model;

class AutomatedTranslation
{
    public const MAX_REQUEST_BYTES = 51200; // 50 KB veilig onder DeepL's per-request grens

    public static function automatedTranslationsEnabled(?string $siteId = null)
    {
        return ! is_null(self::getProvider($siteId));
    }

    /**
     * De vertaalprovider van een site. Zonder site: de actieve site, en als
     * die geen provider heeft de eerste site die er wel een heeft (inhoud
     * zoals een e-mailsjabloon hoort niet bij een site, en een knop moet er
     * dan niet verdwijnen omdat de verkeerde site actief is).
     */
    public static function getProvider(?string $siteId = null): ?array
    {
        if ($siteId !== null) {
            return self::providerForSite($siteId);
        }

        $provider = self::providerForSite(null);

        if ($provider) {
            return $provider;
        }

        foreach (Sites::getSites() as $site) {
            if ($provider = self::providerForSite((string) $site['id'])) {
                return $provider;
            }
        }

        return null;
    }

    protected static function providerForSite(?string $siteId): ?array
    {
        // disableCache: voorkomt dat een long-running queue worker een verouderde
        // sleutel uit zijn process-local runtimeContextCache blijft gebruiken
        // nadat de admin de DeepL-key heeft geroteerd in een ander proces.
        $apiKey = Customsetting::get('deepl_api_key', $siteId, null, null, 'default', true);
        $plan = Customsetting::get('deepl_plan', $siteId, 'free', null, 'default', true);

        if (Customsetting::get('deepl_translations_enabled', $siteId, null, null, 'default', true) && $apiKey) {
            return [
                'provider' => 'deepl',
                'api_key' => $apiKey,
                'plan' => in_array($plan, ['free', 'pro'], true) ? $plan : 'free',
                'site_id' => $siteId,
            ];
        }

        return null;
    }

    /**
     * De site van een model (kolom site_id, of de eerste van site_ids), of
     * null als het model niet aan een site hangt.
     */
    public static function siteIdForModel(?Model $model): ?string
    {
        if (! $model) {
            return null;
        }

        $siteId = $model->getAttribute('site_id');

        if (blank($siteId)) {
            $siteIds = $model->getAttribute('site_ids');
            $siteId = is_array($siteIds) ? (reset($siteIds) ?: null) : null;
        }

        return blank($siteId) ? null : (string) $siteId;
    }

    public static function translate(string $text, string $targetLanguage, string $sourceLanguage, ?string $siteId = null): string
    {
        $provider = self::getProvider($siteId);

        if (! $provider) {
            throw new \Exception('No translation provider enabled');
        }

        if ($provider['provider'] === 'deepl') {
            [$protected, $tokens] = self::protectVariables($text);
            $client = self::deeplyClient($provider['api_key'], $provider['plan']);

            // DeepL rekent per teken van wat er heen gaat; één logregel per
            // vertaling, ook als die in meerdere verzoeken is opgeknipt.
            $log = class_exists(\Dashed\DashedAi\Logging\AiLogger::class)
                ? \Dashed\DashedAi\Logging\AiLogger::begin('deepl', 'translation', [
                    'model' => $provider['plan'],
                    'prompt' => $text,
                    'options' => ['from' => $sourceLanguage, 'to' => $targetLanguage],
                ])->units(mb_strlen($protected), 'characters')
                : null;

            $translated = '';

            try {
                foreach (self::chunkForRequest($protected) as $chunk) {
                    $translated .= $client->translate($chunk, $targetLanguage, $sourceLanguage);
                }
            } catch (\Throwable $e) {
                $log?->fail($e);

                throw $e;
            }

            $translated = self::restoreVariables($translated, $tokens);
            $log?->response($translated)->succeed();

            return self::preserveEdgeWhitespace($text, $translated);
        }

        return $text;
    }

    /**
     * DeepL strips leading/trailing whitespace from its output. Rich-text is
     * split into a separate node per mark (e.g. bold), so a node like
     * "you can see the " comes back as "you can see the" and the following
     * <strong> node glues onto it ("see theAfzender"). Restore the source's
     * exact edge whitespace so adjacent nodes keep their spacing.
     */
    protected static function preserveEdgeWhitespace(string $original, string $translated): string
    {
        if (trim($original) === '') {
            return $original;
        }

        $leading = mb_substr($original, 0, mb_strlen($original) - mb_strlen(ltrim($original)));
        $trailing = mb_substr($original, mb_strlen(rtrim($original)));

        return $leading . trim($translated) . $trailing;
    }

    /**
     * Bouw een DeepLy client met expliciet gekozen endpoint. De vendor-library
     * leidt het endpoint normaal af uit de ":fx"-suffix; wij overschrijven dat
     * zodat de admin het plan (Free vs Pro) handmatig kan kiezen.
     */
    protected static function deeplyClient(string $apiKey, string $plan): DeepLy
    {
        $client = new DeepLy($apiKey);

        $ref = new \ReflectionProperty(DeepLy::class, 'apiBaseUrl');
        $ref->setValue(
            $client,
            $plan === 'pro' ? DeepLy::API_PRO_BASE_URL : DeepLy::API_FREE_BASE_URL
        );

        return $client;
    }

    /**
     * Vervang :varName: tokens door een placeholder die DeepL niet
     * interpreteert. Voorkomt dat dynamische variabelen als :firstName:
     * of :invoiceId: vertaald worden en uiteindelijk niet meer matchen
     * met OrderVariableReplacer en consorten.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    protected static function protectVariables(string $text): array
    {
        $tokens = [];
        $i = 0;

        $protected = preg_replace_callback(
            '/:([a-zA-Z][a-zA-Z0-9_]*):/',
            function (array $match) use (&$tokens, &$i): string {
                $key = '[DTV' . $i . ']';
                $tokens[$key] = $match[0];
                $i++;

                return $key;
            },
            $text
        );

        return [$protected ?? $text, $tokens];
    }

    /**
     * @param  array<string, string>  $tokens
     */
    protected static function restoreVariables(string $text, array $tokens): string
    {
        if (! $tokens) {
            return $text;
        }

        return str_replace(array_keys($tokens), array_values($tokens), $text);
    }

    /**
     * Deel tekst op in stukken die elk onder $maxBytes blijven, zodat één
     * DeepL-request nooit de per-request grootte-limiet (HTTP 413) raakt.
     * Lossless: implode('', chunkForRequest($t)) === $t. Splitst op
     * natuurlijke grenzen en valt alleen als laatste redmiddel terug op een
     * harde byte-split.
     *
     * @return list<string>
     */
    public static function chunkForRequest(string $text, int $maxBytes = self::MAX_REQUEST_BYTES): array
    {
        if (strlen($text) <= $maxBytes) {
            return [$text];
        }

        foreach (["\n\n", "\n", ". ", " "] as $separator) {
            if (! str_contains($text, $separator)) {
                continue;
            }

            // Splits maar behoud de separator aan het eind van elk stuk
            // (behalve het laatste) zodat samenvoegen lossless is.
            $pieces = explode($separator, $text);
            $segments = [];
            foreach ($pieces as $index => $piece) {
                $segments[] = $index < count($pieces) - 1 ? $piece . $separator : $piece;
            }

            $chunks = [];
            $current = '';
            foreach ($segments as $segment) {
                if (strlen($segment) > $maxBytes) {
                    // Eén segment is zelf te groot: flush en recurse dieper.
                    if ($current !== '') {
                        $chunks[] = $current;
                        $current = '';
                    }
                    foreach (self::chunkForRequest($segment, $maxBytes) as $sub) {
                        $chunks[] = $sub;
                    }

                    continue;
                }

                if (strlen($current) + strlen($segment) > $maxBytes) {
                    $chunks[] = $current;
                    $current = '';
                }
                $current .= $segment;
            }
            if ($current !== '') {
                $chunks[] = $current;
            }

            return $chunks;
        }

        // Geen enkele separator aanwezig en nog te groot: harde byte-split.
        return self::splitByLength($text, $maxBytes);
    }

    /**
     * Harde byte-split als laatste redmiddel: knip op <= $maxBytes, maar
     * nooit midden in een UTF-8-teken en nooit binnen een [DTVn]-token.
     *
     * @return list<string>
     */
    private static function splitByLength(string $text, int $maxBytes): array
    {
        $chunks = [];
        $offset = 0;
        $length = strlen($text);

        while ($offset < $length) {
            $size = min($maxBytes, $length - $offset);
            $cut = $offset + $size;

            if ($cut < $length) {
                // 1) Niet midden in een [DTVn]-token knippen.
                $lastOpen = strrpos(substr($text, $offset, $size), '[');
                if ($lastOpen !== false) {
                    $absOpen = $offset + $lastOpen;
                    $close = strpos($text, ']', $absOpen);
                    if ($close !== false && $close >= $cut) {
                        // Token loopt over de knip heen: knip vóór het token,
                        // of als het token aan het begin staat ná het token,
                        // zodat we altijd voortgang boeken.
                        $cut = $absOpen > $offset ? $absOpen : ($close + 1);
                    }
                }

                // 2) Niet midden in een UTF-8-teken knippen: schuif terug
                //    zolang we op een continuation-byte (10xxxxxx) staan.
                while ($cut > $offset + 1 && (ord($text[$cut]) & 0xC0) === 0x80) {
                    $cut--;
                }
            }

            $chunks[] = substr($text, $offset, $cut - $offset);
            $offset = $cut;
        }

        return $chunks;
    }

    public static function translateModel(Model $model, string $fromLocale, array $toLocales, array $overwriteColumns = [], ?AutomatedTranslationProgress $automatedTranslationProgress = null): void
    {
        StartTranslationOfModel::dispatch($model, $fromLocale, $toLocales, $overwriteColumns, $automatedTranslationProgress);

        if ($model->metadata) {
            StartTranslationOfModel::dispatch($model->metadata, $fromLocale, $toLocales, $overwriteColumns, $automatedTranslationProgress);
            //            $translatableMetaColumns = [
            //                'title',
            //                'description',
            //            ];

            //            foreach ($translatableMetaColumns as $column) {
            //                //                    $totalStringsToTranslate++;
            //                $textToTranslate = $model->metadata->getTranslation($column, $fromLocale);
            //                foreach ($toLocales as $locale) {
            //                    ExtractStringsToTranslate::dispatch($model->metadata, $column, $textToTranslate, $locale, $fromLocale, [], $automatedTranslationProgresses[$locale]);
            //                    //                            ->delay(now()->addMinutes($waitMinutes));
            //                    //                        $waitMinutes++;
            //                }
            //            }
        }

        if ($model->customBlocks) {
            StartTranslationOfModel::dispatch($model->customBlocks, $fromLocale, $toLocales, $overwriteColumns, $automatedTranslationProgress);
            //            $translatableCustomBlockColumns = [
            //                'blocks',
            //            ];

            //            foreach ($translatableCustomBlockColumns as $column) {
            //                //                    $totalStringsToTranslate++;
            //                $textToTranslate = $model->customBlocks->getTranslation($column, $fromLocale);
            //                foreach ($toLocales as $locale) {
            //                    ExtractStringsToTranslate::dispatch($model->customBlocks, $column, $textToTranslate, $locale, $fromLocale, [
            //                        'customBlock' => str($model::class . 'Blocks')->explode('\\')->last(),
            //                    ], $automatedTranslationProgresses[$locale]);
            //                    //                            ->delay(now()->addMinutes($waitMinutes));
            //                    //                        $waitMinutes++;
            //                }
            //            }
        }
    }
}
