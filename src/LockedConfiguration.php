<?php

namespace TmodLoaderManager;

use App\Models\Server;
use App\Services\Servers\ServerConfigurationStructureService;
use Illuminate\Support\Facades\DB;

/** Wings reads this configuration before every start and refuses suspended servers. The panel itself stays usable. */
final class LockedConfiguration extends ServerConfigurationStructureService
{
    /** The parent constructor is skipped on purpose, because all work is done by the wrapped service. */
    public function __construct(private readonly ServerConfigurationStructureService $inner) {}

    public function handle(Server $server, array $override = []): array
    {
        $configuration = $this->inner->handle($server, $override);
        if ($operation = Operations::active($server->uuid)) {
            $configuration['suspended'] = true;
            if ($operation->state === 'loading') {
                // Servers may be set to skip the script of their egg, but ours has to run.
                $configuration['skip_egg_scripts'] = false;
                if (!app()->runningInConsole()) {
                    DB::table('tmm_operations')->where('id', $operation->id)->update(['confirmed_at' => now()]);
                }
            }
        }

        return $configuration;
    }
}
