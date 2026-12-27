<?php

namespace TmodLoaderManager;

/** Works out which mods are active after a change and refuses results that tModLoader could not load. */
final class Plan
{
    /**
     * @param  array<int|string, array>  $before  Mods that are installed now
     * @param  array<int|string, array>  $after  Mods that will be installed
     * @param  string[]  $active  Names of the active mods now
     * @param  array{enable?: array, disable?: array, names?: ?string[], exclusive?: bool}  $change  Keys of mods, and for lists the names to be active
     * @return array{active: string[], client: string[], absent: string[]}
     */
    public static function resolve(array $before, array $after, array $active, array $change, string $loader): array
    {
        $names = $change['names'] ?? null;
        $exclusive = $change['exclusive'] ?? false;
        $installed = array_column($after, 'name');
        $result = $exclusive ? [] : $active;
        $client = $on = [];
        foreach ($after as $key => $mod) {
            $wanted = in_array((string) $key, $change['enable'] ?? [], true);
            // A list of names decides for everything it can reach, including files that were uploaded by hand.
            if ($names !== null) {
                $wanted = in_array($mod['name'], $names, true);
            }
            if ($wanted && $mod['side'] === 'Client') {
                $client[] = $mod['title'] ?? $mod['name'];
            } elseif ($wanted) {
                $on[] = $mod['name'];
            }
        }
        $result = [...$result, ...self::needed($after, $on)];
        foreach ($change['disable'] ?? [] as $key) {
            $result = array_diff($result, [$after[$key]['name'] ?? null]);
        }
        // Dropping the names of removed mods keeps them inactive when they are added again later. Other names without a known mod stay,
        // because their file may just not be readable for this plugin. tModLoader drops them itself if there is none.
        $result = array_values(array_unique(array_diff($result, array_diff(array_column($before, 'name'), $installed))));
        // Faults that existed before must not keep the user from changing something else.
        foreach (array_diff_key(self::faults($after, $result, $loader), self::faults($before, $active, $loader)) as $fault) {
            throw new Problem(...$fault);
        }

        return ['active' => $result, 'client' => $client, 'absent' => array_values(array_diff($names ?? [], $installed))];
    }

    /** @return string[] The names and all installed mods that they need */
    public static function needed(array $mods, array $names): array
    {
        $refs = array_column($mods, 'refs', 'name');
        for ($i = 0; $i < count($names); $i++) {
            foreach (array_keys($refs[$names[$i]] ?? []) as $name) {
                if (isset($refs[$name]) && !in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /** @return array<string, array{0: string, 1: array}> */
    public static function faults(array $mods, array $active, string $loader): array
    {
        $loaded = [];
        foreach ($mods as $mod) {
            $other = $loaded[$mod['name']] ?? null;
            if (in_array($mod['name'], $active, true) && $mod['side'] !== 'Client'
                && (!$other || [$mod['usable'], 0] > [$other['usable'], version_compare($other['version'], $mod['version'])])) {
                $loaded[$mod['name']] = $mod;
            }
        }
        $faults = [];
        foreach ($loaded as $name => $mod) {
            $title = $mod['title'] ?? $name;
            if (!$mod['usable']) {
                $faults["usable $name"] = ['incompatible', ['name' => $title, 'built' => $mod['loader'] ?? '?', 'loader' => $loader]];
            } elseif (!$mod['good']) {
                $faults["good $name"] = ['damaged', ['name' => $title]];
            }
            foreach ($mod['refs'] + $mod['weak'] as $needed => $version) {
                $dependency = $loaded[$needed] ?? null;
                if (!$dependency) {
                    if (array_key_exists($needed, $mod['refs'])) {
                        $faults["missing $name $needed"] = ['dependency', ['name' => $title, 'needed' => $needed]];
                    }
                } elseif ($version !== null && (version_compare($dependency['version'], $version, '<') || (int) $dependency['version'] !== (int) $version)) {
                    $faults["version $name $needed"] = ['dependency_version', ['name' => $title, 'needed' => $needed, 'version' => $version, 'installed' => $dependency['version']]];
                }
            }
        }

        return $faults;
    }

    /**
     * Renames that put new folders in place and keep the old ones. Each group is finished before the next one starts.
     *
     * @param  string[]  $load  Workshop IDs that were downloaded
     * @param  string[]  $remove  Keys of mods
     * @return array<int, array<int, array{from: string, to: string}>>
     */
    public static function moves(array $before, array $load, array $remove): array
    {
        $groups = [[], []];
        foreach ([...$load, ...$remove] as $key) {
            if (isset($before[$key])) {
                $groups[0][] = ['from' => self::path($key), 'to' => InstallScript::FOLDER.'/previous/'.$key];
            }
        }
        foreach ($load as $id) {
            $groups[1][] = ['from' => InstallScript::FOLDER.'/stage/'.self::path($id), 'to' => self::path($id)];
        }

        return array_values(array_filter($groups));
    }

    /** The same renames backwards. */
    public static function reverse(array $groups): array
    {
        return array_map(fn ($group) => array_map(fn ($move) => ['from' => $move['to'], 'to' => $move['from']], $group), array_reverse($groups));
    }

    public static function path(int|string $key): string
    {
        return str_starts_with((string) $key, 'mods/') ? (string) $key : 'steamapps/workshop/content/'.Workshop::APP.'/'.$key;
    }
}
