<?php

namespace TmodLoaderManager;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use RuntimeException;

/** Files of one server, seen through Wings. */
final class Disk
{
    private DaemonFileRepository $files;

    /** @var array<string, array<string, array>> */
    private array $listings = [];

    public function __construct(Server $server)
    {
        $this->files = app(DaemonFileRepository::class)->setServer($server);
    }

    /** @return array<string, array> Entries by name, empty if the folder does not exist */
    public function list(string $path): array
    {
        if (!isset($this->listings[$path])) {
            if ($path !== '') {
                $parent = str_contains($path, '/') ? dirname($path) : '';
                $entry = $this->list($parent)[basename($path)] ?? null;
                if (!$entry) {
                    return [];
                }
                if (!($entry['directory'] ?? false) || ($entry['symlink'] ?? true)) {
                    throw new Problem('folder_unsafe', ['folder' => $path]);
                }
            }
            $this->listings[$path] = array_column($this->files->getDirectory('/'.$path) ?? [], null, 'name');
        }

        return $this->listings[$path];
    }

    public function forget(): void
    {
        $this->listings = [];
    }

    public function exists(string $path): bool
    {
        return isset($this->list(str_contains($path, '/') ? dirname($path) : '')[basename($path)]);
    }

    public function read(string $path, int $limit): ?string
    {
        try {
            return $this->exists($path) ? $this->files->getContent('/'.$path, $limit) : null;
        } catch (FileNotFoundException) {
            return null;
        }
    }

    public function delete(string $path): void
    {
        if ($this->exists($path)) {
            $this->files->deleteFiles('/', [$path])->throw();
            $this->forget();
            if ($this->exists($path)) {
                throw new RuntimeException('Not deleted: '.$path);
            }
        }
    }

    /** Active mods. The server writes this file again at each start. */
    public const ACTIVE = 'mods/enabled.json';

    /** @return ?string[] Null if the file cannot be read. Taking it for empty would switch off all mods. */
    public static function active(?string $content): ?array
    {
        $content = trim(preg_replace('/\A\xEF\xBB\xBF/', '', $content ?? ''));
        $names = $content === '' ? [] : json_decode($content, true, 4);

        return is_array($names) && array_is_list($names) && array_filter($names, is_string(...)) === $names ? $names : null;
    }

    public function writeActive(?string $content): void
    {
        if ($content === null) {
            $this->delete(self::ACTIVE);

            return;
        }
        $this->files->putContent('/'.self::ACTIVE, $content)->throw();
        $this->forget();
        if ($this->read(self::ACTIVE, 1048576) !== $content) {
            throw new RuntimeException('Written file differs');
        }
    }

    /**
     * Renames each group completely before the next one. Wings reports success even if a source is missing, so the result is checked.
     * Moves that are already done are skipped, which allows to repeat an interrupted change and to undo half of one.
     */
    public function move(array $groups, bool $partial = false): void
    {
        foreach ($groups as $group) {
            $this->forget();
            $open = array_values(array_filter($group, fn ($move) => $this->exists($move['from'])));
            $open = $partial ? array_values(array_filter($open, fn ($move) => !$this->exists($move['to']))) : $open;
            if ($open) {
                $this->files->renameFiles('/', $open)->throw();
                $this->forget();
            }
            foreach ($partial ? $open : $group as $move) {
                if ($this->exists($move['from']) || !$this->exists($move['to'])) {
                    throw new RuntimeException('Not moved: '.$move['from']);
                }
            }
        }
    }

    /** @return array<int|string, int> Modification time of every installed mod by key */
    public function mods(): array
    {
        $mods = [];
        foreach ($this->list(rtrim(Plan::path(''), '/')) as $name => $entry) {
            if (($entry['directory'] ?? false) && !($entry['symlink'] ?? true) && preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $name)) {
                $mods[$name] = strtotime($entry['modified']);
            }
        }
        foreach ($this->list('mods') as $name => $entry) {
            if (($entry['file'] ?? false) && !($entry['symlink'] ?? true) && str_ends_with((string) $name, '.tmod')) {
                $mods["mods/$name"] = strtotime($entry['modified']);
            }
        }

        return $mods;
    }

    public function hasWorld(): bool
    {
        return (bool) array_filter(array_keys($this->list('saves/Worlds')), fn ($name) => str_ends_with((string) $name, '.wld'));
    }
}
