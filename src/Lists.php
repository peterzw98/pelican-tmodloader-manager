<?php

namespace TmodLoaderManager;

/** Reads what users enter or upload: links, Workshop IDs and the two files of a mod pack. */
final class Lists
{
    public const LIMIT = 500;

    /**
     * Links, IDs and collections from a text field, separated by spaces, commas or lines.
     *
     * @return string[]
     */
    public static function links(string $text): array
    {
        $ids = [];
        foreach (preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (preg_match('~\A(?:https?://)?(?:www\.)?steamcommunity\.com/(?:sharedfiles|workshop)/filedetails/?\?(.+)\z~i', $part, $match)) {
                parse_str(strtok($match[1], '#'), $query);
                $part = is_string($query['id'] ?? null) ? $query['id'] : '';
            }
            $ids[] = self::id($part) ?? throw new Problem('link_invalid');
        }

        return self::limited($ids);
    }

    /**
     * Combines the uploaded files. Which one is which follows from the content, because browsers may rename them.
     *
     * @param  string[]  $contents
     * @return array{ids: ?string[], names: ?string[]}
     */
    public static function files(array $contents): array
    {
        $result = ['ids' => null, 'names' => null];
        foreach ($contents as $content) {
            $content = trim(preg_replace('/\A\xEF\xBB\xBF/', '', $content));
            $kind = str_starts_with($content, '[') ? 'names' : 'ids';
            if ($result[$kind] !== null) {
                throw new Problem('list_twice');
            }
            $result[$kind] = $kind === 'names' ? self::names($content) : self::install($content);
        }
        if (!$result['ids'] && !$result['names']) {
            throw new Problem('list_empty');
        }

        return $result;
    }

    /** @return string[] */
    private static function install(string $content): array
    {
        $ids = [];
        foreach (preg_split('/\R/', $content) as $number => $line) {
            if (($line = trim($line)) !== '') {
                $ids[] = self::id($line) ?? throw new Problem('list_line', ['line' => $number + 1]);
            }
        }

        return self::limited($ids);
    }

    /** @return string[] */
    public static function names(string $content): array
    {
        $names = json_decode($content, true, 4);
        if (!is_array($names) || !array_is_list($names)) {
            throw new Problem('list_json');
        }
        foreach ($names as $name) {
            // Internal names are C# identifiers.
            if (!is_string($name) || !preg_match('/\A[\p{L}_][\p{L}\p{N}_]{0,127}\z/u', $name)) {
                throw new Problem('list_json');
            }
        }

        return self::limited($names);
    }

    private static function id(string $text): ?string
    {
        return preg_match('/\A[1-9][0-9]{0,19}\z/', $text) ? $text : null;
    }

    private static function limited(array $entries): array
    {
        $entries = array_values(array_unique($entries));
        if (count($entries) > self::LIMIT) {
            throw new Problem('list_long', ['limit' => self::LIMIT]);
        }

        return $entries;
    }
}
