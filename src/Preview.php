<?php

namespace TmodLoaderManager;

use App\Models\{Server, User};
use App\Repositories\Daemon\DaemonServerRepository;
use Illuminate\Support\Str;

/** Prepares a change for the dialog. Nothing on the server is touched before the user confirms it. */
final class Preview
{
    private Disk $disk;

    private array $state;

    private array $plan;

    public function __construct(private readonly Server $server, User $user, string $action)
    {
        if (Operations::active($server->uuid)) {
            throw new Problem('busy');
        }
        $this->plan = ['request' => (string) Str::uuid(), 'server' => $server->uuid, 'actor' => $user->id, 'profile' => Operations::profile($server),
            'expires' => time() + 600, 'action' => $action, 'running' => !Operations::offline($server)];
        Operations::guard($server, $user, $this->plan);
        $this->disk = new Disk($server);
        $this->state = Operations::state($server, $this->disk);
        if ($this->state['active'] === null) {
            throw new Problem('active_invalid');
        }
        $this->plan += ['base' => $this->state['last']?->id, 'before' => $this->state['mods']];
    }

    /** Reads mods that were installed without this plugin. */
    public function scan(): array
    {
        return $this->finish(['scan' => true], false);
    }

    /** @param  string[]  $ids  Workshop IDs, may contain collections */
    public function add(array $ids): array
    {
        $ids = Workshop::expand($ids);
        $found = $this->collect($ids, count($ids) === 1);
        if (!$found['load'] && !array_diff(array_map(fn ($id) => $this->state['mods'][$id]['name'] ?? null, $found['enable']), $this->state['active'])) {
            throw new Problem('nothing');
        }

        return $this->finish(['load' => $found['load'], 'change' => ['enable' => $found['enable']], 'notes' => $found['notes']],
            // Outdated mods that are already installed get replaced, which is an update.
            (bool) array_intersect_key($found['load'], $this->state['mods']));
    }

    /** @param  string[]  $contents  Uploaded files. The list describes which mods are active afterwards. */
    public function upload(array $contents): array
    {
        ['ids' => $ids, 'names' => $names] = Lists::files($contents);
        $notes = [];
        if ($ids === null) {
            [$ids, $notes] = $this->identify($names);
        }
        $found = $this->collect($ids, false);

        // Mods that are left out were already named with their title. Without a key their internal names are not known.
        $names = $names === null ? null : array_values(array_diff($names, $found['skipped']));

        return $this->finish(['load' => $found['load'], 'notes' => [...$notes, ...$found['notes']],
            'unnamed' => in_array(null, $found['skipped'], true), 'change' => ['enable' => $found['enable'], 'exclusive' => true] + ($names === null ? [] : ['names' => [...$names, ...$found['added']]])], true);
    }

    /** Workshop IDs for a list that only contains names. */
    private function identify(array $names): array
    {
        $manual = array_map(fn ($key) => basename($key, '.tmod'), array_filter([...array_keys($this->state['mods']), ...$this->state['unknown']],
            fn ($key) => str_starts_with((string) $key, 'mods/')));
        $ids = [];
        foreach ($this->state['mods'] as $key => $mod) {
            if (in_array($mod['name'], $names, true) && !str_starts_with((string) $key, 'mods/')) {
                $ids[$mod['name']] = (string) $key;
            }
        }
        $open = array_values(array_diff($names, $manual, array_keys($ids)));
        if ($open && !Workshop::searchable()) {
            throw new Problem('list_key');
        }
        $notes = [];
        foreach (Workshop::named($open) as $name => $matches) {
            if (count($matches) === 1) {
                $ids[$name] = $matches[0];
            } else {
                $notes[] = [$matches ? 'ambiguous' : 'absent', ['name' => $name]];
            }
        }

        return [array_values($ids), $notes];
    }

    /** @param  ?string  $id  Null updates all mods */
    public function update(?string $id = null): array
    {
        $ids = $id === null ? array_keys(self::outdated($this->state['mods'], $this->state['loader'])) : [$id];
        if (!$ids) {
            throw new Problem('nothing');
        }
        $found = $this->collect(array_map(strval(...), $ids), $id !== null);
        $active = array_filter($ids, fn ($id) => in_array($this->state['mods'][$id]['name'] ?? null, $this->state['active'], true));

        // Mods that a new version needs in addition are only switched on together with a mod that is active.
        return $this->finish(['load' => $found['load'], 'change' => ['enable' => $active ? array_values(array_diff($found['enable'], array_map(strval(...), $ids))) : []],
            'notes' => $found['notes']], true);
    }

    /** @return array<int|string, array> Workshop mods with a newer version */
    public static function outdated(array $mods, ?string $loader): array
    {
        $mods = array_filter($mods, fn ($key) => !str_starts_with((string) $key, 'mods/'), ARRAY_FILTER_USE_KEY);
        $details = Workshop::details(array_map(strval(...), array_keys($mods)));

        // The server does not load client mods, so their updates do not matter.
        return array_filter($mods, fn ($mod, $key) => $mod['side'] !== 'Client' && !($details[$key]['client'] ?? false)
            && isset($details[$key]) && !self::current($mod, $details[$key], $loader), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Whether a download would bring nothing new. The date of Steam also changes with the description, and files that were uploaded
     * by hand have none. The version is certain, because tModLoader only accepts uploads with a higher one. It needs a key.
     */
    private static function current(array $mod, array $item, ?string $loader): bool
    {
        if ($item['updated'] <= $mod['updated']) {
            return true;
        }
        $offered = $loader ? array_filter($item['versions'] ?? [], fn ($release) => Report::suits((string) $release, $loader), ARRAY_FILTER_USE_KEY) : [];

        return $offered && $mod['usable'] && $mod['good'] && !array_filter($offered, fn ($version) => version_compare($version, $mod['version'], '>'));
    }

    /** Key of a file that was uploaded by hand and already is what the Workshop offers */
    private function uploaded(array $item): ?string
    {
        if (!isset($item['name'])) {
            return null;
        }
        if (in_array("mods/{$item['name']}.tmod", $this->state['unknown'], true)) {
            // Its version is not known yet. Downloading would only add a second copy.
            throw new Problem('scan_first');
        }
        foreach ($this->state['mods'] as $key => $mod) {
            if (str_starts_with((string) $key, 'mods/') && $mod['name'] === $item['name'] && self::current($mod, $item, $this->state['loader'])) {
                return $key;
            }
        }

        return null;
    }

    public function toggle(string $key, bool $active): array
    {
        $this->known($key);

        return $this->finish(['change' => [$active ? 'enable' : 'disable' => [$key]]], !$active);
    }

    public function remove(string $key): array
    {
        $this->known($key);

        return $this->finish(['remove' => [$key]], true);
    }

    /** Takes back the last change of the mods. Worlds that were saved since then stay as they are. */
    public function undo(): array
    {
        $last = $this->state['last'];
        if (!$last || !self::reversible($last->plan)) {
            throw new Problem('nothing');
        }
        $moves = Plan::reverse($last->plan['moves']);
        // Mods that were replaced by hand meanwhile stay unknown, unless the old folder comes back.
        $back = array_column(array_merge(...$moves), 'to');
        $after = array_filter($last->plan['before'], fn ($key) => !in_array($key, $this->state['unknown'], true) || in_array(Plan::path($key), $back, true), ARRAY_FILTER_USE_KEY);
        $this->plan['undo'] = ['moves' => $moves, 'active' => $last->plan['activeBefore'], 'after' => $after];

        return $this->finish([], true);
    }

    public static function reversible(array $plan): bool
    {
        return $plan['action'] !== 'undo' && ($plan['moves'] || $plan['activeBefore'] !== $plan['activeAfter']);
    }

    private function known(string $key): void
    {
        if (!isset($this->state['mods'][$key])) {
            throw new Problem(in_array($key, array_map(strval(...), $this->state['unknown']), true) ? 'scan_first' : 'outdated');
        }
    }

    /**
     * Decides for each entry whether it has to be downloaded, and adds the mods it needs.
     *
     * @param  bool  $strict  Refuse given entries that cannot be used instead of leaving them out
     * @return array{load: array, enable: string[], added: string[], skipped: array, notes: array}
     */
    private function collect(array $ids, bool $strict): array
    {
        $load = $notes = $enable = $added = $skipped = [];
        $wanted = $ids;
        for ($open = $ids; $open; $open = $next) {
            $details = Workshop::details($open);
            $next = [];
            foreach ($open as $id) {
                $item = $details[$id] ?? null;
                $given = in_array($id, $ids, true);
                $mod = $this->state['mods'][$id] ?? null;
                $present = $mod || in_array($id, array_map(strval(...), $this->state['unknown']), true);
                if (!$item && !$present) {
                    // What a mod really needs is in its file and is checked after loading. The list of Steam may be outdated.
                    if ($strict && $given) {
                        throw new Problem('unavailable', ['id' => $id]);
                    }
                    $notes[] = ['unavailable', ['id' => $id]];

                    continue;
                }
                if ($item['client'] ?? false) {
                    if ($strict && $given) {
                        throw new Problem('client', ['name' => $item['title']]);
                    }
                    $notes[] = ['client', ['name' => $item['title']]];
                    $skipped[] = $item['name'];

                    continue;
                }
                $file = $present ? null : $this->uploaded($item);
                $enable[] = $file ?? $id;
                if (!$given && isset($item['name'])) {
                    $added[] = $item['name'];
                }
                if ($item && !$file && (!$present || ($mod && !self::current($mod, $item, $this->state['loader'])))) {
                    $loader = $this->state['loader'];
                    if ($loader && $item['releases'] && !array_filter($item['releases'], fn ($release) => Report::suits($release, $loader))) {
                        throw new Problem('incompatible', ['name' => $item['title'], 'built' => implode(', ', $item['releases']), 'loader' => $loader]);
                    }
                    $load[$id] = ['title' => $item['title'], 'size' => $item['size'], 'updated' => $item['updated']];
                }
                foreach ($item['children'] ?? [] as $child) {
                    if (!in_array($child, $wanted, true)) {
                        $wanted[] = $next[] = $child;
                    }
                }
                if (count($wanted) > Lists::LIMIT) {
                    throw new Problem('list_long', ['limit' => Lists::LIMIT]);
                }
            }
        }
        if (!$enable) {
            $reasons = array_map(fn ($note) => trans('tmodloader-manager::strings.notes.'.$note[0], $note[1]), $notes);
            throw $reasons ? new Problem('skipped', ['reasons' => implode(' ', array_slice($reasons, 0, 5)).(count($reasons) > 5 ? ' …' : '')]) : new Problem('nothing');
        }

        return compact('load', 'enable', 'added', 'skipped', 'notes');
    }

    private function finish(array $parts, bool $risky): array
    {
        $plan = $this->plan + $parts + ['load' => [], 'remove' => [], 'change' => [], 'notes' => []];
        // Downloads need the script, and it also reads mods that are not known yet. Without them the result could not be checked.
        $plan['scan'] = ($parts['scan'] ?? false) || $plan['load'] || ($this->state['unknown'] && !isset($plan['undo']));
        $plan['risky'] = $risky && $this->disk->hasWorld();
        if ($plan['risky'] && Operations::canBackup($this->server)) {
            Operations::checkBackup($this->server);
        }
        $this->space(array_sum(array_column($plan['load'], 'size')));

        if (!$plan['scan'] && !isset($plan['undo'])) {
            // Without a download the result is already certain, so mistakes show up in the dialog.
            $after = array_diff_key($plan['before'], array_flip($plan['remove']));
            $result = Plan::resolve($plan['before'], $after, $this->state['active'], $plan['change'], $this->state['loader']);
            $plan['off'] = array_values(array_diff(array_intersect($this->state['active'], array_column($after, 'name')), $result['active']));
            $plan['on'] = array_values(array_diff($result['active'], $this->state['active']));
        } elseif ($plan['change']['exclusive'] ?? false) {
            $names = $plan['change']['names'] ?? array_map(fn ($id) => $plan['before'][$id]['name'] ?? null, $plan['change']['enable']);
            $plan['off'] = array_values(array_diff(array_intersect($this->state['active'], array_column($plan['before'], 'name')), Plan::needed($plan['before'], array_values(array_filter($names)))));
        } else {
            $plan['off'] = array_map(fn ($key) => $plan['before'][$key]['name'], $plan['change']['disable'] ?? []);
        }

        return $plan;
    }

    /** The installation container is not limited by the disk space of the server. */
    private function space(int $bytes): void
    {
        if ($bytes <= 0 || !$this->server->disk) {
            return;
        }
        $used = app(DaemonServerRepository::class)->setServer($this->server)->getDetails(5)['utilization']['disk_bytes'] ?? 0;
        $free = $this->server->disk * (config('panel.use_binary_prefix') ? 1048576 : 1000000) - $used;
        if ($bytes * 1.1 > $free) {
            throw new Problem('space', ['needed' => ceil($bytes * 1.1 / 1000000), 'free' => max(0, (int) ($free / 1000000))]);
        }
    }
}
