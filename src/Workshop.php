<?php

namespace TmodLoaderManager;

use Illuminate\Http\Client\{ConnectionException, PendingRequest, Pool, Response};
use Illuminate\Support\Facades\{Cache, Http, RateLimiter};
use RuntimeException;

/** Steam Workshop. Details and collections work without a key, the search and the lookup of names need one. */
final class Workshop
{
    public const APP = 1281930;

    private const API = 'https://api.steampowered.com/';

    /** Requests with the key for each user and hour. Steam allows 100,000 a day for the whole panel. */
    private const QUOTA = 1000;

    /** For all users together in one day */
    private const TOTAL = 90000;

    private const SORT = ['popular' => 9, 'updated' => 21, 'text' => 12];

    public static function searchable(): bool
    {
        return config('tmodloader-manager.steam_key') !== '';
    }

    /**
     * @param  string[]  $ids
     * @return array<int|string, array> Only entries that can be downloaded
     */
    public static function details(array $ids): array
    {
        $found = [];
        $missing = [];
        foreach ($ids as $id) {
            $entry = Cache::get("tmm:item:$id");
            if ($entry === null) {
                $missing[] = $id;
            } elseif ($entry) {
                $found[$id] = $entry;
            }
        }
        foreach (array_chunk($missing, 100) as $chunk) {
            $entries = [];
            foreach (self::fetch($chunk) as $item) {
                $entries[$item['publishedfileid'] ?? ''] = self::entry($item);
            }
            foreach ($chunk as $id) {
                $entry = $entries[$id] ?? null;
                Cache::put("tmm:item:$id", $entry ?? false, 300);
                if ($entry) {
                    $found[$id] = $entry;
                }
            }
        }

        return $found;
    }

    private static function fetch(array $ids): array
    {
        if (self::searchable()) {
            self::quota(1);
            $response = self::send(fn () => self::client()->get(self::API.'IPublishedFileService/GetDetails/v1/', ['input_json' => json_encode([
                'publishedfileids' => $ids, 'includechildren' => true, 'includekvtags' => true, 'includetags' => true, 'short_description' => true,
            ])]));
            // An invalid key must not stop what works without one.
            if ($response->successful()) {
                return self::items($response);
            }
        }

        return self::items(self::send(fn () => Http::connectTimeout(5)->timeout(20)->asForm()->post(self::API.'ISteamRemoteStorage/GetPublishedFileDetails/v1/',
            ['itemcount' => count($ids), 'publishedfileids' => $ids])));
    }

    /** Every action on the page asks Steam. If it does not answer, the next ones fail at once instead of waiting again. */
    private static function send(callable $request): mixed
    {
        if (Cache::has('tmm:steam:down')) {
            throw new RuntimeException('Steam did not answer a moment ago');
        }
        try {
            $result = $request();
        } catch (ConnectionException $e) {
            Cache::put('tmm:steam:down', true, 30);
            throw $e;
        }
        foreach (is_array($result) ? $result : [] as $response) {
            if (!$response instanceof Response) {
                Cache::put('tmm:steam:down', true, 30);
                throw new RuntimeException('Steam not reachable');
            }
        }

        return $result;
    }

    private static function quota(int $requests): void
    {
        $key = 'tmm:steam:'.(auth()->id() ?? 'system');
        if (RateLimiter::attempts($key) + $requests > self::QUOTA) {
            throw new Problem('steam_limit');
        }
        if (RateLimiter::attempts('tmm:steam') + $requests > self::TOTAL) {
            throw new Problem('steam_total');
        }
        RateLimiter::increment($key, 3600, $requests);
        RateLimiter::increment('tmm:steam', 86400, $requests);
    }

    /**
     * Replaces collections by the entries in them, also those of collections within collections.
     *
     * @param  string[]  $ids
     * @return string[]
     */
    public static function expand(array $ids): array
    {
        $result = [];
        $asked = $open = array_fill_keys($ids, true);
        while ($open) {
            $next = [];
            foreach (array_chunk(array_map(strval(...), array_keys($open)), 100) as $chunk) {
                $response = self::send(fn () => Http::connectTimeout(5)->timeout(20)->asForm()->post(self::API.'ISteamRemoteStorage/GetCollectionDetails/v1/',
                    ['collectioncount' => count($chunk), 'publishedfileids' => $chunk]))->throw();
                $collections = array_column($response->json('response.collectiondetails') ?? throw new RuntimeException('Unexpected answer of Steam'), null, 'publishedfileid');
                foreach ($chunk as $id) {
                    if ((int) ($collections[$id]['result'] ?? 0) !== 1) {
                        $result[$id] = true;
                    }
                    foreach ($collections[$id]['children'] ?? [] as $child) {
                        $type = $child['filetype'] ?? null;
                        if ($type === 0) {
                            $result[$child['publishedfileid']] = true;
                        } elseif ($type === 2 && !isset($asked[$child['publishedfileid']])) {
                            // Collections may contain each other.
                            $asked[$child['publishedfileid']] = $next[$child['publishedfileid']] = true;
                        }
                    }
                }
            }
            if (count($result) > Lists::LIMIT || count($asked) > Lists::LIMIT) {
                throw new Problem('list_long', ['limit' => Lists::LIMIT]);
            }
            $open = $next;
        }

        return array_map(strval(...), array_keys($result));
    }

    /**
     * Finds the entries for internal mod names.
     *
     * @param  string[]  $names
     * @return array<string, string[]> Workshop IDs for each name. More than one means that the name is ambiguous.
     */
    public static function named(array $names): array
    {
        $found = [];
        foreach ($names as $name) {
            if (($ids = Cache::get(self::nameKey($name))) !== null) {
                $found[$name] = $ids;
            }
        }
        $names = array_values(array_filter($names, fn ($name) => !isset($found[$name])));
        self::quota(count($names));
        foreach (array_chunk($names, 10) as $chunk) {
            $responses = self::send(fn () => Http::pool(fn (Pool $pool) => array_map(fn ($name) => $pool->as($name)
                ->withHeaders(['x-webapi-key' => config('tmodloader-manager.steam_key')])->connectTimeout(5)->timeout(20)
                ->get(self::API.'IPublishedFileService/QueryFiles/v1/', self::query(['required_kv_tags' => [['key' => 'name', 'value' => $name]]], 1, 10)), $chunk)));
            foreach ($chunk as $name) {
                self::allowed($responses[$name]);
                $found[$name] = [];
                foreach (self::items($responses[$name]) as $item) {
                    // Steam ignores a filter it does not understand, and it ignores upper and lower case.
                    $entry = self::entry($item);
                    if ($entry && $entry['name'] === $name) {
                        $found[$name][] = $entry['id'];
                    }
                }
                Cache::put(self::nameKey($name), $found[$name], 3600);
            }
        }

        return $found;
    }

    private static function nameKey(string $name): string
    {
        return 'tmm:name:'.hash('sha256', $name);
    }

    /** @return array{items: array<int|string, array>, total: int} */
    public static function search(string $text, string $sort, int $page, int $perPage): array
    {
        $text = trim(mb_substr($text, 0, 70));

        return Cache::remember('tmm:search:'.hash('sha256', serialize([$text, $sort, $page, $perPage])), 300, function () use ($text, $sort, $page, $perPage) {
            $order = self::SORT[$text !== '' && $sort === 'popular' ? 'text' : $sort] ?? self::SORT['popular'];
            self::quota(1);
            $response = self::send(fn () => self::client()->get(self::API.'IPublishedFileService/QueryFiles/v1/',
                self::query(['query_type' => $order, 'search_text' => $text, 'requiredtags' => ['1.4.4']], $page, $perPage)));
            self::allowed($response);
            $items = [];
            foreach (self::items($response) as $item) {
                if ($entry = self::entry($item)) {
                    $items[$entry['id']] = $entry;
                }
            }

            return ['items' => $items, 'total' => (int) $response->json('response.total')];
        });
    }

    private static function query(array $filter, int $page, int $perPage): array
    {
        return ['input_json' => json_encode($filter + ['query_type' => 0, 'page' => $page, 'numperpage' => $perPage, 'appid' => self::APP,
            'return_kv_tags' => true, 'return_tags' => true, 'return_children' => true, 'return_short_description' => true, 'return_previews' => true])];
    }

    private static function client(): PendingRequest
    {
        return Http::withHeaders(['x-webapi-key' => config('tmodloader-manager.steam_key')])->connectTimeout(5)->timeout(20);
    }

    private static function allowed(Response $response): void
    {
        if (in_array($response->status(), [401, 403], true)) {
            throw new Problem('steam_key');
        }
    }

    private static function items(Response $response): array
    {
        $answer = $response->throw()->json('response');
        // A search without a match only contains the number.
        $items = $answer['publishedfiledetails'] ?? (isset($answer['total']) ? [] : null);

        return is_array($items) ? $items : throw new RuntimeException('Unexpected answer of Steam');
    }

    private static function entry(array $item): ?array
    {
        $id = (string) ($item['publishedfileid'] ?? '');
        if ((int) ($item['result'] ?? 0) !== 1 || (int) ($item['consumer_app_id'] ?? $item['consumer_appid'] ?? 0) !== self::APP
            || !empty($item['banned']) || !preg_match('/\A[1-9][0-9]{0,19}\z/', $id)) {
            return null;
        }
        $tags = array_map(strtolower(...), array_column($item['tags'] ?? [], 'tag'));
        $values = array_column($item['kvtags'] ?? [], 'value', 'key');
        $image = $item['preview_url'] ?? null;
        $versions = [];
        // For example "2026.9:1.2;2026.10:1.3": the version of the mod for each tModLoader release.
        foreach (explode(';', $values['versionsummary'] ?? '') as $part) {
            if (str_contains($part, ':')) {
                [$release, $version] = explode(':', $part, 2);
                $versions[$release] = $version;
            }
        }

        return [
            'id' => $id,
            'title' => mb_substr((string) ($item['title'] ?? $id), 0, 200),
            'description' => mb_substr(trim(preg_replace('~https?://\S+\s*~', '', (string) ($item['short_description'] ?? ''))), 0, 300),
            'image' => is_string($image) && preg_match('~\Ahttps://[a-z0-9.-]+\.(?:steamusercontent\.com|akamaihd\.net|steamstatic\.com)/~', $image) ? $image : null,
            'size' => (int) ($item['file_size'] ?? 0),
            'updated' => (int) ($item['time_updated'] ?? 0),
            'subscriptions' => (int) ($item['subscriptions'] ?? 0),
            'client' => in_array('client', $tags, true),
            'name' => $values['name'] ?? null,
            // Only known with a key: Workshop IDs of required mods and one version for each tModLoader release.
            'children' => array_map(strval(...), array_column(array_filter($item['children'] ?? [], fn ($child) => ($child['file_type'] ?? 0) === 0), 'publishedfileid')),
            'releases' => array_values(array_filter(array_map(fn ($part) => strtok($part, ':'), explode(';', $values['versionsummary'] ?? '')))),
            'versions' => $versions,
        ];
    }
}
