<?php

namespace TmodLoaderManager;

use App\Contracts\Plugins\HasPluginSettings;
use App\Helpers\ProcessEnv;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Panel;
use TmodLoaderManager\Filament\Server\Pages\Mods;

final class TmodLoaderManagerPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'tmodloader-manager';
    }

    public function register(Panel $panel): void
    {
        if ($panel->getId() === 'server') {
            $panel->pages([Mods::class]);
        }
    }

    public function boot(Panel $panel): void {}

    public function getSettingsFormData(): array
    {
        return ['steam_key' => config('tmodloader-manager.steam_key')];
    }

    public function getSettingsForm(): array
    {
        // A value from the environment of the container always wins over the .env file.
        $locked = ProcessEnv::has('TMM_STEAM_KEY') || !$this->environmentIsWritable();

        return [
            TextInput::make('steam_key')
                ->label(trans('tmodloader-manager::strings.config.steam_key'))
                ->helperText(trans('tmodloader-manager::strings.config.'.($locked ? 'locked' : 'steam_key_help')))
                ->password()
                ->revealable()
                ->autocomplete(false)
                ->trim()
                ->regex('/^[0-9a-f]{32}$/iD')
                ->disabled($locked),
        ];
    }

    public function saveSettings(array $data): void
    {
        // A locked field is not submitted.
        if (!array_key_exists('steam_key', $data)) {
            return;
        }

        // The panel swallows exceptions from here, so a failure has to be shown by the plugin.
        $saved = rescue(function () use ($data) {
            $this->writeToEnvironment(['TMM_STEAM_KEY' => (string) $data['steam_key']]);

            return true;
        }, false);

        Notification::make()
            ->title(trans('tmodloader-manager::strings.config.'.($saved ? 'saved' : 'failed')))
            ->status($saved ? 'success' : 'danger')
            ->send();
    }
}
