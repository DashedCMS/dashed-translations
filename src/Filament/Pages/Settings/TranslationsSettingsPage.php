<?php

namespace Dashed\DashedTranslations\Filament\Pages\Settings;

use Dashed\DashedCore\Classes\Sites;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedCore\Traits\HasSettingsPermission;
use Dashed\DashedTranslations\Classes\AutomatedTranslation;
use Dashed\DashedTranslations\Filament\Resources\TranslationStateResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;

class TranslationsSettingsPage extends Page implements HasSchemas
{
    use \Dashed\DashedCore\Filament\Concerns\TranslatesPageLabels;
    use InteractsWithSchemas;
    use HasSettingsPermission;
    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $title = 'Vertalingen';

    protected string $view = 'dashed-core::settings.pages.default-settings';
    public array $data = [];

    public function mount(): void
    {
        $formData = [];

        foreach (Sites::getSites() as $site) {
            $sid = $site['id'];

            $formData["deepl_translations_enabled_{$sid}"] = (bool) Customsetting::get('deepl_translations_enabled', $sid);
            $formData["deepl_plan_{$sid}"] = Customsetting::get('deepl_plan', $sid, 'free');
            $formData["deepl_api_key_{$sid}"] = Customsetting::get('deepl_api_key', $sid);
            $formData["auto_translate_outdated_{$sid}"] = (bool) Customsetting::get('auto_translate_outdated', $sid);
            $formData["auto_translate_max_per_run_{$sid}"] = (int) Customsetting::get('auto_translate_max_per_run', $sid, 200);
        }

        $this->form->fill($formData);
    }

    public function form(Schema $schema): Schema
    {
        $tabs = [];

        foreach (Sites::getSites() as $site) {
            $sid = $site['id'];

            $tabs[] = Tab::make($sid)
                ->label(ucfirst($site['name']))
                ->schema([
                    Toggle::make("deepl_translations_enabled_{$sid}")
                        ->label(__('DeepL vertalingen'))
                        ->helperText(__('Deze functie is in BETA'))
                        ->reactive(),
                    Select::make("deepl_plan_{$sid}")
                        ->label(__('DeepL plan'))
                        ->options([
                            'free' => __('Free API (api-free.deepl.com)'),
                            'pro' => __('Pro API (api.deepl.com)'),
                        ])
                        ->default('free')
                        ->helperText(__('Free keys eindigen op ":fx". Kies het plan dat hoort bij je sleutel.'))
                        ->required(fn (Get $get) => $get("deepl_translations_enabled_{$sid}"))
                        ->visible(fn (Get $get) => $get("deepl_translations_enabled_{$sid}")),
                    TextInput::make("deepl_api_key_{$sid}")
                        ->label(__('DeepL API key'))
                        ->required(fn (Get $get) => $get("deepl_translations_enabled_{$sid}"))
                        ->visible(fn (Get $get) => $get("deepl_translations_enabled_{$sid}")),
                    Section::make(__('Automatisch bijwerken'))
                        ->description(__('Elke nacht om 03:00 worden ontbrekende en verouderde vertalingen opnieuw door de vertaler gehaald. Handmatig aangepaste vertalingen worden nooit automatisch overschreven; die zet je zelf opnieuw in gang op het scherm Vertaalstatus.'))
                        ->schema([
                            // Deze velden staan in een sectie die verborgen is
                            // zolang DeepL uitstaat. Filament laat een verborgen
                            // component standaard uit getState() vallen, en dat
                            // werkt door naar de kinderen; zonder
                            // dehydratedWhenHidden() op sectie en velden zou
                            // opslaan met DeepL uit de nachtronde en het plafond
                            // stil terugzetten naar de standaard.
                            Toggle::make("auto_translate_outdated_{$sid}")
                                ->label(__('Ontbrekende en verouderde vertalingen \'s nachts automatisch bijwerken'))
                                ->dehydratedWhenHidden(),
                            TextInput::make("auto_translate_max_per_run_{$sid}")
                                ->label(__('Maximaal aantal items per nacht'))
                                ->helperText(__('Beperkt het DeepL-verbruik bij een grote catalogus. Wat niet aan de beurt komt, komt de volgende nacht.'))
                                ->numeric()
                                ->minValue(1)
                                ->default(200)
                                ->required()
                                ->dehydratedWhenHidden(),
                        ])
                        ->visible(fn (Get $get) => $get("deepl_translations_enabled_{$sid}"))
                        ->dehydratedWhenHidden(),
                ]);
        }

        return $schema->schema([
            Tabs::make('Sites')->tabs($tabs),
        ])
            ->statePath('data');
    }

    public function getFormStatePath(): ?string
    {
        return 'data';
    }

    protected function getActions(): array
    {
        return [
            Action::make('translationStates')
                ->label(__('Naar vertaalstatus'))
                ->icon('heroicon-o-clipboard-document-check')
                ->visible(AutomatedTranslation::automatedTranslationsEnabled())
                ->url(TranslationStateResource::getUrl()),
        ];
    }

    /**
     * Schrijft per site de eigen waarden weg. Apart van submit() zodat een
     * test het zonder Livewire kan aanroepen.
     */
    public static function store(array $state): void
    {
        foreach (Sites::getSites() as $site) {
            $sid = $site['id'];

            Customsetting::set('deepl_translations_enabled', (bool) ($state["deepl_translations_enabled_{$sid}"] ?? false), $sid);
            Customsetting::set('deepl_plan', $state["deepl_plan_{$sid}"] ?? 'free', $sid);
            Customsetting::set('deepl_api_key', $state["deepl_api_key_{$sid}"] ?? '', $sid);
            Customsetting::set('auto_translate_outdated', (bool) ($state["auto_translate_outdated_{$sid}"] ?? false), $sid);
            Customsetting::set('auto_translate_max_per_run', (int) ($state["auto_translate_max_per_run_{$sid}"] ?? 200), $sid);
        }
    }

    public function submit()
    {
        static::store($this->form->getState());

        Notification::make()
            ->title(__('De vertaling instellingen zijn opgeslagen'))
            ->success()
            ->send();

        return redirect(TranslationsSettingsPage::getUrl());
    }
}
