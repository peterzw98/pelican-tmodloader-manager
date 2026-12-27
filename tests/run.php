<?php

// Logic without network and server. Runs inside the panel container, see panel.sh.
use TmodLoaderManager\{InstallScript, Lists, Plan, Problem, Report};

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("FAILED $test");
    }
    echo "OK $test\n";
}

function rejects(callable $fn, string $key, string $test): void
{
    try {
        $fn();
    } catch (Problem $e) {
        check($e->data()['key'] === $key, "$test ({$e->data()['key']})");

        return;
    } catch (InvalidArgumentException|RuntimeException $e) {
        check($key === '', "$test ({$e->getMessage()})");

        return;
    }
    throw new RuntimeException("FAILED $test: accepted");
}

// Uploaded lists
check(Lists::files(["\xEF\xBB\xBF123\r\n456\r\n\r\n123\r\n"]) === ['ids' => ['123', '456'], 'names' => null], 'install.txt with BOM, Windows lines and duplicates');
check(Lists::files(["[\n \"CalamityMod\",\"MagicStorage\"\n]", "42"]) === ['ids' => ['42'], 'names' => ['CalamityMod', 'MagicStorage']], 'both files in any order');
foreach (['12;rm -rf /', '$(id)', '-1', '0', '123456789012345678901', "1\0002"] as $line) {
    rejects(fn () => Lists::files(["1\n$line"]), 'list_line', 'refused line '.json_encode($line));
}
foreach (['[1]', '["../x"]', '[{"a":1}]', '["a b"]', '["x"', '["'.str_repeat('a', 200).'"]'] as $json) {
    rejects(fn () => Lists::files([$json]), 'list_json', 'refused json '.substr($json, 0, 12));
}
rejects(fn () => Lists::files(['', '']), 'list_twice', 'two lists of the same kind');
rejects(fn () => Lists::files(['[]']), 'list_empty', 'empty list');
rejects(fn () => Lists::files([implode("\n", range(1, 501))]), 'list_long', 'too many mods');
check(Lists::links("https://steamcommunity.com/sharedfiles/filedetails/?id=11&searchtext=a#x, 22\nsteamcommunity.com/workshop/filedetails/?l=german&id=33") === ['11', '22', '33'], 'links');
foreach (['https://evil.example/?id=1', 'https://steamcommunity.com.evil.example/sharedfiles/filedetails/?id=1', 'https://steamcommunity.com/sharedfiles/filedetails/?id[]=1', 'abc'] as $link) {
    rejects(fn () => Lists::links($link), 'link_invalid', "refused link $link");
}

// Script
$nonce = '00000000-0000-4000-8000-000000000001';
$script = InstallScript::render($nonce, ['11', '22']);
check(str_contains($script, "\nids=(11 22)\n") && !str_contains($script, '@IDS@') && !str_contains($script, '@NONCE@'), 'script contains the IDs');
rejects(fn () => InstallScript::render($nonce, ['1; reboot']), '', 'script refuses commands');
rejects(fn () => InstallScript::render("x'\nreboot", []), '', 'script refuses another nonce');

// Versions, same rules as tModLoader
check(Report::suits('2026.7.3.0', '2026.10.3.1') && Report::suits('2026.10.9.9', '2026.10.3.1'), 'older month and same month');
check(!Report::suits('2026.11.0.0', '2026.10.3.1') && !Report::suits('2022.9.47.85', '2026.10.3.1') && !Report::suits('2023.1.1.1', '2023.2.1.1'), 'newer month, old Terraria and transitional versions');
$file = fn ($version, $loader) => ['version' => $version, 'loader' => $loader];
check(Report::select([$file('0.9', '2026.9.1.0'), $file('0.10', '2026.7.1.0'), $file('0.11', '2026.11.1.0')], '2026.10.3.1') === $file('0.10', '2026.7.1.0'), 'newest usable version, compared as numbers');
check(Report::select([$file('1.0', '2022.9.1.0')], '2026.10.3.1') === null, 'nothing usable');

// Build properties and report
$text = fn (string $value) => chr(strlen($value)).$value;
$info = $text('author').$text('A').$text('modReferences').$text('Lib@1.2').$text('Other').$text('').$text('weakReferences').$text('Weak@3.0').$text('')
    .$text('noCompile').$text('libraryMod').$text('side')."\x03".$text('displayName').$text('[c/FF0000:Red] Mod').$text('');
$properties = ['side' => 'NoSync', 'title' => 'Red Mod', 'refs' => ['Lib' => '1.2', 'Other' => null], 'weak' => ['Weak' => '3.0']];
check(Report::properties($info) === $properties, 'build properties');
rejects(fn () => Report::properties("\x7Fabc"), '', 'length beyond the end');
rejects(fn () => Report::properties("\xFF\xFF\xFF\xFF\xFF\xFF"), '', 'endless length');
rejects(fn () => Report::properties(''), '', 'empty properties');
$row = fn (...$cells) => implode("\t", $cells);
$mod = fn ($place, $path, $name, $version, $loader, $data = null, $size = null) => $row('M', $place, $path, 100, 5, 1, $loader, $name, $version, $size ?? strlen($info), base64_encode($data ?? $info));
$lines = [$row('TMM', $nonce), $row('V', '2026.10.3.1'), $row('D', 11, 1), $row('D', 22, 0), $row('F', 'stage', 11, 7, 99),
    $mod('stage', '11/2026.9/Red.tmod', 'Red', '1.5', '2026.9.1.0'), $mod('stage', '11/2026.7/Red.tmod', 'Red', '1.4', '2026.7.1.0', gzdeflate($info)),
    $row('F', 'live', 33, 8, 0), $mod('live', '33/2026.12/New.tmod', 'New', '2.0', '2026.12.1.0'), $row('F', 'live', 44, 8, 0), $row('X', 'live', '44/Bad.tmod', 1, 1),
    $mod('live', 'mods/Own.tmod', 'Own', '1.0', '2026.10.1.0'), $row('END')];
$report = Report::parse(implode("\n", $lines)."\n", $nonce);
check($report->loader === '2026.10.3.1' && $report->failed === ['22'], 'report');
check($report->stage[11]['version'] === '1.5' && $report->stage[11]['usable'] && $report->stage[11]['updated'] === 99, 'downloaded mod');
check(!$report->live[33]['usable'] && $report->live[33]['name'] === 'New' && !$report->live[44]['usable'], 'mods that do not fit or cannot be read');
check($report->live['mods/Own.tmod']['usable'] && $report->live['mods/Own.tmod']['stamp'] === 5, 'mod added by hand');
check(Report::parse(implode("\n", $lines), str_replace('1', '2', $nonce)) === null, 'report of another run');
check(Report::parse(implode("\n", array_slice($lines, 0, -1)), $nonce) === null, 'unfinished report');
rejects(fn () => Report::parse(implode("\n", [$lines[0], 'END']), $nonce), 'loader_unknown', 'no tModLoader');
$bomb = Report::parse(implode("\n", [$lines[0], $lines[1], $row('F', 'live', 5, 1, 1), $mod('live', '5/a.tmod', 'A', '1', '2026.9', gzdeflate(str_repeat('a', 9000000)), 9000000), 'END']), $nonce);
check(!$bomb->live[5]['usable'], 'properties that unpack to too much');

// Results of a change
$m = fn ($name, $version = '1.0', $refs = [], $more = []) => $more + ['name' => $name, 'title' => $name, 'version' => $version, 'loader' => '2026.9', 'side' => 'Both',
    'refs' => $refs, 'weak' => [], 'usable' => true, 'good' => true, 'key' => $name];
$v = '2026.10.3.1';
$before = [1 => $m('Lib', '1.2'), 2 => $m('Main', '1.0', ['Lib' => '1.1'])];
check(Plan::resolve($before, $before, ['Lib'], ['enable' => ['2']], $v)['active'] === ['Lib', 'Main'], 'enable');
check(Plan::resolve($before, $before, [], ['enable' => ['2']], $v)['active'] === ['Main', 'Lib'], 'an installed dependency is switched on too');
check(Plan::resolve($before, $before, ['Lib', 'Main'], ['enable' => ['2'], 'exclusive' => true], $v)['active'] === ['Main', 'Lib'], 'a list keeps an installed dependency active');
rejects(fn () => Plan::resolve([2 => $before[2]], [2 => $before[2]], [], ['enable' => ['2']], $v), 'dependency', 'enable without dependency');
rejects(fn () => Plan::resolve($before, $before, ['Lib', 'Main'], ['disable' => ['1']], $v), 'dependency', 'disable what another mod needs');
rejects(fn () => Plan::resolve($before, [2 => $before[2]], ['Lib', 'Main'], [], $v), 'dependency', 'remove what another mod needs');
check(Plan::resolve($before, [1 => $before[1]], ['Lib', 'Main'], [], $v)['active'] === ['Lib'], 'remove');
rejects(fn () => Plan::resolve($before, [1 => $m('Lib', '1.0')] + $before, ['Lib', 'Main'], [], $v), 'dependency_version', 'dependency too old');
rejects(fn () => Plan::resolve($before, [1 => $m('Lib', '2.0')] + $before, ['Lib', 'Main'], [], $v), 'dependency_version', 'other major version');
rejects(fn () => Plan::resolve($before, $before + [3 => $m('New', '1', [], ['usable' => false])], ['Lib'], ['enable' => ['3']], $v), 'incompatible', 'mod for another tModLoader');
rejects(fn () => Plan::resolve($before, $before + [3 => $m('New', '1', [], ['good' => false])], ['Lib'], ['enable' => ['3']], $v), 'damaged', 'wrong checksum');
$broken = $before + [3 => $m('Old', '1', ['Gone' => null]), 4 => $m('Free')];
check(Plan::resolve($broken, $broken, ['Old'], ['enable' => ['4']], $v)['active'] === ['Old', 'Free'], 'existing faults do not block other changes');
$circle = [1 => $m('A', '1', ['B' => null]), 2 => $m('B', '1', ['A' => null])];
check(Plan::resolve([], $circle, [], ['enable' => ['1', '2']], $v)['active'] === ['A', 'B'], 'mods that need each other');
$result = Plan::resolve($before, $before + [3 => $m('Hud', '1', [], ['side' => 'Client']), 4 => $m('Extra')], ['Main', 'Lib'], ['enable' => ['3', '4'], 'exclusive' => true], $v);
check($result['active'] === ['Extra'] && $result['client'] === ['Hud'], 'list switches others off and skips client mods');
$result = Plan::resolve($before, $before + ['mods/Own.tmod' => $m('Own')], [], ['enable' => ['1', '2'], 'exclusive' => true, 'names' => ['Lib', 'Own', 'Nowhere']], $v);
check($result['active'] === ['Lib', 'Own'] && $result['absent'] === ['Nowhere'], 'names decide which mods are active');
$two = [1 => $m('Lib', '1.0'), 'mods/Lib.tmod' => $m('Lib', '1.3'), 2 => $before[2]];
check(Plan::faults($two, ['Lib', 'Main'], $v) === [], 'the higher version of two copies counts');

// Order of the renames
$moves = Plan::moves([1 => [], 'mods/a.tmod' => []], ['1', '5'], ['mods/a.tmod']);
$content = 'steamapps/workshop/content/1281930';
check($moves === [[['from' => "$content/1", 'to' => '.tmodloader-manager/previous/1'], ['from' => 'mods/a.tmod', 'to' => '.tmodloader-manager/previous/mods/a.tmod']],
    [['from' => ".tmodloader-manager/stage/$content/1", 'to' => "$content/1"], ['from' => ".tmodloader-manager/stage/$content/5", 'to' => "$content/5"]]], 'old folders leave before new ones arrive');
check(Plan::reverse(Plan::reverse($moves)) === $moves && Plan::reverse($moves)[0][0]['from'] === "$content/1", 'renames backwards');

[$manifest, $update] = array_map(fn ($file) => json_decode(file_get_contents(dirname(__DIR__)."/$file.json"), true), ['plugin', 'update']);
check($update['*']['version'] === $manifest['version'], 'the update button offers this version');
