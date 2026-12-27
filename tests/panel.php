<?php

// Execute only inside the disposable panel container from tests/panel.sh.
use App\Http\Controllers\Api\Remote\Servers\ServerInstallController;
use App\Services\Servers\ServerConfigurationStructureService;
use Filament\Facades\Filament;
use TmodLoaderManager\Filament\Server\Pages\Mods;
use TmodLoaderManager\{InstallController, LockedConfiguration, Operations};

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__.'/run.php';

check(in_array(Mods::class, Filament::getPanel('server')->getPages(), true), 'page registered');
check(!in_array(Mods::class, Filament::getPanel('admin')->getPages(), true), 'admin unchanged');
check(app(ServerInstallController::class) instanceof InstallController, 'install controller');
check(app(ServerConfigurationStructureService::class) instanceof LockedConfiguration, 'start lock');

// Another plugin that replaces the same class, registered after this one.
app()->bind(ServerConfigurationStructureService::class, OtherLock::class);
class OtherLock extends ServerConfigurationStructureService
{
    public function __construct() {}

    public function handle(App\Models\Server $server, array $override = []): array
    {
        return ['suspended' => $server->name === 'other', 'skip_egg_scripts' => true];
    }
}
$server = (new App\Models\Server)->forceFill(['uuid' => 'a', 'name' => 'other']);
$handle = fn () => app(ServerConfigurationStructureService::class)->handle($server);
check($handle()['suspended'] === true, 'lock of the other plugin still works');
$server->name = 'free';
check($handle() === ['suspended' => false, 'skip_egg_scripts' => true], 'no lock without a change');
$row = ['server' => 'a', 'active' => 'a', 'request' => 'r', 'actor' => 1, 'state' => 'loading', 'plan' => '{}', 'created_at' => now(), 'updated_at' => now()];
$id = DB::table('tmm_operations')->insertGetId($row);
check($handle() === ['suspended' => true, 'skip_egg_scripts' => false], 'own lock, and our script runs even if the one of the egg is skipped');
DB::table('tmm_operations')->where('id', $id)->update(['state' => 'writing']);
check($handle() === ['suspended' => true, 'skip_egg_scripts' => true], 'only while loading');
DB::table('tmm_operations')->delete();

$job = (object) ['active' => 'a', 'state' => 'backup', 'created_at' => now()->subHours(2), 'updated_at' => now()->subHour()];
check(Operations::stuck($job), 'a vanished backup job does not lock forever');
$job->updated_at = now();
check(!Operations::stuck($job), 'a long backup that is still watched is not stuck');

$start = './tModLoaderServer -ip 0.0.0.0 -config serverconfig.txt -tmlsavedirectory ~/saves -modpath ~/mods';
foreach ([[$start, true], ["$start -x 1", true], [str_replace('~/mods', '~/other', $start), false], ["$start -steamworkshopfolder x", false], ["$start -modpack p", false], ['./tModLoaderServer', false]] as [$startup, $ok]) {
    check((bool) Operations::standard($server->forceFill(['startup' => $startup])) === $ok, 'startup '.substr($startup, -30));
}

// Permissions of a subuser, on a server in memory
config()->set('queue.default', 'database');
$all = ['file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'backup.read', 'backup.create', 'tmodloader.mods'];
$try = function (?array $granted, array $plan = [], string $egg = '253b07ab-ce86-412c-a285-39c16ba6c62b') use ($start) {
    static $id = 100;
    $user = (new App\Models\User)->forceFill(['id' => ++$id]);
    $user->exists = true;
    $user->setRelation('roles', new Illuminate\Database\Eloquent\Collection)->setRelation('permissions', new Illuminate\Database\Eloquent\Collection);
    $server = (new App\Models\Server)->forceFill(['id' => 1, 'uuid' => 'b', 'owner_id' => 1, 'node_id' => 1, 'startup' => $start, 'status' => null, 'installed_at' => now()]);
    $server->setRelation('egg', (new App\Models\Egg)->forceFill(['uuid' => $egg]))->setRelation('node', (new App\Models\Node)->forceFill(['maintenance_mode' => false]));
    $server->setRelation('transfer', null);
    $server->setRelation('subusers', collect($granted === null ? [] : [(new App\Models\Subuser)->forceFill(['user_id' => $id, 'server_id' => 1, 'permissions' => $granted])]));
    try {
        Operations::guard($server, $user, $plan + ['running' => false, 'server' => 'b', 'actor' => $id, 'profile' => Operations::profile($server)]);
    } catch (TmodLoaderManager\Problem) {
        return false;
    }

    return true;
};
check($try($all), 'subuser with all permissions');
foreach ($all as $permission) {
    check(!$try(array_values(array_diff($all, [$permission]))), "refused without $permission");
}
check(!$try(null), 'stranger refused');
check(!$try($all, [], 'other'), 'other egg refused');
check(!$try($all, ['running' => true]) && $try([...$all, 'control.stop'], ['running' => true]), 'stopping needs its own permission');
check(!$try($all, ['start' => true]) && $try([...$all, 'control.start'], ['start' => true]), 'starting needs its own permission');
check(!$try($all, ['server' => 'c']) && !$try($all, ['actor' => 1]) && !$try($all, ['profile' => 'x']), 'plan of another server, user or egg');

require __DIR__.'/flow.php';

foreach (['strings', 'errors'] as $file) {
    $keys = array_map(fn ($language) => array_keys(Arr::dot(require dirname(__DIR__)."/lang/$language/$file.php")), ['de', 'en']);
    check($keys[0] === $keys[1], "both languages have the same texts: $file");
}
$source = implode('', array_map(file_get_contents(...), glob(dirname(__DIR__).'/src/*.php')));
preg_match_all("/new Problem\\([^)]*?'([a-z_]+)'/", $source, $used);
preg_match_all("/\\['(incompatible|damaged|dependency|dependency_version)', \\[/", $source, $faults);
foreach (array_unique([...$used[1], ...$faults[1], 'outdated']) as $key) {
    check(trans()->has("tmodloader-manager::errors.$key"), "text for $key");
}
echo "ALL OK\n";
