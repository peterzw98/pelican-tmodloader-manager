<?php

namespace TmodLoaderManager\Providers;

use App\Enums\TablerIcon;
use App\Http\Controllers\Api\Remote\Servers\ServerInstallController;
use App\Models\Subuser;
use App\Services\Servers\ServerConfigurationStructureService;
use Illuminate\Support\Facades\{Artisan, Cache};
use Illuminate\Support\ServiceProvider;
use TmodLoaderManager\{InstallController, LockedConfiguration};

final class TmodLoaderManagerProvider extends ServiceProvider
{
    public function register(): void
    {
        // Extending keeps the lock of other plugins that replace the same class. A second bind would silently drop it.
        $this->app->extend(ServerConfigurationStructureService::class, fn ($inner) => new LockedConfiguration($inner));
        $this->app->bind(ServerInstallController::class, InstallController::class);
    }

    public function boot(): void
    {
        Subuser::registerCustomPermissions('tmodloader', ['mods'], 'tmodloader-manager::strings.permissions', TablerIcon::Tree);
        // Changes are only submitted through the web, so its first request after an update comes before any job.
        if (!$this->app->runningInConsole()) {
            rescue(self::refreshWorkers(...));
        }
    }

    /** Workers keep the old code and settings in memory until they are restarted. */
    public static function refreshWorkers(): void
    {
        $current = hash('sha256', serialize([file_get_contents(dirname(__DIR__, 2).'/plugin.json'), config('tmodloader-manager')]));
        if (Cache::get('tmm:installed') !== $current) {
            Cache::forever('tmm:installed', $current);
            Artisan::call('queue:restart');
        }
    }
}
