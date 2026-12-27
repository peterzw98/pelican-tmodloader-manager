<?php

namespace TmodLoaderManager;

use App\Enums\ServerState;
use App\Http\Controllers\Api\Remote\Servers\ServerInstallController;
use App\Http\Requests\Api\Remote\InstallationDataRequest;
use App\Models\Server;
use Illuminate\Http\{JsonResponse, Request, Response};
use Illuminate\Support\Facades\DB;

/** Hands our script to Wings while a change loads mods. Every other installation gets the answer of the panel. */
final class InstallController extends ServerInstallController
{
    public function index(Request $request, Server $server): JsonResponse
    {
        // Also refuses nodes that this server does not belong to.
        $response = parent::index($request, $server);
        $operation = self::loading($server);
        if (!$operation) {
            return $response;
        }
        $plan = json_decode($operation->plan, true, flags: JSON_THROW_ON_ERROR);
        DB::table('tmm_operations')->where('id', $operation->id)->update(['fetched_at' => now()]);

        return new JsonResponse([
            'container_image' => InstallScript::IMAGE,
            'entrypoint' => 'bash',
            'script' => InstallScript::render($plan['nonce'], array_map(strval(...), array_keys($plan['load']))),
        ]);
    }

    public function store(InstallationDataRequest $request, Server $server): JsonResponse
    {
        // Also answers for a change that was given up while the script was still running.
        $operation = $server->status === ServerState::Installing ? null : DB::table('tmm_operations')->where('server', $server->uuid)
            ->latest('id')->whereNotNull('fetched_at')->whereNull('reported_at')->first();
        if (!$operation || !$server->node->is($request->attributes->get('node'))) {
            return parent::store($request, $server);
        }
        // Only a hint. Whether the mods are there is decided by the report of the script.
        DB::table('tmm_operations')->where('id', $operation->id)->update(['reported_at' => now()]);

        return new JsonResponse([], Response::HTTP_NO_CONTENT);
    }

    /** An installation started in the panel sets the status, ours does not. */
    private static function loading(Server $server): ?object
    {
        $operation = $server->status === ServerState::Installing ? null : Operations::active($server->uuid);

        return $operation?->state === 'loading' ? $operation : null;
    }
}
