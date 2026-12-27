<?php

namespace TmodLoaderManager;

use App\Enums\ServerState;
use App\Http\Controllers\Api\Remote\Servers\ServerInstallController;
use App\Http\Requests\Api\Remote\InstallationDataRequest;
use App\Models\Server;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\{JsonResponse, Request, Response};
use Illuminate\Support\Facades\DB;

/** Hands our script to Wings while a change loads mods. Every other installation gets the answer of the panel. */
final class InstallController extends ServerInstallController
{
    public function index(Request $request, Server $server): JsonResponse
    {
        // Also refuses nodes that this server does not belong to.
        $response = parent::index($request, $server);
        $operation = $server->status === ServerState::Installing ? null : Operations::active($server->uuid);
        if ($operation?->state !== 'loading') {
            // Wings accepts a reinstallation at once and asks for the script later. If the change ended in between,
            // the script of the egg would install tModLoader again and replace its settings.
            $operation = self::requested($server)?->where('confirmed_at', '>', now()->subMinutes(10))->first();

            return $operation ? self::script($operation, InstallScript::NOTHING) : $response;
        }
        $plan = json_decode($operation->plan, true, flags: JSON_THROW_ON_ERROR);

        return self::script($operation, InstallScript::render($plan['nonce'], array_map(strval(...), array_keys($plan['load']))));
    }

    private static function script(object $operation, string $script): JsonResponse
    {
        DB::table('tmm_operations')->where('id', $operation->id)->update(['fetched_at' => now()]);

        return new JsonResponse([
            'container_image' => InstallScript::IMAGE,
            'entrypoint' => 'bash',
            'script' => $script,
        ]);
    }

    public function store(InstallationDataRequest $request, Server $server): JsonResponse
    {
        // Also answers for a change that was given up, and if Wings could not fetch the script.
        $operation = self::requested($server)?->first();
        if (!$operation || !$server->node->is($request->attributes->get('node'))) {
            return parent::store($request, $server);
        }
        // Only a hint. Whether the mods are there is decided by the report of the script.
        DB::table('tmm_operations')->where('id', $operation->id)->update(['reported_at' => now()]);

        return new JsonResponse([], Response::HTTP_NO_CONTENT);
    }

    /** Changes whose script Wings has not finished yet. An installation started in the panel sets the status, ours does not. */
    private static function requested(Server $server): ?Builder
    {
        return $server->status === ServerState::Installing ? null : DB::table('tmm_operations')->where('server', $server->uuid)
            ->whereNotNull('confirmed_at')->whereNull('reported_at')->latest('id');
    }
}
