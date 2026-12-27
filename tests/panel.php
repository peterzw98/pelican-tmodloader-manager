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

$start = './tModLoaderServer -ip 0.0.0.0 -config serverconfig.txt -tmlsavedirectory ~/saves -modpath ~/mods';
foreach ([[$start, true], ["$start -x 1", true], [str_replace('~/mods', '~/other', $start), false], ["$start -steamworkshopfolder x", false], ["$start -modpack p", false], ['./tModLoaderServer', false]] as [$startup, $ok]) {
    check((bool) Operations::standard($server->forceFill(['startup' => $startup])) === $ok, 'startup '.substr($startup, -30));
}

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
