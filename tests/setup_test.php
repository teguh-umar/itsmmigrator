<?php

require __DIR__ . '/bootstrap.php';

// Claimed values (hub §2): menu 85, ICT Tools tab 85, no AssetTab.
$setup = file_get_contents(ITSM_ROOT . '/setup.php');
check('version is a release or an rc', preg_match("/'PLUGIN_ITSMMIGRATOR_VERSION', '\\d+\\.\\d+\\.\\d+(-rc\\d+)?'/", $setup) === 1);
check('GLPI range 11.0.0 - 11.0.99', str_contains($setup, "'11.0.0'") && str_contains($setup, "'11.0.99'"));
check('csrf_compliant is declared', str_contains($setup, "['csrf_compliant']['itsmmigrator'] = true"));
check('api_key is a secured field', str_contains($setup, "glpi_plugin_itsmmigrator_sources.api_key"));
check('no AssetTab registered', !str_contains($setup, 'AssetTab::register'));
check('Profile rights tab registered', str_contains($setup, 'Profile::class'));

$menu = file_get_contents(ITSM_ROOT . '/src/Menu.php');
check('menu order 85', str_contains($menu, 'ORDER = 85'));
$cfg = file_get_contents(ITSM_ROOT . '/src/SuiteConfig.php');
check('ICT Tools tab order 85', str_contains($cfg, 'ORDER = 85'));

$cron = file_get_contents(ITSM_ROOT . '/src/Cron/SyncTask.php');
check('cron task is SdpSync with a cronSdpSync method', str_contains($cron, "TASK = 'SdpSync'") && str_contains($cron, 'function cronSdpSync'));

// Shared files: byte-identical to the canonical copy (LF-normalised), and match install/berkahsuite.sha256.
$expected = [];
foreach (preg_split('/\R/', trim((string) file_get_contents(ITSM_ROOT . '/install/berkahsuite.sha256'))) as $line) {
    if (preg_match('/^([0-9a-f]{64})\s+(\S+)$/', $line, $m)) {
        $expected[$m[2]] = $m[1];
    }
}
foreach (['AssetTab.php', 'ConfigTab.php', 'Menu.php', 'load.php'] as $f) {
    $mine  = lf_hash(ITSM_ROOT . '/lib/berkahsuite/' . $f);
    $canon = lf_hash(SHARED . '/' . $f);
    shared_check("lib/berkahsuite/$f equals the canonical copy", fn () => $mine !== null && $mine === $canon);
    check("lib/berkahsuite/$f matches install/berkahsuite.sha256", ($expected[$f] ?? null) === $mine);
}
$mine  = lf_hash(ITSM_ROOT . '/front/berkahsuite.settings.php');
$canon = lf_hash(SHARED . '/front/berkahsuite.settings.php');
shared_check('front/berkahsuite.settings.php equals the canonical copy', fn () => $mine !== null && $mine === $canon);

// r8 loader: setup.php loads Menu and ConfigTab through load.php, never with its own require of a class file.
check('setup.php requires lib/berkahsuite/load.php', str_contains($setup, "require_once __DIR__ . '/lib/berkahsuite/load.php'"));
check('Menu and ConfigTab come through the loader',
    str_contains($setup, "\\GlpiPlugin\\Berkahsuite\\load('Menu', __DIR__)") && str_contains($setup, "\\GlpiPlugin\\Berkahsuite\\load('ConfigTab', __DIR__)"));
check('setup.php has no direct require of Menu.php or ConfigTab.php',
    !str_contains($setup, "lib/berkahsuite/Menu.php") && !str_contains($setup, "lib/berkahsuite/ConfigTab.php"));
check('the manifest pins the r10 set (ConfigTab r10, Menu r4, AssetTab r4, load.php r2)',
    str_starts_with($expected['ConfigTab.php'] ?? '', 'a7ba0b8b') && str_starts_with($expected['Menu.php'] ?? '', 'a5f616f7')
    && str_starts_with($expected['AssetTab.php'] ?? '', '86224e2b') && str_starts_with($expected['load.php'] ?? '', '5cfa6d07'));
check('front/berkahsuite.settings.php is the r10 page', lf_hash(ITSM_ROOT . '/front/berkahsuite.settings.php') === '4bfca9411e4780f2db5edec5ae7557193ee44596178badda334c63cae50c7013');
check('install/berkahsuite.sha256 pins the settings page', ($expected['berkahsuite.settings.php'] ?? null) === lf_hash(ITSM_ROOT . '/front/berkahsuite.settings.php'));
check('install/pgnsuite.sha256 is gone', !file_exists(ITSM_ROOT . '/install/pgnsuite.sha256'));
// Transition files (r10): lib/pgnsuite/ holds only the bridges, front/pgnsuite.settings.php the old-address page.
$bridges = [
    'AssetTab.php'  => '44932aed6731d58c3f4acde6748a81b3bbe091a93dbc0d36c8f6510e3015e705',
    'ConfigTab.php' => 'a89f380feb2d250b9ee16a5bf2df8878c96f52ac429c748e583b7f27c1e7e7a9',
    'Menu.php'      => '554c1cfe58dbf6cdf9adf58bd269ea08e5743afc2cfc5ead0ba10f2adc7803c7',
];
foreach ($bridges as $f => $h) {
    check("lib/pgnsuite/$f is the r10 bridge", lf_hash(ITSM_ROOT . '/lib/pgnsuite/' . $f) === $h);
}
check('lib/pgnsuite/load.php is gone', !file_exists(ITSM_ROOT . '/lib/pgnsuite/load.php'));
check('front/pgnsuite.settings.php is the r10 transition page', lf_hash(ITSM_ROOT . '/front/pgnsuite.settings.php') === '2dce5f1e3dc2de4f42ebe3b79dc016103975e6b384126ebdeb710ceb941b6e58');

$attr = (string) file_get_contents(ITSM_ROOT . '/.gitattributes');
check('.gitattributes marks the shared files -text',
    str_contains($attr, 'lib/berkahsuite/*.php -text') && str_contains($attr, 'front/berkahsuite.settings.php -text'));

// The three plugin commands must carry GLPI 11's mandatory plugins:<key>: prefix.
foreach (['Run', 'Verify', 'Purge'] as $c) {
    $src = file_get_contents(ITSM_ROOT . "/src/Console/{$c}Command.php");
    check("{$c}Command is named plugins:itsmmigrator:" . strtolower($c), str_contains($src, "setName('plugins:itsmmigrator:" . strtolower($c) . "')"));
}
$run = file_get_contents(ITSM_ROOT . '/src/Console/RunCommand.php');
check('RunCommand has no API key option', !preg_match("/addOption\\('(api-key|api_key|key|token)'/", $run));

// The docs name the commands GLPI actually loads, never the spec's bare names, and never an API key option.
foreach (['README.md', 'docs/runbook-v0.1.0.md'] as $doc) {
    $d = (string) file_get_contents(ITSM_ROOT . '/' . $doc);
    check("$doc uses plugins:itsmmigrator:* command names", str_contains($d, 'plugins:itsmmigrator:run') && str_contains($d, 'plugins:itsmmigrator:verify'));
    check("$doc never shows a bare itsmmigrator:<command>", preg_match('/(?<!plugins:)\bitsmmigrator:(run|verify|purge)\b/', $d) === 0);
}
$rb = (string) file_get_contents(ITSM_ROOT . '/docs/runbook-v0.1.0.md');
check('runbook version matches setup.php', preg_match("/'PLUGIN_ITSMMIGRATOR_VERSION', '([^']+)'/", $setup, $m) === 1 && str_contains($rb, $m[1]));
check('runbook says the key is never typed on a command line', str_contains($rb, 'Never put the Freshservice API key'));
$ver = (string) file_get_contents(ITSM_ROOT . '/src/Verifier.php');
check('Verifier never writes', preg_match('/->(insert|update|delete)\(|DROP |TRUNCATE /i', $ver) === 0);

done();
