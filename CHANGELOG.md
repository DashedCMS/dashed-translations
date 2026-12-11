# Changelog

All notable changes to `dashed-translations` will be documented in this file.

## v4.14.0 - 2026-12-11

### Added
- Configbestand `config/dashed-translations.php`: `queue` (standaard `translations`, env `DASHED_TRANSLATIONS_QUEUE`, leeg of null is `default`) en `deepl.*` (aantal per minuut, stroomonderbreker, spreiding, tijdvenster).
- `ThrottleDeepl` als job-middleware op `TranslateString`: limiter `deepl` (standaard 60 per minuut) en een stroomonderbreker die na "Too many requests" alle jobs een minuut laat wachten. Een tegengehouden job gaat terug in de wachtrij zonder poging en zonder foutstatus op de voortgangsrij.
- Systeemstatus-controle `TranslationQueueHealth`: waarschuwt als er vertaalzinnen wachten en er geen worker op de vertaalwachtrij draait.

### Changed
- **Let op:** de standaardwachtrij van `TranslateString` is nu `translations`. Een project heeft daar een worker voor nodig (zie docs/claude/vertaalqueue.md in de root), of zet `DASHED_TRANSLATIONS_QUEUE` leeg.
- `TranslateString` heeft `retryUntil()` (48 uur) in plaats van alleen tien pogingen, zodat wachten op de limiter geen pogingen kost.

### Fixed
- Bij "Too many requests" werd de job opnieuw gedispatcht vanuit zijn eigen `handle()`. Door `ShouldBeUnique` hield de draaiende job dan nog zijn slot vast, dus de nieuwe dispatch werd stilzwijgend weggegooid en bleef de voortgangsrij op "retrying" staan. Nu gaat de job met `release()` terug, of (jobs van vóór deze versie) als verse kopie op de eigen wachtrij.

## v4.13.2 - 2026-12-11

### Added
- `TranslateString` leest de wachtrijnaam uit `config('dashed-translations.queue')`. Een project met duizenden vertaalstrings zet ze zo op een eigen wachtrij, zodat ze mail en checkout niet ophouden (Lovora: 15.000 jobs op `default`, 11-12-2026). Zonder instelling verandert er niets.

## v4.13.1 - 2026-12-11

### Fixed
- De vertaler sloeg een vertaalbare kolom over als het model een methode met dezelfde naam heeft. Daardoor werd de naam van menu-items (`MenuItem::name()`) nooit vertaald, alleen de url. Nu telt elke kolom in `$translatable`.

## v4.13.0 - 2026-12-11

### Changed
- DeepL-instellingen en de nachtelijke vertaalronde per site.

## v4.12.0 - 2026-11-16

### Changed
- Het taakcentrum (het tabje Bezig) toont nu de nulmeting (een mislukt model markeert alleen zijn eigen taak), een rescan met totaal en het klaarzetten van vertalingen en de nachtelijke vertaalronde.

## 4.10.0 - 2026-10-19

- Fix: de vertaalstatus telt een kolom alleen nog als "ontbreekt" wanneer de bron echt vertaalbare tekst bevat. Een leeg rich-text-document (`{type: doc, content: [{type: paragraph}]}`), een blok met alleen id's (`faqs: [1, 2]`), een getal of alleen negeerbare sleutels telt niet meer mee. Zulke kolommen bleven na een geslaagde vertaalronde (nul strings, doel leeg) voor altijd op "Ontbreekt" staan: op rechargehamster.com ging het om ruim 800 Deense productrijen met een lege `description` of `customBlocks`. Na het bijwerken eenmalig `php artisan dashed:translation-states:rescan` draaien. De regel voor negeerbare sleutels staat nu in `IgnorableKeys`, gedeeld door de extractie en de compleetheidstoets.
- Nieuw: items uitsluiten van vertalen. Rij-actie en bulkactie "Niet vertalen" zetten een item voor alle doeltalen op de status "Niet vertalen" (kolom `excluded`, migratie), de vertaalrondes en de knoppen slaan die rijen over, en "Toch vertalen" leidt de status weer uit de inhoud af. Bedoeld voor interne inhoud zoals een fraudemeldingsformulier. Eigen kaart in de statistieken en eigen waarde in het statusfilter.
- Nieuw: filter "Laatst vertaald" op het scherm Vertaalstatus: nog nooit vertaald, ooit vertaald, en een datumbereik.
- Gewijzigd: de statistieken boven het scherm Vertaalstatus zijn één regel per doeltaal met een kolom per status (Ontbreekt, Verouderd, Handmatig aangepast, Vertaald, Niet vertalen, Bezig) in plaats van één kaart per taal en status in een raster van drie breed; elk cijfer blijft klikbaar en zet het status- en taalfilter van de tabel.
- Vereist na uitrol: `php artisan migrate` (kolom `excluded`) en eenmalig `php artisan dashed:translation-states:rescan`.

## 4.9.0 - 2026-10-19

### Changed
- **DeepL-vertalingen in het AI-logboek.** `AutomatedTranslation::translate()` logt per vertaling het aantal tekens, het plan (free/pro) en de geschatte kosten via `AiLogger` uit dashed-ai, als dat pakket aanwezig is.

## 4.8.0 - 2026-10-15

- Engelse vertaling van de beheeromgeving: statische labels vertaalbaar via de i18n-trait, taalbestanden meegeleverd in het pakket.

## 4.7.0 - 2026-09-30

- Sneller: `Translation::get` onthoudt vertalingen per request (scoped `TranslationMemo`, leeg na elke queue-job en elk Octane-request en na opslaan of verwijderen van een vertaling) en kijkt per proces nog maar één keer of de tabel bestaat. Een categoriepagina deed eerder ruim 600 cache-calls alleen voor die check.

## 4.6.1 - 2026-09-24

- Fix: een bestaande vertaling wordt alleen nog hergebruikt als de brontekst byte-exact gelijk is. De tekstkolom vergelijkt zonder hoofdletters en zonder spaties achteraan (`utf8mb4_unicode_ci`), dus een rij voor "Call Credit" bediende ook "Call credit", terwijl het terugschrijven letterlijk vervangt. Zo'n tekst bleef in de brontaal staan tussen wel vertaalde teksten in, zichtbaar als opties van een keuzeveld in verschillende talen door elkaar. Opnieuw vertalen van het betreffende model herstelt de doeltaal.

## 4.6.0 - 2026-09-21

- Nieuw: scherm **Vertaalstatus** (menu Vertalingen, alleen zichtbaar met DeepL aan) met per model en doeltaal de status ontbreekt, vertaald, verouderd of handmatig aangepast, gegroepeerd per soort, met filters op status en taal, een badge Bezig/Fout voor een lopende of mislukte vertaaljob, en rij-, bulk- en twee koptekstacties om opnieuw te vertalen.
- Nieuw: `TranslatableRegistry` waarin pakketten hun vertaalbare modellen aanmelden (`Translatable::make(...)`), tabel `dashed__translation_states` met een vingerafdruk van bron en doel per model, brontaal en doeltaal, en een `saved`/`deleted`-listener die bronwijzigingen markeert.
- Nieuw: nachtelijke ronde `dashed:translate-outdated` (03:00), alleen actief met de instelling "Ontbrekende en verouderde vertalingen 's nachts automatisch bijwerken" aan, met een plafond per nacht (`auto_translate_max_per_run`, standaard 200); handmatig aangepaste vertalingen worden nooit automatisch overschreven.
- Nieuw: `dashed:translation-states:rescan {--baseline}` vergelijkt alle vertaalbare inhoud opnieuw met de laatste stempel en ruimt verweesde statusrijen op (met behoud van rijen die alleen soft-deleted zijn); `--baseline` zet daarna ook de nulmeting in de wachtrij. Een migratie zet die nulmeting bij het uitrollen zelf al in de wachtrij.
- Gewijzigd: de knop "Bulk vertalen" op de instellingenpagina is vervangen door een verwijzing naar het scherm Vertaalstatus.
- Nieuw: `TranslationStarter::start()` vertaalt naast het model ook elk geregistreerd kind dat in de vingerafdruk van de ouder meetelt (formuliervelden, opties van filters en extra's). De rijactie, de bulkactie, de koptekstactie en de nachtronde lopen erdoorheen; zonder dat bleef de status van zo'n ouder op ontbreekt staan terwijl de knop "gestart" meldde.
- Nieuw: de statuskaarten boven het scherm zijn per taal en per status, en een klik zet het status- en taalfilter van de tabel. Zoeken op naam werkt woord voor woord over alle geregistreerde soorten.
- Nieuw: de koptekstactie "Vertaal alles wat ontbreekt of verouderd is" heeft hetzelfde plafond per keer als de nachtronde (`auto_translate_max_per_run`).
- Gewijzigd: alle tellingen en lijsten lezen `TranslationState::scopeInRegister()` in plaats van `whereHasMorph('model', '*')`; een project waar een pakket uit verdwijnt krijgt minder rijen in plaats van een "class not found".
- Gewijzigd: de nulmeting draait als één job per geregistreerd model, los opnieuw te proberen met `queue:retry`.
- Fix: het verwijderen van een kind (een formulierveld bijvoorbeeld) werkt de status van de ouder bij.
- Fix: `ContentFingerprint` slaat een `$translatable`-kolom over die niet in de tabel bestaat, en `ouderVan()` stopt bij de eerste passende registratie in plaats van voor elke registratie een query te doen.
- Vereist na uitrol: `php artisan migrate` (maakt `dashed__translation_states` aan en zet de nulmeting in de wachtrij); de wachtrij moet draaien.

## 4.5.0 - 2026-08-18

- Fix: de door een project ingestelde `ignorableKeysForTranslations` knijpt geen kolommen met gewone inhoud meer leeg. Die lijst beschermt de structuur-sleutels van builder-blokken, maar werd op élke kolom toegepast en matcht op substring. Vrijwel elk project zet er `name` op, dus een repeater die zijn waarden als `[['name' => '...']]` opslaat — de opties van een keuze-veld bijvoorbeeld — leverde geen enkele te vertalen tekst op: de doeltaal bleef leeg en viel terug op de brontaal, ook nadat elke andere kolom al vertaald was.
- Nieuw: een model kan zulke kolommen aanmelden, waarna alleen de vaste structuur-sleutels (`type`, `url`, `icon`, `background`) blijven gelden:

  ```php
  cms()->builder('plainContentColumnsForTranslations', [
      FormField::class => ['options', 'images'],
  ]);
  ```

  De vergelijking gaat via `instanceof`, dus een project dat een Dashed-model uitbreidt erft de registratie van de package. Zonder registratie verandert er niets.

## 4.2.8 - 2026-07-01

- Fix: the first sentence of a translated content block could stay in the source language while the rest of the block translated correctly. A cached translation string that differed from the content by only trailing/leading whitespace was reused on lookup (MySQL's `=` ignores trailing spaces), but the byte-exact `str_replace` write-back in `AutomatedTranslationProgress::recursiveReplace()` then failed to match, so the source text was never overwritten. Whole content nodes are now matched whitespace-insensitively.

## 4.2.5 - 2026-06-03

- Fix: only read a translated `name` in `AutomatedTranslationProgressResource` when the model actually has `name` as a translatable attribute (guard with `isTranslatableAttribute('name')`), avoiding errors on models without a translatable name.
- Chore: tidy import ordering in `DashedTranslationsPlugin` and `AutomatedTranslationStringResource`.

## 4.2.4 - 2026-06-03

- Fix: preserve leading/trailing whitespace around translated strings. DeepL strips edge whitespace, so rich-text nodes split by a mark (e.g. bold) lost the space between them ("you can see the " + **Afzender** rendered as "theAfzender"). `AutomatedTranslation::translate()` now restores the source's exact edge whitespace.

## 4.2.3 - 2026-06-03

- Fix: widen the `error` column on `dashed__automated_translation_progress` from VARCHAR(255) to TEXT. Provider error messages (e.g. DeepL HTTP 403 responses) exceeded 255 chars, so recording a failure crashed with "Data too long for column 'error'" and masked the original error. Run `php artisan migrate` after updating.

## 4.2.2 - 2026-06-03

- Fix: translating builder content no longer throws "Typed property Filament\Schemas\Components\Component::$container must not be accessed before initialization". On Filament v4, `getChildComponents()` lazily builds a Schema that requires a Livewire container, which standalone block definitions don't have. `ExtractStringsToTranslate` and `TranslateValueFromModel` now resolve nested block children via a container-safe `getDefaultChildComponents()`.

## 1.0.0 - 202X-XX-XX

- initial release
