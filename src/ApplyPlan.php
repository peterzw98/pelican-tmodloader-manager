<?php

namespace TmodLoaderManager;

use App\Enums\BackupStatus;
use App\Exceptions\Service\Backup\TooManyBackupsException;
use App\Http\Controllers\Api\Remote\Servers\ServerInstallController;
use App\Models\{Backup, Server, User};
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Backups\InitiateBackupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Carries out one change. Waiting is done by queueing the job again, so that it never blocks the queue.
 *
 * queued → stopping → backup → loading → writing → done
 * An error before the files are exchanged ends as failed-*, a later one leads to rollback → reverted, or blocked if that fails too.
 */
final class ApplyPlan implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 80;
    public bool $failOnTimeout = true;

    public function __construct(public int $operation) {}

    private function row()
    {
        return DB::table('tmm_operations')->where('id', $this->operation)->whereNotNull('active');
    }

    private function phase(string $state, array $plan): void
    {
        if (!$this->row()->update(['state' => $state, 'updated_at' => now(), 'plan' => json_encode($plan, JSON_THROW_ON_ERROR)])) {
            // Without the lock nothing may be exchanged any more.
            throw new RuntimeException('The lock was released meanwhile');
        }
    }

    private function later(int $seconds = 0): void
    {
        $this->row()->update(['updated_at' => now()]);
        dispatch((new self($this->operation))->delay($seconds));
    }

    /** Unlocks the server and starts it if wanted. After an error it only starts if it was running before. */
    private function finish(string $state, array $plan): void
    {
        $this->phase($state, $plan);
        $this->row()->update(['active' => null]);
        if ($server = Server::where('uuid', $plan['server'])->first()) {
            Operations::unlock($server, $state === 'done' ? $plan['start'] : $plan['stopped'] ?? false);
        }
    }

    private function recheck(array $plan): Server
    {
        $server = Server::where('uuid', $plan['server'])->firstOrFail();
        Operations::guard($server, User::findOrFail($plan['actor']), $plan);

        return $server;
    }

    public function handle(): void
    {
        $row = $this->row()->first();
        if (!$row) {
            return;
        }
        $plan = json_decode($row->plan, true, flags: JSON_THROW_ON_ERROR);
        match ($row->state) {
            'queued' => $this->start($plan),
            'stopping' => $this->stop($plan),
            'backup' => $this->backup($row, $plan),
            'loading' => $this->load($row, $plan),
            'writing' => $this->write($plan),
            'rollback' => $this->rollback($plan),
            default => null,
        };
    }

    private function start(array $plan): void
    {
        $server = $this->recheck($plan);
        if (Operations::offline($server)) {
            $this->save($server, $plan);

            return;
        }
        if (!$plan['running']) {
            // Someone started it after the dialog, which did not announce that it would be stopped.
            throw new Problem('running');
        }
        $plan['stopped'] = true;
        // Wings kills the server after ten minutes. Until then it would discard a command to start it again.
        $plan['until'] = time() + 660;
        $this->phase('stopping', $plan);
        app(DaemonServerRepository::class)->setServer($server)->power('stop')->throw();
        $this->later(3);
    }

    private function stop(array $plan): void
    {
        $server = $this->recheck($plan);
        if (Operations::offline($server)) {
            $this->save($server, $plan);
        } elseif ($plan['until'] < time()) {
            throw new Problem('not_stopped');
        } else {
            $this->later(3);
        }
    }

    private function save(Server $server, array $plan): void
    {
        if (!$plan['save']) {
            $this->prepare($server, $plan);

            return;
        }
        try {
            $backup = app(InitiateBackupService::class)->setIgnoredFiles([InstallScript::FOLDER])->handle($server, 'tModLoader Manager '.$plan['request']);
        } catch (TooManyBackupsException) {
            throw new Problem('backup_slots');
        } catch (TooManyRequestsHttpException) {
            throw new Problem('backup_throttled');
        }
        $this->row()->update(['backup' => $backup->uuid]);
        $this->phase('backup', $plan);
        $this->later(5);
    }

    private function backup(object $row, array $plan): void
    {
        $backup = Backup::where('uuid', $row->backup)->first();
        if ($backup?->status === BackupStatus::Successful) {
            $this->prepare($this->recheck($plan), $plan);
        } elseif ($backup?->status !== BackupStatus::InProgress || $backup->created_at->lt(now()->subHours(3))) {
            throw new Problem('backup_failed');
        } else {
            $this->later(5);
        }
    }

    private function prepare(Server $server, array $plan): void
    {
        $disk = new Disk($server);
        if (!$plan['scan']) {
            $this->decide($server, $disk, $plan, null);

            return;
        }
        $disk->delete(InstallScript::FOLDER.'/report');
        $plan['nonce'] = (string) Str::uuid();
        $plan['until'] = time() + 3 * 3600;
        $this->phase('loading', $plan);
        // Without our controller Wings would get the script of the egg, which installs tModLoader again and replaces its settings.
        // This process may still run the plugin after it was switched off, so the answer has to come from a request of Wings.
        app(DaemonServerRepository::class)->setServer($server)->sync();
        if (!$this->row()->value('confirmed_at') || !app(ServerInstallController::class) instanceof InstallController) {
            throw new Problem('plugin_off');
        }
        // Not the service of the panel, because that would mark the server as being reinstalled.
        app(DaemonServerRepository::class)->setServer($server)->reinstall();
        $this->later(5);
    }

    private function load(object $row, array $plan): void
    {
        $server = $this->recheck($plan);
        $disk = new Disk($server);
        $text = $disk->read(InstallScript::FOLDER.'/report', Report::SIZE);
        $report = $text === null ? null : Report::parse($text, $plan['nonce']);
        if ($report && !isset($plan['ready'])) {
            $plan['ready'] = time();
            $this->phase('loading', $plan);
        }
        // Wings reports the end of the container a moment after the script has written its report.
        // It never does if it was restarted meanwhile, but writing the report is the last step of the script.
        if ($report && ($row->reported_at || $plan['ready'] < time() - 60)) {
            $this->decide($server, $disk, $plan, $report);
        } elseif ($row->reported_at || (!$row->fetched_at && $plan['until'] < time() + 3 * 3600 - 180) || $plan['until'] < time()) {
            throw new Problem('script');
        } else {
            $this->later(5);
        }
    }

    /** All downloads are complete. Works out the new state and stops before anything is exchanged if it would not work. */
    private function decide(Server $server, Disk $disk, array $plan, ?Report $report): void
    {
        if ($report?->failed) {
            throw new Problem('download', ['names' => implode(', ', array_map(fn ($id) => $plan['load'][$id]['title'], $report->failed))]);
        }
        $state = Operations::state($server, $disk);
        $content = $disk->read(Disk::ACTIVE, 1048576);
        if (!$report && !isset($plan['undo']) && $state['unknown']) {
            // A file was replaced after the dialog.
            throw new Problem('outdated');
        }
        $plan['loader'] = $report->loader ?? $state['loader'];
        $plan['before'] = $report ? array_map(function ($mod) use ($state) {
            // The record of Steam on the server is not updated by this plugin, so its own one is more exact.
            $known = $state['mods'][$mod['key']] ?? null;

            return $known ? ['updated' => $known['updated'], 'title' => $known['title'], 'good' => $known['good']] + $mod : $mod;
        }, $report->live) : $state['mods'];
        $plan['activeBefore'] = $content;
        if (isset($plan['undo'])) {
            $plan['moves'] = $plan['undo']['moves'];
            $plan['activeAfter'] = $plan['undo']['active'];
            $plan['after'] = $plan['undo']['after'];
        } else {
            $after = array_diff_key($plan['before'], array_flip($plan['remove']));
            foreach ($plan['load'] as $id => $item) {
                $mod = $report->stage[$id] ?? throw new Problem('download', ['names' => $item['title']]);
                $after[$id] = ['title' => $item['title'], 'updated' => $item['updated']] + $mod;
            }
            $active = Disk::active($content) ?? throw new Problem('active_invalid');
            $result = Plan::resolve($plan['before'], $after, $active, $plan['change'], $plan['loader'] ?? throw new Problem('scan_first'));
            foreach ($result['client'] as $name) {
                $plan['notes'][] = ['client', ['name' => $name]];
            }
            $noted = array_column(array_column($plan['notes'], 1), 'name');
            foreach (array_diff($result['absent'], $noted) as $name) {
                $plan['notes'][] = [($plan['unnamed'] ?? false) ? 'unmatched' : 'absent', ['name' => $name]];
            }
            $plan['after'] = $after;
            $plan['moves'] = Plan::moves($plan['before'], array_map(strval(...), array_keys($plan['load'])), $plan['remove']);
            // The file stays untouched if nothing changes, for example when mods are only read.
            sort($active);
            $new = $result['active'];
            sort($new);
            $plan['activeAfter'] = $new === array_values(array_unique($active)) ? $content : json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }
        $this->phase('writing', $plan);
        $this->write($plan);
    }

    private function write(array $plan): void
    {
        $server = $this->recheck($plan);
        if (!Operations::offline($server)) {
            throw new Problem('running');
        }
        $disk = new Disk($server);
        if ($plan['moves']) {
            // For undoing, "previous" is the source and "stage" receives the files that are taken out.
            if (isset($plan['undo'])) {
                $disk->delete(InstallScript::FOLDER.'/stage');
            } else {
                $plan = $this->clear($disk, $plan);
            }
        }
        $disk->move($plan['moves']);
        if ($plan['activeAfter'] !== $plan['activeBefore']) {
            $disk->writeActive($plan['activeAfter']);
        }
        $disk->forget();
        $stamps = $disk->mods();
        $plan['after'] = array_intersect_key($plan['after'], $stamps);
        foreach ($plan['after'] as $key => $mod) {
            $plan['after'][$key]['stamp'] = $stamps[$key];
        }
        $this->finish('done', $plan);
        // Only leftovers from here on. A failure must not undo the change.
        rescue(function () use ($disk) {
            foreach (['/stage', '/report'] as $rest) {
                $disk->delete(InstallScript::FOLDER.$rest);
            }
        });
    }

    /**
     * After an interrupted change that was released, "previous" may hold the only copy of a mod that was uploaded by hand.
     * The change stays "released" until that folder was put aside, no matter how many other changes come in between.
     */
    private function clear(Disk $disk, array $plan): array
    {
        $previous = InstallScript::FOLDER.'/previous';
        $released = DB::table('tmm_operations')->where('server', $plan['server'])->where('state', 'released');
        $id = (clone $released)->max('id');
        if ($id && $disk->exists($previous)) {
            $kept = InstallScript::FOLDER."/kept-$id";
            $disk->move([[['from' => $previous, 'to' => $kept]]]);
            $plan['notes'][] = ['kept', ['folder' => $kept]];
        }
        $released->update(['state' => 'settled']);
        $disk->delete($previous);

        return $plan;
    }

    /** Runs without checking the permissions of the user again, because half a change must not stay behind. */
    private function rollback(array $plan): void
    {
        $server = Server::where('uuid', $plan['server'])->firstOrFail();
        $disk = new Disk($server);
        $disk->move(Plan::reverse($plan['moves']), true);
        if ($disk->read(Disk::ACTIVE, 1048576) !== $plan['activeBefore']) {
            $disk->writeActive($plan['activeBefore']);
        }
        $this->finish('reverted', $plan);
    }

    /** Starts another attempt to undo an interrupted change. */
    public function retry(Server $server): void
    {
        $row = $this->row()->where('server', $server->uuid)->first();
        if ($row && Operations::retryable($row) && $this->row()->where('state', $row->state)->where('updated_at', $row->updated_at)->update(['state' => 'rollback', 'updated_at' => now()])) {
            dispatch(new self($this->operation));
        }
    }

    public function failed(?Throwable $error): void
    {
        $row = $this->row()->first();
        if (!$row) {
            return;
        }
        $plan = json_decode($row->plan, true);
        if ($error instanceof Problem) {
            $plan['error'] = $error->data();
        } else {
            $plan['error'] ??= ['key' => 'technical', 'replace' => []];
        }
        if ($row->state === 'writing') {
            $this->phase('rollback', $plan);
            dispatch((new self($this->operation))->delay(3));
        } elseif (in_array($row->state, ['rollback', 'blocked'], true)) {
            $this->phase('blocked', $plan);
        } else {
            $this->finish('failed-'.$row->state, $plan);
        }
    }
}
