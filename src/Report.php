<?php

namespace TmodLoaderManager;

use RuntimeException;

/** Reads what the install script found: which downloads worked and what every mod file says about itself. */
final class Report
{
    /** Far more than real mods have. Keeps a crafted file from filling the memory of the queue. */
    private const ENTRIES = 1000;

    private const TEXT = 500;

    /** The same for all files together */
    public const SIZE = 8388608;

    private const FILES = 5000;

    private const TOTAL = 20000;

    private const SIDES = ['Both', 'Client', 'Server', 'NoSync'];

    /** @param  array<int|string, array>  $live  @param  array<int|string, array>  $stage  @param  string[]  $failed  Workshop IDs */
    private function __construct(public readonly string $loader, public readonly array $live, public readonly array $stage, public readonly array $failed) {}

    /** @return self|null Null if this is not the finished report of the given run */
    public static function parse(string $text, string $nonce): ?self
    {
        $rows = array_map(fn ($line) => explode("\t", $line), explode("\n", rtrim($text, "\n")));
        if ($rows[0] !== ['TMM', $nonce] || end($rows) !== ['END']) {
            return null;
        }
        $loader = null;
        $failed = [];
        $entries = $files = ['live' => [], 'stage' => []];
        $count = $total = 0;
        foreach ($rows as $row) {
            switch ($row[0]) {
                case 'V':
                    $loader = $row[1];
                    break;
                case 'D':
                    if ($row[2] !== '1') {
                        $failed[] = $row[1];
                    }
                    break;
                case 'F':
                    // Without a record of Steam the mod is as new as its folder.
                    $entries[$row[1]][$row[2]] = ['stamp' => (int) $row[3], 'updated' => (int) $row[4] ?: (int) $row[3]];
                    break;
                case 'M':
                case 'X':
                    if (++$count > self::FILES || $total > self::TOTAL) {
                        throw new Problem('report_large');
                    }
                    $key = str_starts_with($row[2], 'mods/') ? $row[2] : strtok($row[2], '/');
                    if ($key === $row[2]) {
                        $entries[$row[1]][$key] = ['stamp' => (int) $row[4], 'updated' => 0];
                    }
                    if ($row[0] === 'M') {
                        $files[$row[1]][$key][] = $file = self::file($row);
                        $total += count($file['refs'] ?? []) + count($file['weak'] ?? []);
                    }
                    break;
            }
        }
        if ($loader === null) {
            throw new Problem('loader_unknown');
        }
        foreach ($entries as $place => $list) {
            foreach ($list as $key => $entry) {
                $entries[$place][$key] = self::entry((string) $key, $entry, array_filter($files[$place][$key] ?? []), $loader);
            }
        }

        return new self($loader, $entries['live'], $entries['stage'], $failed);
    }

    private static function file(array $row): ?array
    {
        [, , $path, $size, , $good, $loader, $name, $version, $length, $info] = $row;
        try {
            if (max(strlen($loader), strlen($name), strlen($version)) > self::TEXT) {
                throw new RuntimeException('Text too long');
            }
            $data = base64_decode($info, true);
            if ((int) $length !== strlen($data)) {
                $data = @gzinflate($data, 4194304);
            }
            if ($data === false) {
                throw new RuntimeException('Info damaged');
            }

            return self::properties($data) + ['name' => $name, 'version' => $version, 'loader' => $loader, 'size' => (int) $size,
                'good' => $good === '1'];
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Reads the build properties of a mod. The order follows BuildProperties.ReadFromStream of tModLoader.
     *
     * @return array{side: string, title: ?string, refs: array<string, ?string>, weak: array<string, ?string>}
     */
    public static function properties(string $data): array
    {
        $at = 0;
        $text = function () use ($data, &$at): string {
            $length = $shift = 0;
            do {
                $byte = ord($data[$at++] ?? throw new RuntimeException('Info too short'));
                $length |= ($byte & 127) << $shift;
                $shift += 7;
            } while ($byte > 127 && $shift < 29);
            if ($length > strlen($data) - $at) {
                throw new RuntimeException('Info too short');
            }
            $value = substr($data, $at, $length);
            $at += $length;

            return $value;
        };
        $lists = ['refs' => [], 'weak' => []];
        $side = 'Both';
        $title = null;
        while (($tag = $text()) !== '') {
            switch ($tag) {
                case 'dllReferences':
                case 'sortAfter':
                case 'sortBefore':
                case 'modReferences':
                case 'weakReferences':
                    while (($entry = $text()) !== '') {
                        if (strlen($entry) > self::TEXT || count($lists['refs']) + count($lists['weak']) >= self::ENTRIES) {
                            throw new RuntimeException('Too many references');
                        }
                        [$name, $version] = explode('@', $entry, 2) + [1 => null];
                        if ($tag === 'modReferences') {
                            $lists['refs'][$name] = $version;
                        } elseif ($tag === 'weakReferences') {
                            $lists['weak'][$name] = $version;
                        }
                    }
                    break;
                case 'side':
                    $side = self::SIDES[ord($data[$at++] ?? "\0")] ?? 'Both';
                    break;
                case 'displayName':
                    // Colours and items in chat notation, for example [c/FF0000:Name].
                    $title = trim(preg_replace(['~\[c/[0-9a-f]+:([^\]]*)\]~i', '~\[i[^\]]*\]~i'], ['$1', ''], mb_scrub(mb_strcut($text(), 0, self::TEXT))));
                    break;
                case 'author':
                case 'version':
                case 'homepage':
                case 'description':
                case 'eacPath':
                case 'buildVersion':
                case 'modSource':
                    $text();
                    break;
                    // All other entries are flags without a value.
            }
        }

        return ['side' => $side, 'title' => $title ?: null] + $lists;
    }

    private static function entry(string $key, array $entry, array $files, string $loader): array
    {
        $file = self::select($files, $loader);

        // Without a usable file the newest one still tells the name.
        return $entry + ($file ?? ($files ? end($files) : [])) + ['name' => null, 'version' => null, 'loader' => null, 'side' => 'Both',
            'title' => null, 'refs' => [], 'weak' => [], 'size' => 0, 'good' => false] + ['key' => $key, 'usable' => $file !== null];
    }

    /** Chooses the file tModLoader would load. It loads an unsuitable one if there is no other, this returns null then. */
    public static function select(array $files, string $loader): ?array
    {
        $files = array_filter($files, fn ($file) => self::suits($file['loader'], $loader));
        usort($files, fn ($a, $b) => version_compare($b['version'], $a['version']) ?: version_compare($b['loader'], $a['loader']));

        return $files[0] ?? null;
    }

    public static function suits(string $built, string $loader): bool
    {
        $month = fn (string $version) => implode('.', array_slice(explode('.', $version), 0, 2));

        return self::stream($built) === self::stream($loader) && self::stream($built) !== 'none' && version_compare($month($built), $month($loader), '<=');
    }

    /** Mods only work with the tModLoader versions of one Terraria release. Same limits as GetBrowserVersionNumber of tModLoader. */
    private static function stream(string $version): string
    {
        return match (true) {
            version_compare($version, '0.12', '<') => '1.3',
            version_compare($version, '2022.10', '<') => '1.4.3',
            version_compare($version, '2023.3.85', '<') => 'none',
            default => '1.4.4',
        };
    }
}
