<?php

namespace TmodLoaderManager;

use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Http;

/** Wings refuses to start a server until it has read the configuration again, so this is repeated until the node confirms it. */
final class Unlock implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;
    public int $backoff = 30;

    /** @param  int  $start  Time until which the server is started afterwards. Later nobody expects it any more. */
    public function __construct(public int $server, public int $start = 0) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(): void
    {
        $server = Server::find($this->server);
        if (!$server) {
            return;
        }
        // The method of the panel ignores error responses.
        Http::daemon($server->node)->post("/api/servers/$server->uuid/sync")->throw();
        // The next change may have locked the server meanwhile.
        if ($this->start > time() && !Operations::active($server->uuid)) {
            app(DaemonServerRepository::class)->setServer($server)->power('start')->throw();
        }
    }
}
