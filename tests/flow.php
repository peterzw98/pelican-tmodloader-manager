<?php

// Whole changes against a small Wings and a small Steam in memory. Included by panel.php.
use App\Enums\{ContainerStatus, ServerState};
use App\Http\Controllers\Api\Remote\Servers\ServerInstallController;
use App\Http\Requests\Api\Remote\InstallationDataRequest;
use App\Models\{Server, User};
use App\Repositories\Daemon\{DaemonFileRepository, DaemonServerRepository};
use App\Filament\Server\Pages\Console;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Response as Answer;
use Illuminate\Support\Facades\{Http, RateLimiter, Schema};
use Livewire\Livewire;
use TmodLoaderManager\Filament\Server\Pages\Mods;
use TmodLoaderManager\{ApplyPlan, InstallScript, Operations, Preview, Problem, Report, Unlock, Workshop};

const CONTENT = 'steamapps/workshop/content/1281930';

/** Inserts a row and fills columns that must not be empty. */
function row(string $table, array $values): void
{
    foreach (Schema::getColumns($table) as $column) {
        if (!$column['nullable'] && $column['default'] === null && !$column['auto_increment'] && !array_key_exists($column['name'], $values)) {
            $values[$column['name']] = str_contains($column['type'], 'char') || str_contains($column['type'], 'text') ? '[]' : 0;
        }
    }
    DB::table($table)->insert($values);
}

function answer(int $status = 204): Answer
{
    return new Answer(new GuzzleHttp\Psr7\Response($status));
}

/** Paths with their content, null for folders. */
final class Wings
{
    public static array $tree = [];
    public static array $times = [];
    public static array $calls = [];
    public static bool $online = false;
    public static bool $syncs = true;
    public static ?string $broken = null;
    public static ?Closure $install = null;
    public static ?Closure $read = null;
    /** What the downloaded or installed mods say about themselves, by key */
    public static array $mods = [];

    public static function report(string $nonce, array $ids): string
    {
        $text = fn ($value) => chr(strlen($value)).$value;
        $line = function (string $place, string $key, int $time) use ($text) {
            [$name, $refs] = self::$mods[$key];
            $info = $text('modReferences').implode('', array_map($text, $refs)).$text('').$text('');
            $path = str_starts_with($key, 'mods/') ? $key : "$key/$name.tmod";

            return (str_starts_with($key, 'mods/') ? '' : "F\t$place\t$key\t$time\t100\n")."M\t$place\t$path\t9\t$time\t1\t2026.9.1.0\t$name\t1.0\t".strlen($info)."\t".base64_encode($info)."\n";
        };
        $lines = "TMM\t$nonce\nV\t2026.10.3.1\n";
        foreach ($ids as $id) {
            $lines .= "D\t$id\t1\n".$line('stage', $id, self::$times[InstallScript::FOLDER.'/stage/'.CONTENT."/$id"] ?? 1000);
        }
        foreach (array_keys(self::$tree) as $path) {
            $key = str_starts_with($path, 'mods/') ? $path : (dirname($path) === CONTENT ? basename($path) : null);
            if ($key !== null && isset(self::$mods[$key])) {
                $lines .= $line('live', $key, self::$times[$path] ?? 1000);
            }
        }

        return $lines."END\n";
    }

    public static function folder(string $path): void
    {
        for (; $path !== '.'; $path = dirname($path)) {
            self::$tree += [$path => null];
        }
    }

    public static function move(string $from, string $to): void
    {
        foreach ([self::$tree, self::$times] as $which => $list) {
            foreach ($list as $path => $value) {
                if ($path === $from || str_starts_with($path, "$from/")) {
                    unset($list[$path]);
                    $list[$to.substr($path, strlen($from))] = $value;
                }
            }
            $which ? self::$times = $list : self::$tree = $list;
        }
    }
}

app()->bind(DaemonFileRepository::class, fn () => new class extends DaemonFileRepository {
    public function getDirectory(string $path): array
    {
        $path = trim($path, '/');
        $names = array_filter(array_keys(Wings::$tree), fn ($entry) => (dirname($entry) === '.' ? '' : dirname($entry)) === $path);

        return array_map(fn ($entry) => ['name' => basename($entry), 'directory' => Wings::$tree[$entry] === null, 'file' => Wings::$tree[$entry] !== null,
            'symlink' => false, 'modified' => gmdate('c', Wings::$times[$entry] ?? 1000)], array_values($names));
    }

    public function getContent(string $path, ?int $notLargerThan = null): string
    {
        if (Wings::$read) {
            (Wings::$read)(trim($path, '/'));
        }

        return Wings::$tree[trim($path, '/')];
    }

    public function putContent(string $path, string $content): Answer
    {
        Wings::$tree[trim($path, '/')] = $content;

        return answer();
    }

    public function renameFiles(?string $root, array $files): Answer
    {
        // Like Wings: a missing source is skipped without an error.
        foreach ($files as ['from' => $from, 'to' => $to]) {
            if ($from === Wings::$broken) {
                return answer(500);
            }
            if (array_key_exists($from, Wings::$tree)) {
                check(!array_key_exists($to, Wings::$tree), "target is free: $to");
                Wings::folder(dirname($to));
                Wings::move($from, $to);
            }
        }

        return answer();
    }

    public function deleteFiles(?string $root, array $files): Answer
    {
        foreach ($files as $gone) {
            Wings::$tree = array_filter(Wings::$tree, fn ($path) => $path !== $gone && !str_starts_with($path, "$gone/"), ARRAY_FILTER_USE_KEY);
        }

        return answer();
    }
});
app()->bind(DaemonServerRepository::class, fn () => new class extends DaemonServerRepository {
    public function getState(int $timeout = 1): ?ContainerStatus
    {
        return Wings::$online ? ContainerStatus::Running : ContainerStatus::Offline;
    }

    public function getDetails(int $timeout = 1): array
    {
        return ['utilization' => ['disk_bytes' => 0]];
    }

    public function sync(): void
    {
        // The real Wings asks the panel for the configuration, which notes that the plugin answered.
        DB::table('tmm_operations')->where('state', 'loading')->whereNotNull('active')->update(['confirmed_at' => now()]);
    }

    public function reinstall(): void
    {
        Wings::$calls[] = 'reinstall';
        if (Wings::$install) {
            (Wings::$install)();
        }
    }

    public function power(string $action): Answer
    {
        Wings::$calls[] = $action;
        Wings::$online = $action === 'start';

        return answer();
    }
});

// A small Steam
$steam = (object) ['items' => [], 'collections' => [], 'down' => false, 'asked' => 0];
$item = fn (int $id, string $name, array $more = []) => $more + ['publishedfileid' => (string) $id, 'result' => 1, 'consumer_appid' => 1281930, 'title' => "$name Mod", 'file_size' => 1000,
    'time_updated' => 100, 'tags' => [], 'kvtags' => [['key' => 'name', 'value' => $name]], 'children' => []];
Http::preventStrayRequests();
Http::fake(function ($request) use ($steam) {
    if (str_contains($request->url(), '/sync')) {
        return Http::response('', Wings::$syncs ? 204 : 502);
    }
    $steam->asked++;
    if (isset($steam->odd)) {
        return Http::response(['response' => $steam->odd]);
    }
    if ($steam->down) {
        throw new Illuminate\Http\Client\ConnectionException('down');
    }
    if (str_contains($request->url(), 'GetCollectionDetails')) {
        return Http::response(['response' => ['collectiondetails' => array_map(fn ($id) => ['publishedfileid' => $id] + (isset($steam->collections[$id])
            ? ['result' => 1, 'children' => array_map(fn ($child) => ['publishedfileid' => (string) $child, 'filetype' => isset($steam->collections[$child]) ? 2 : 0], $steam->collections[$id])]
            : ['result' => 9]), $request['publishedfileids'])]]);
    }
    parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
    $input = json_decode($query['input_json'], true);
    $items = str_contains($request->url(), 'GetDetails') ? array_intersect_key($steam->items, array_flip($input['publishedfileids']))
        : array_filter($steam->items, fn ($entry) => !isset($input['required_kv_tags']) || ($entry['kvtags'][0]['value'] ?? null) === $input['required_kv_tags'][0]['value']);

    return Http::response(['response' => ['publishedfiledetails' => array_values($items), 'total' => count($items)]]);
});
config()->set(['tmodloader-manager.steam_key' => 'k', 'queue.default' => 'database', 'backups.throttles.period' => 600, 'backups.throttles.limit' => 2]);

// One server in the database
Schema::disableForeignKeyConstraints();
row('users', ['id' => 501, 'uuid' => 'u1', 'username' => 'owner', 'email' => 'owner@example.test', 'language' => 'de']);
row('nodes', ['id' => 501, 'uuid' => 'n1', 'name' => 'n', 'fqdn' => 'wings.test', 'scheme' => 'http', 'daemon_token_id' => 'id', 'daemon_token' => encrypt('token')]);
row('eggs', ['id' => 501, 'uuid' => '253b07ab-ce86-412c-a285-39c16ba6c62b', 'name' => 'tModLoader', 'script_install' => 'EGG SCRIPT', 'script_entry' => 'bash', 'script_container' => 'x']);
row('servers', ['id' => 501, 'uuid' => 's1', 'uuid_short' => 's1', 'name' => 'S', 'owner_id' => 501, 'node_id' => 501, 'egg_id' => 501, 'startup' => $start, 'installed_at' => now(), 'backup_limit' => 0]);
$server = fn () => Server::findOrFail(501);
$owner = User::findOrFail(501);
$preview = fn (string $action) => new Preview($server(), $owner, $action);
$last = fn () => DB::table('tmm_operations')->latest('id')->first();
$submit = function (array $plan, bool $start = false) use ($server, $owner, $last) {
    Operations::submit($server(), $owner, $plan, false, $start);

    return $last()->id;
};
/** Runs the jobs like the worker does, without waiting. Stops when the change only waits for Wings. */
$run = function (int $id) {
    for ($i = 0; $i < 12 && DB::table('tmm_operations')->where('id', $id)->value('active'); $i++) {
        $job = new ApplyPlan($id);
        try {
            $job->handle();
        } catch (Throwable $e) {
            $job->failed($e);
        }
    }

    return DB::table('tmm_operations')->where('id', $id)->value('state');
};
$request = function () use ($server) {
    $request = new InstallationDataRequest;
    $request->merge(['successful' => false, 'reinstall' => true]);
    $request->attributes->set('node', $server()->node);

    return $request;
};
$script = fn () => app(ServerInstallController::class)->index($request(), $server())->getData(true)['script'];
$install = function () use ($script, $request, $server) {
    $text = $script();
    preg_match("/^nonce='(.*)'$/m", $text, $nonce);
    preg_match('/^ids=\((.*)\)$/m', $text, $ids);
    $ids = array_filter(explode(' ', $ids[1]));
    foreach ($ids as $id) {
        Wings::folder(InstallScript::FOLDER.'/stage/'.CONTENT."/$id");
        Wings::$tree[InstallScript::FOLDER.'/stage/'.CONTENT."/$id/new.tmod"] = 'new';
        Wings::$times[InstallScript::FOLDER.'/stage/'.CONTENT."/$id"] = 2000;
    }
    Wings::folder(InstallScript::FOLDER);
    Wings::$tree[InstallScript::FOLDER.'/report'] = Wings::report($nonce[1], $ids);
    app(ServerInstallController::class)->store($request(), $server());
};
Wings::$install = $install;
$active = fn () => json_decode(Wings::$tree['mods/enabled.json'] ?? '[]', true);
$error = fn () => json_decode($last()->plan, true)['error']['key'] ?? null;

// Reading existing mods, then switching
foreach (['11' => 'Lib', '22' => 'Main', '33' => 'Extra'] as $id => $name) {
    Wings::folder(CONTENT."/$id");
    Wings::$mods[$id] = [$name, $name === 'Main' ? ['Lib'] : []];
    $steam->items[$id] = $item($id, $name);
}
Wings::$tree += ['mods' => null, 'mods/Own.tmod' => 'own', 'mods/enabled.json' => '["Lib","Main","Own"]'];
Wings::$mods['mods/Own.tmod'] = ['Own', []];
check($run($submit($preview('scan')->scan())) === 'done' && $active() === ['Lib', 'Main', 'Own'], 'existing mods read');
$plan = $preview('disable')->toggle('mods/Own.tmod', false);
check(!$plan['scan'] && $plan['off'] === ['Own'], 'nothing to read again');
Wings::$times['mods/Own.tmod'] = 1500;
$plan = $preview('enable')->toggle('33', true);
check($plan['scan'] && $run($submit($plan)) === 'done' && $active() === ['Extra', 'Lib', 'Main', 'Own'], 'a mod replaced by hand stays active when another one is switched');
$plan = $preview('disable')->toggle('33', false);
Wings::$times['mods/Own.tmod'] = 1600;
check($run($submit($plan)) === 'failed-queued' && $error() === 'outdated' && in_array('Own', $active(), true), 'a mod replaced after the dialog stops the change');
Wings::$times['mods/Own.tmod'] = 1500;

// enabled.json that cannot be read
$list = Wings::$tree['mods/enabled.json'];
Wings::$tree['mods/enabled.json'] = '["Lib","Main",]';
rejects(fn () => $preview('disable')->toggle('33', false), 'active_invalid', 'invalid enabled.json');
Wings::$tree['mods/enabled.json'] = "\xEF\xBB\xBF$list";
check($run($submit($preview('disable')->toggle('33', false))) === 'done' && $active() === ['Lib', 'Main', 'Own'], 'enabled.json with BOM');

// Mods that already are what the Workshop offers are not downloaded again
$summary = fn (string $name, string $versions) => ['time_updated' => 5000, 'kvtags' => [['key' => 'name', 'value' => $name], ['key' => 'versionsummary', 'value' => $versions]]];
$offer = function (int $id, string $name, string $versions) use ($steam, $item, $summary) {
    $steam->items[$id] = $item($id, $name, $summary($name, $versions));
    Cache::flush();
};
$offer(22, 'Main', '2025.3:0.9;2026.9:1.0;2026.12:9.0');
$now = Operations::state($server(), new TmodLoaderManager\Disk($server()));
check(!isset(Preview::outdated($now['mods'], $now['loader'])[22]), 'only the date changed: not outdated, and a version for a newer tModLoader does not count');
rejects(fn () => $preview('add')->add(['22']), 'nothing', 'adding an active mod in its current version changes nothing');
check($preview('list')->upload(["11\n22"])['load'] === [], 'a list only downloads what is missing');
$offer(22, 'Main', '2026.9:1.0;2026.10:1.0.1');
check(isset(Preview::outdated($now['mods'], $now['loader'])[22]) && array_keys($preview('list')->upload(["11\n22"])['load']) === [22], 'a higher version is downloaded');
$offer(22, 'Main', '');
check(isset(Preview::outdated($now['mods'], $now['loader'])[22]), 'without versions the date decides');
$offer(88, 'Own', '2026.9:1.0');
$run($submit($preview('disable')->toggle('mods/Own.tmod', false)));
Wings::$calls = [];
$plan = $preview('add')->add(['88']);
check($plan['load'] === [] && $plan['change']['enable'] === ['mods/Own.tmod'], 'a file uploaded by hand is used instead of a download');
check($run($submit($plan)) === 'done' && $active() === ['Lib', 'Main', 'Own'] && !in_array('reinstall', Wings::$calls, true), 'and only switched on');
$offer(88, 'Own', '2026.9:1.1');
check(array_keys($preview('add')->add(['88'])['load']) === [88], 'an old file uploaded by hand is not enough');
Wings::$times['mods/Own.tmod'] = 1550;
rejects(fn () => $preview('add')->add(['88']), 'scan_first', 'a file that was not read yet is read first');
Wings::$times['mods/Own.tmod'] = 1500;
unset($steam->items[88]);
$steam->items[22] = $item(22, 'Main');
Cache::flush();

// The change ends before Wings asks for the script
Wings::$install = null;
$steam->items[44] = $item(44, 'New');
Wings::$mods['44'] = ['New', []];
$id = $submit($preview('add')->add(['44']));
(new ApplyPlan($id))->handle();
check($last()->state === 'loading' && $last()->confirmed_at && !$last()->fetched_at, 'waits for Wings');
(new ApplyPlan($id))->failed(new RuntimeException('Connection lost'));
check($last()->state === 'failed-loading' && $error() === 'technical', 'technical failure has a text');
check($script() === InstallScript::NOTHING && $script() === InstallScript::NOTHING, 'a late request does not get the script of the egg, also when it is repeated');
Server::whereKey(501)->update(['status' => ServerState::Installing]);
check($script() === 'EGG SCRIPT', 'an installation of the panel still gets the script of the egg');
Server::whereKey(501)->update(['status' => null]);
app(ServerInstallController::class)->store($request(), $server());
check($server()->status === null && $last()->reported_at, 'the late end does not mark the server as failed');
check($script() === 'EGG SCRIPT', 'afterwards everything is as usual');
app(ServerInstallController::class)->store($request(), $server());
check($server()->status === ServerState::ReinstallFailed, 'the end of another installation is passed on');
Server::whereKey(501)->update(['status' => null]);
DB::table('tmm_operations')->where('id', $id)->update(['reported_at' => null, 'fetched_at' => null, 'confirmed_at' => now()->subMinutes(11)]);
check($script() === 'EGG SCRIPT', 'an old change does not matter');
DB::table('tmm_operations')->where('id', $id)->update(['confirmed_at' => now()]);
app(ServerInstallController::class)->store($request(), $server());
check($server()->status === null, 'also if Wings could not fetch the script');
Wings::$install = $install;

// The node does not confirm the end of the lock
Wings::$syncs = false;
Wings::$calls = [];
DB::table('jobs')->delete();
check($run($submit($preview('add')->add(['44']), true)) === 'done' && !in_array('start', Wings::$calls, true), 'no start while the node still refuses');
$job = collect(DB::table('jobs')->pluck('payload'))->map(fn ($payload) => unserialize(json_decode($payload, true)['data']['command']))->first(fn ($job) => $job instanceof Unlock);
check($job && $job->server === 501 && in_array('New', $active(), true), 'unlocking is repeated');
Wings::$syncs = true;
DB::table('tmm_operations')->where('id', $last()->id)->update(['active' => 's1']);
$job->handle();
check(!in_array('start', Wings::$calls, true), 'no start during the next change');
DB::table('tmm_operations')->where('id', $last()->id)->update(['active' => null]);
$job->handle();
check(end(Wings::$calls) === 'start', 'started once the node has confirmed');
Wings::$online = false;
(new Unlock(501, time() - 1))->handle();
check(!Wings::$online, 'not started much later');

// A failed exchange is taken back, a lost job can be taken back by hand
$steam->items[44]['time_updated'] = 200;
Cache::flush();
$plan = $preview('update')->update();
check(array_keys($plan['load']) === [44], 'update found');
$before = Wings::$tree;
Wings::$broken = InstallScript::FOLDER.'/stage/'.CONTENT.'/44';
check($run($submit($plan)) === 'reverted' && array_key_exists(CONTENT.'/44', Wings::$tree) && Wings::$tree['mods/enabled.json'] === $before['mods/enabled.json'], 'failed exchange taken back');
Wings::$broken = null;
Wings::$tree['mods/Own.tmod'] = 'only copy';
$id = $submit($preview('remove')->remove('mods/Own.tmod'));
$plan = json_decode($last()->plan, true);
$lost = ['moves' => TmodLoaderManager\Plan::moves(['mods/Own.tmod' => []], [], ['mods/Own.tmod']), 'activeBefore' => Wings::$tree['mods/enabled.json'], 'activeAfter' => '[]'];
$interrupt = function () use ($id, $plan, $lost) {
    Wings::folder(InstallScript::FOLDER.'/previous/mods');
    Wings::move('mods/Own.tmod', InstallScript::FOLDER.'/previous/mods/Own.tmod');
    DB::table('tmm_operations')->where('id', $id)->update(['state' => 'writing', 'active' => 's1', 'plan' => json_encode($lost + $plan)]);
};
$interrupt();
(new ApplyPlan($id))->retry($server());
check($last()->state === 'writing', 'a running exchange is left alone');
DB::table('tmm_operations')->where('id', $id)->update(['updated_at' => now()->subHour()]);
(new ApplyPlan($id))->retry($server());
check($last()->state === 'rollback' && $run($id) === 'reverted' && Wings::$tree['mods/Own.tmod'] === 'only copy', 'a lost exchange can be taken back');
$interrupt();
DB::table('tmm_operations')->where('id', $id)->update(['updated_at' => now()->subHour()]);
Operations::release($server(), $owner, $id);
check($run($submit($preview('enable')->toggle('33', true))) === 'done', 'a change in between that moves nothing');
$steam->items[44]['time_updated'] = 200;
$plan = $preview('add')->add(['44']);
Wings::$install = fn () => throw new RuntimeException('Connection lost');
check($run($submit($plan)) === 'failed-loading' && isset(Wings::$tree[InstallScript::FOLDER.'/previous/mods/Own.tmod']), 'and one that fails');
Wings::$install = $install;
check($run($submit($preview('remove')->remove('33'))) === 'done' && (Wings::$tree[InstallScript::FOLDER."/kept-$id/mods/Own.tmod"] ?? null) === 'only copy', 'files of a released change are kept');
check(in_array(['kept', ['folder' => InstallScript::FOLDER."/kept-$id"]], json_decode($last()->plan, true)['notes'], true), 'and named');
check(DB::table('tmm_operations')->where('state', 'released')->doesntExist(), 'only once');
check($run($submit($preview('undo')->undo())) === 'done' && array_key_exists(CONTENT.'/33', Wings::$tree), 'last change taken back');

// Entries that cannot be used
$steam->items += [55 => $item(55, 'Hud', ['tags' => [['tag' => 'Client']], 'title' => 'Another title']), 66 => $item(66, 'Needs', ['children' => [['publishedfileid' => '77', 'file_type' => 0]]])];
$steam->collections = [900 => [901, 11], 901 => [900, 55, 66], 902 => [901], 903 => []];
$expanded = Workshop::expand(['902', '66', '12']);
sort($expanded);
check($expanded === ['11', '12', '55', '66'], 'collections within collections, also in a circle');
check(Workshop::expand(['903']) === [], 'an empty collection is not a mod');
$plan = $preview('add')->add(['900']);
check(array_keys($plan['load']) === [66] && in_array(['client', ['name' => 'Another title']], $plan['notes'], true) && in_array(['unavailable', ['id' => '77']], $plan['notes'], true), 'one link to a collection skips what cannot be used');
rejects(fn () => $preview('add')->add(['55']), 'client', 'a single client mod is refused');
$steam->collections += [904 => [55, 56]];
$steam->items += [56 => $item(56, 'Hud2', ['tags' => [['tag' => 'Client']]])];
try {
    $preview('add')->add(['904']);
    check(false, 'collection of client mods');
} catch (Problem $e) {
    check($e->data()['key'] === 'skipped' && str_contains($e->getMessage(), 'Another title') && str_contains($e->getMessage(), 'Hud2'), 'a collection of client mods says why nothing is left');
}
rejects(fn () => $preview('add')->add(['78']), 'unavailable', 'a single unknown mod is refused');
Wings::$mods['66'] = ['Needs', []];
check($run($submit($preview('list')->upload(["11\n55\n66", '["Lib","Hud","Needs","Nowhere"]']))) === 'done', 'list');
$notes = json_decode($last()->plan, true)['notes'];
check(in_array(['absent', ['name' => 'Nowhere']], $notes, true) && !in_array(['absent', ['name' => 'Hud']], $notes, true), 'a skipped client mod is not reported as missing');
$steam->items[57] = $item(57, 'Hud3', ['tags' => [['tag' => 'Client']], 'kvtags' => []]);
check($run($submit($preview('list')->upload(["11\n57", '["Lib","Hud3","Nowhere"]']))) === 'done', 'list with a mod whose name is not known');
$notes = array_column(json_decode($last()->plan, true)['notes'], 0);
sort($notes);
check($notes === ['client', 'unmatched', 'unmatched'], 'what is missing is named without guessing');
$mods = Operations::last('s1')->plan['after'];
$mods[55] = ['updated' => 1] + $mods[66];
$mods[66]['updated'] = 1;
check(array_diff([44, 66], array_keys(Preview::outdated($mods, null))) === [] && !isset(Preview::outdated($mods, null)[55]), 'client mods do not count as outdated');

// Backups
Wings::$tree += ['saves' => null, 'saves/Worlds' => null, 'saves/Worlds/w.wld' => 'w'];
$steam->items[66]['time_updated'] = 300;
Cache::flush();
$plan = $preview('add')->add(['66']);
check($plan['risky'] && array_keys($plan['load']) === [66], 'replacing an installed mod needs a backup');
Server::whereKey(501)->update(['backup_limit' => 1]);
row('backups', ['uuid' => 'b1', 'server_id' => 501, 'name' => 'b', 'is_successful' => 1, 'completed_at' => now(), 'created_at' => now()->subDay()]);
rejects(fn () => $preview('add')->add(['66']), 'backup_slots', 'no room for the backup, noticed in the dialog');
rejects(fn () => $submit($plan), 'backup_slots', 'and when it is confirmed');
Server::whereKey(501)->update(['backup_limit' => 9]);
DB::table('backups')->update(['created_at' => now()]);
row('backups', ['uuid' => 'b2', 'server_id' => 501, 'name' => 'b', 'is_successful' => 1, 'completed_at' => now(), 'created_at' => now()]);
rejects(fn () => $preview('add')->add(['66']), 'backup_throttled', 'too many backups in a short time');

// Steam
auth()->setUser($owner);
$steam->asked = 0;
Workshop::named(['Lib', 'Nowhere']);
check(Workshop::named(['Lib', 'Nowhere']) === ['Lib' => ['11'], 'Nowhere' => []] && $steam->asked === 2, 'names are remembered');
RateLimiter::increment('tmm:steam:501', 3600, 998);
rejects(fn () => Workshop::search('x', 'popular', 1, 20), 'steam_limit', 'limit for each user');
RateLimiter::clear('tmm:steam:501');
RateLimiter::increment('tmm:steam', 86400, 90000);
rejects(fn () => Workshop::search('x', 'popular', 1, 20), 'steam_total', 'limit for the whole panel');
RateLimiter::clear('tmm:steam');
$steam->odd = ['total' => 0];
check(Workshop::search('none', 'popular', 1, 20) === ['items' => [], 'total' => 0], 'an answer without a match');
$steam->odd = [];
foreach ([fn () => Workshop::search('odd', 'popular', 1, 20), fn () => Workshop::details(['99']), fn () => Workshop::expand(['99'])] as $ask) {
    rejects($ask, '', 'an answer without the list is an error');
}
check(!Cache::has('tmm:item:99'), 'and is not remembered');
unset($steam->odd);
$steam->down = true;
$steam->asked = 0;
foreach ([1, 2] as $page) {
    try {
        Workshop::search('y', 'popular', $page, 20);
        check(false, 'Steam is down');
    } catch (Illuminate\Http\Client\ConnectionException|RuntimeException) {
    }
}
check($steam->asked === 1, 'no second wait while Steam does not answer');

$text = fn (string $value) => chr(strlen($value) & 127 | (strlen($value) > 127 ? 128 : 0)).(strlen($value) > 127 ? chr(strlen($value) >> 7) : '').$value;
rejects(fn () => Report::properties($text('modReferences').implode('', array_map(fn ($i) => $text("Mod$i"), range(1, 1001))).$text('').$text('')), '', 'too many references');
rejects(fn () => Report::properties($text('modReferences').$text(str_repeat('a', 501)).$text('').$text('')), '', 'name of a reference too long');
$line = "M\tlive\tmods/a%d.tmod\t9\t1\t1\t2026.9\tA\t1\t%d\t%s\n";
$refs = $text('modReferences').implode('', array_map(fn ($i) => $text("Mod$i"), range(1, 900))).$text('').$text('');
$many = fn (int $count, string $info) => "TMM\tn\nV\t2026.10.3.1\n".implode('', array_map(fn ($i) => sprintf($line, $i, strlen($info), base64_encode($info)), range(1, $count))).'END';
check(count(Report::parse($many(20, $refs), 'n')->live) === 20, 'many references in several files');
rejects(fn () => Report::parse($many(30, $refs), 'n'), 'report_large', 'too many references in all files together');
rejects(fn () => Report::parse($many(5001, ''), 'n'), 'report_large', 'too many files');
$steam->down = false;
Cache::flush();

// The lock is released while the job reads the report
Server::whereKey(501)->update(['backup_limit' => 0]);
Wings::$tree = array_diff_key(Wings::$tree, ['saves/Worlds/w.wld' => 1]);
$before = array_filter(Wings::$tree, fn ($path) => !str_starts_with($path, InstallScript::FOLDER), ARRAY_FILTER_USE_KEY);
$id = $submit($preview('scan')->scan());
Wings::$read = fn ($path) => $path === 'mods/enabled.json' && $last()->fetched_at
    && DB::table('tmm_operations')->where('id', $id)->update(['active' => null, 'state' => 'released']);
check($run($id) === 'released' && $before === array_filter(Wings::$tree, fn ($path) => !str_starts_with($path, InstallScript::FOLDER), ARRAY_FILTER_USE_KEY), 'nothing is exchanged without the lock');
Wings::$read = null;
$loading = (object) ['active' => 'a', 'state' => 'loading', 'created_at' => now()->subHours(2), 'updated_at' => now(), 'confirmed_at' => now()->subMinutes(5)];
check(!Operations::stuck($loading), 'a long backup before loading does not count');
$loading->confirmed_at = now()->subMinutes(31);
check(Operations::stuck($loading), 'loading for too long');

// The page
view()->share('errors', new Illuminate\Support\ViewErrorBag);
Filament::setCurrentPanel(Filament::getPanel('server'));
$open = function () use ($server) {
    Filament::setTenant($server(), isQuiet: true);

    return Livewire::test(Mods::class);
};
$offers = fn ($page, string $action) => str_contains(html_entity_decode($page->html(), ENT_QUOTES), "mountAction('$action'");
$page = $open();
check($offers($page, 'add') && $offers($page, 'upload') && !$offers($page, 'release') && str_contains($page->html(), 'Lib Mod'), 'page of a normal server');
$block = function (string $state, array $change) use ($server, $last) {
    Server::whereKey(501)->update($change);
    DB::table('tmm_operations')->where('id', $last()->id)->update(['active' => 's1', 'state' => $state, 'updated_at' => now()]);
};
foreach ([['status' => ServerState::Installing], ['status' => ServerState::ReinstallFailed], ['status' => null, 'startup' => './other']] as $change) {
    $block('blocked', $change);
    $page = $open();
    check($offers($page, 'retry') && $offers($page, 'release') && !$offers($page, 'add') && !$offers($page, 'upload'), 'only the way out: '.json_encode($change));
    rejects(fn () => $preview('scan')->scan(), 'busy', 'no other change');
}
$block('blocked', ['status' => ServerState::ReinstallFailed, 'startup' => $start]);
$page = $open();
$page->call('mountAction', 'release')->call('callMountedAction');
check($last()->state === 'released' && !$last()->active, 'released on the page');
check(($page->effects['redirect'] ?? null) === Console::getUrl(), 'and left the page');
Filament::setTenant($server(), isQuiet: true);
check(!Mods::canAccess(), 'without the lock the page of a failed installation is closed');
try {
    $preview('scan')->scan();
    check(false, 'change on a failed installation');
} catch (Problem $e) {
    check($e->data()['key'] === 'permission', 'no change on a failed installation');
}
$block('blocked', ['status' => ServerState::Suspended]);
Filament::setTenant($server(), isQuiet: true);
check(!Mods::canAccess() && !Operations::mayRecover($server(), $owner), 'a suspended server stays closed');
$block('blocked', ['status' => null]);
Operations::release($server(), $owner, $last()->id);

// enabled.json becomes invalid while a dialog is open
Wings::$times['mods/Own.tmod'] = 1700;
Wings::$tree['mods/Own.tmod'] = 'own';
$page = $open();
$page->call('mountAction', 'enable', [], ['table' => true, 'recordKey' => 'mod-22']);
check($page->get('proposal') !== null, 'dialog open');
Wings::$tree['mods/enabled.json'] = '["Lib",';
$page->call('$refresh');
check(str_contains(json_encode($page->effects['partials'] ?? []), 'Main Mod'), 'the dialog survives an enabled.json that became invalid');
check(str_contains($open()->html(), 'mods/enabled.json'), 'the page says that enabled.json is invalid');
