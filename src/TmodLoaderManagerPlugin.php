<?php

namespace TmodLoaderManager;

use Filament\Contracts\Plugin;
use Filament\Panel;
use TmodLoaderManager\Filament\Server\Pages\Mods;

final class TmodLoaderManagerPlugin implements Plugin
{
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
}
