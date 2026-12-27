<?php

namespace TmodLoaderManager;

use App\Enums\{ContainerStatus, ServerState, SubuserPermission};
use App\Models\{Server, User};
use App\Repositories\Daemon\DaemonServerRepository;
use Illuminate\Support\Facades\{Context, DB};
use Throwable;

/** Permissions, the lock of a server and the record of what was changed. */
final class Operations
{
    private const PERMISSIONS = [SubuserPermission::FileRead, SubuserPermission::FileReadContent, SubuserPermission::FileCreate,
        SubuserPermission::FileUpdate, SubuserPermission::FileDelete, SubuserPermission::BackupRead, SubuserPermission::BackupCreate, 'tmodloader.mods'];

    public static function supported(Server $server): bool
    {
        return in_array($server->egg?->uuid, config('tmodloader-manager.eggs'), true);
    }

    /** The mods are only found if the folders are the ones the egg sets. */
    public static function standard(Server $server): bool
    {
        return preg_match('~\s-modpath\s+(?:\~|/home/container)/mods/?(?:\s|\z)~', $server->startup)
            && !preg_match('~\s-(?:steamworkshopfolder|modpack)\s~', $server->startup.' ');
    }

    public static function permitted(Server $server, User $user): bool
    {
        return !$server->isInConflictState() && self::entitled($server, $user);
    }

    /** Taking back or releasing an interrupted change. Must also work if the server itself is in a state that allows nothing else. */
    public static function mayRecover(Server $server, User $user): bool
    {
        return (!$server->isInConflictState() || self::recoverable($server)) && self::entitled($server, $user);
    }

    /** A running or failed installation must not hide the way out of an interrupted change. */
    public static function recoverable(Server $server): bool
    {
        return in_array($server->status, [ServerState::Installing, ServerState::InstallFailed, ServerState::ReinstallFailed], true)
            && !$server->node->isUnderMaintenance() && $server->transfer === null && self::active($server->uuid);
    }

    private static function entitled(Server $server, User $user): bool
    {
        return $user->canAccessTenant($server) && config('queue.default') === 'database' && self::supported($server) && self::can($server, $user, self::PERMISSIONS);
    }

    public static function can(Server $server, User $user, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (!$user->can($permission, $server)) {
                return false;
            }
        }

        return true;
    }

    /** Checked when a change is planned and again before each step that changes something. */
    public static function guard(Server $server, User $user, array $plan): void
    {
        // Pelican remembers granted permissions in the context, which would travel along into the queued job.
        Context::forget(array_values(array_filter(array_keys(Context::all()), fn ($key) => str_starts_with($key, 'users.'))));
        $power = [...($plan['running'] ? [SubuserPermission::ControlStop] : []), ...($plan['start'] ?? false ? [SubuserPermission::ControlStart] : [])];
        if (!self::permitted($server, $user) || !self::can($server, $user, $power) || $server->uuid !== $plan['server'] || $user->id !== $plan['actor']) {
            throw new Problem('permission');
        }
        if (!self::standard($server)) {
            throw new Problem('startup');
        }
        if ($plan['profile'] !== self::profile($server)) {
            throw new Problem('server_changed');
        }
    }

    public static function profile(Server $server): string
    {
        return hash('sha256', serialize([$server->egg->uuid, $server->node_id, $server->startup]));
    }

    public static function offline(Server $server): bool
    {
        $state = app(DaemonServerRepository::class)->setServer($server)->getState(5);

        return match ($state) {
            null, ContainerStatus::Missing => throw new Problem('node'),
            default => $state === ContainerStatus::Offline,
        };
    }

    /** The change that currently locks the server. */
    public static function active(string $uuid): ?object
    {
        return DB::table('tmm_operations')->where('active', $uuid)->first();
    }

    /** The last completed change. Its plan holds the mods that were installed afterwards. */
    public static function last(string $uuid): ?object
    {
        $row = DB::table('tmm_operations')->where('server', $uuid)->where('state', 'done')->latest('id')->first();
        if ($row) {
            $row->plan = json_decode($row->plan, true, flags: JSON_THROW_ON_ERROR);
        }

        return $row;
    }

    /**
     * Compares the last record with the files that are really there.
     *
     * @return array{loader: ?string, mods: array<int|string, array>, unknown: array<int, int|string>, active: ?string[], last: ?object}
     */
    public static function state(Server $server, Disk $disk): array
    {
        $last = self::last($server->uuid);
        $mods = $unknown = [];
        foreach ($disk->mods() as $key => $stamp) {
            $mod = $last?->plan['after'][$key] ?? null;
            if ($mod && $mod['stamp'] === $stamp) {
                $mods[$key] = $mod;
            } else {
                $unknown[] = $key;
            }
        }

        return ['loader' => $last?->plan['loader'] ?? null, 'mods' => $mods, 'unknown' => $unknown,
            'active' => Disk::active($disk->read(Disk::ACTIVE, 1048576)), 'last' => $last];
    }

    public static function submit(Server $server, User $user, array $plan, bool $backup, bool $start): void
    {
        $plan = ['save' => self::canBackup($server) && ($backup || $plan['risky']), 'start' => $start] + $plan;
        self::guard($server, $user, $plan);
        if ($plan['save']) {
            self::checkBackup($server);
        }
        DB::transaction(function () use ($server, $plan) {
            Server::whereKey($server->id)->lockForUpdate()->firstOrFail();
            if (DB::table('tmm_operations')->where('request', $plan['request'])->exists()) {
                return;
            }
            if ($plan['expires'] < time() || self::active($server->uuid) || self::last($server->uuid)?->id !== $plan['base']) {
                throw new Problem('outdated');
            }
            $id = DB::table('tmm_operations')->insertGetId([
                'request' => $plan['request'], 'actor' => $plan['actor'], 'server' => $server->uuid, 'active' => $server->uuid, 'state' => 'queued',
                'plan' => json_encode($plan, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
            dispatch(new ApplyPlan($id))->beforeCommit();
        });
    }

    public static function canBackup(Server $server): bool
    {
        return $server->backup_limit > 0;
    }

    /** Needs a decision of the user, or the job vanished without a trace, for example because the queue was cleared. */
    public static function stuck(object $row): bool
    {
        return $row->active && ($row->state === 'blocked' || now()->subMinutes(45)->gt($row->updated_at)
            // Wings forgets the script when it restarts. Nothing was exchanged yet, so giving up is safe.
            || ($row->state === 'loading' && $row->confirmed_at && now()->subMinutes(30)->gt($row->confirmed_at)));
    }

    /** The same limits as in the panel, checked before the server is stopped. */
    public static function checkBackup(Server $server): void
    {
        if ($server->backups()->nonFailed()->count() >= $server->backup_limit) {
            throw new Problem('backup_slots');
        }
        $period = (int) config('backups.throttles.period');
        if ($period > 0 && $server->backups()->where('created_at', '>=', now()->subSeconds($period))->nonFailed()->count() >= config('backups.throttles.limit')) {
            throw new Problem('backup_throttled');
        }
    }

    /** Files may have been exchanged only in part, which can still be taken back. */
    public static function retryable(object $row): bool
    {
        return self::stuck($row) && in_array($row->state, ['writing', 'rollback', 'blocked'], true);
    }

    /** Ends an interrupted change and leaves the files as they are. */
    public static function release(Server $server, User $user, int $operation): void
    {
        abort_unless(self::mayRecover($server, $user), 403);
        $row = DB::table('tmm_operations')->where('id', $operation)->where('active', $server->uuid)->first();
        if (!$row || !self::stuck($row)) {
            throw new Problem('not_stuck');
        }
        if (!DB::table('tmm_operations')->where('id', $row->id)->where('state', $row->state)->whereNotNull('active')->update(['active' => null, 'state' => 'released', 'updated_at' => now()])) {
            throw new Problem('not_stuck');
        }
        self::unlock($server);
    }

    /** Wings remembers the refusal until it reads the configuration again. Starting only works after that. */
    public static function unlock(Server $server, bool $start = false): void
    {
        $job = new Unlock($server->id, $start ? time() + 3600 : 0);
        try {
            $job->handle();
        } catch (Throwable $e) {
            report($e);
            dispatch($job->delay(15));
        }
    }
}
