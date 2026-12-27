<?php

namespace TmodLoaderManager;

use Illuminate\Http\Client\{PendingRequest, Pool, Response};
use Illuminate\Support\Facades\{Cache, Http};
use RuntimeException;

/** Steam Workshop. Details and collections work without a key, the search and the lookup of names need one. */
final class Workshop
{
    public const APP = 1281930;

    private const API = 'https://api.steampowered.com/';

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
            $response = self::client()->get(self::API.'IPublishedFileService/GetDetails/v1/', ['input_json' => json_encode([
                'publishedfileids' => $ids, 'includechildren' => true, 'includekvtags' => true, 'includetags' => true, 'short_description' => true,
            ])]);
            // An invalid key must not stop what works without one.
            if ($response->successful()) {
                return self::items($response);
            }
        }

        return self::items(Http::connectTimeout(5)->timeout(20)->asForm()->post(self::API.'ISteamRemoteStorage/GetPublishedFileDetails/v1/',
            ['itemcount' => count($ids), 'publishedfileids' => $ids]));
    }

    /**
     * Replaces collections by the entries in them.
     *
     * @param  string[]  $ids
     * @return string[]
     */
    public static function expand(array $ids): array
    {
        $result = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $response = Http::connectTimeout(5)->timeout(20)->asForm()->post(self::API.'ISteamRemoteStorage/GetCollectionDetails/v1/',
                ['collectioncount' => count($chunk), 'publishedfileids' => $chunk])->throw();
            $collections = array_column($response->json('response.collectiondetails') ?? [], 'children', 'publishedfileid');
            foreach ($chunk as $id) {
                $children = array_filter($collections[$id] ?? [], fn ($child) => ($child['filetype'] ?? null) === 0);
                $result = [...$result, ...($children ? array_map(strval(...), array_column($children, 'publishedfileid')) : [$id])];
            }
        }
        $result = array_values(array_unique($result));
        if (count($result) > Lists::LIMIT) {
            throw new Problem('list_long', ['limit' => Lists::LIMIT]);
        }

        return $result;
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
        foreach (array_chunk($names, 10) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(fn ($name) => $pool->as($name)
                ->withHeaders(['x-webapi-key' => config('tmodloader-manager.steam_key')])->connectTimeout(5)->timeout(20)
                ->get(self::API.'IPublishedFileService/QueryFiles/v1/', self::query(['required_kv_tags' => [['key' => 'name', 'value' => $name]]], 1, 10)), $chunk));
            foreach ($chunk as $name) {
                if (!$responses[$name] instanceof Response) {
                    throw new RuntimeException('Steam not reachable');
                }
                self::allowed($responses[$name]);
                $found[$name] = [];
                foreach (self::items($responses[$name]) as $item) {
                    // Steam ignores a filter it does not understand, and it ignores upper and lower case.
                    $entry = self::entry($item);
                    if ($entry && $entry['name'] === $name) {
                        $found[$name][] = $entry['id'];
                    }
                }
            }
        }

        return $found;
    }

    /** @return array{items: array<int|string, array>, total: int} */
    public static function search(string $text, string $sort, int $page, int $perPage): array
    {
        $text = trim(mb_substr($text, 0, 70));

        return Cache::remember('tmm:search:'.hash('sha256', serialize([$text, $sort, $page, $perPage])), 300, function () use ($text, $sort, $page, $perPage) {
            $order = self::SORT[$text !== '' && $sort === 'popular' ? 'text' : $sort] ?? self::SORT['popular'];
            $response = self::client()->get(self::API.'IPublishedFileService/QueryFiles/v1/',
                self::query(['query_type' => $order, 'search_text' => $text, 'requiredtags' => ['1.4.4']], $page, $perPage));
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
        $items = $response->throw()->json('response.publishedfiledetails') ?? [];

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
        ];
    }
}
