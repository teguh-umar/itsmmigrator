<?php
// M22 integration check: the knowledge-base import (rc38, module kb) through the real Engine, KbWriter, DocumentStore and GLPI core.
// STAGING ONLY. A SYNTHETIC Freshservice (fake HTTP transport): 2 categories, 2 folders, 3 articles (one draft), one attached file,
// one inline picture that downloads and one that does not. Its own entity and source; deletes only what lives in that entity or
// under that source id. Run it only when no run is active.
// Usage: php -c <php.ini> tools/staging_integration_m22.php [path-to-glpi-root]
$root = $argv[1] ?? 'C:/glpi-staging/app13/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
$kernel = new Glpi\Kernel\Kernel('staging');
$kernel->boot();
global $DB;
$_SESSION['glpiID'] = 2; $_SESSION['glpi_use_mode'] = 0; $_SESSION['glpiname'] = 'glpi'; $_SESSION['glpiis_ids_visible'] = 0;
$prof = new Profile(); $prof->getFromDB(4); $_SESSION['glpiactiveprofile'] = $prof->fields + ['id' => 4];
$_SESSION['glpiactiveentities'] = [0]; $_SESSION['glpiactive_entity'] = 0;
// Entity::post_addItem reads the string form too (a warning in php-errors.log without it, found on staging 2026-12-15).
$_SESSION['glpiactiveentities_string'] = "'0'";

use GlpiPlugin\Itsmmigrator\Adapter\AdapterFactory;
use GlpiPlugin\Itsmmigrator\Adapter\Freshservice\FreshserviceAdapter;
use GlpiPlugin\Itsmmigrator\Adapter\Freshservice\FreshserviceClient;
use GlpiPlugin\Itsmmigrator\Engine;
use GlpiPlugin\Itsmmigrator\Mapping;

$pass = 0; $fail = 0;
function chk(string $l, bool $ok, string $d = ''): void { global $pass, $fail; if ($ok) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l $d\n"; } }
$count = fn (string $t, array $w = []) => countElementsInTable($t, $w);
if ($DB->request(['FROM' => 'glpi_plugin_itsmmigrator_runs', 'WHERE' => ['status' => 'running']])->current() !== null) { echo "A run is active: not running.\n"; exit(2); }

// Counts of the shared tables before: the tool must leave them as it found them.
$shared = ['glpi_knowbaseitems', 'glpi_knowbaseitems_revisions', 'glpi_knowbaseitemcategories', 'glpi_knowbaseitems_knowbaseitemcategories', 'glpi_entities_knowbaseitems', 'glpi_documents', 'glpi_documents_items', 'glpi_entities', 'glpi_plugin_itsmmigrator_maps', 'glpi_plugin_itsmmigrator_sources', 'glpi_plugin_itsmmigrator_runs'];
$before = [];
foreach ($shared as $t) { $before[$t] = $count($t); }

// Every id this tool creates is journalled BEFORE the step that can fail, so a crashed run is cleaned up by id by the next run.
$journalFile = sys_get_temp_dir() . '/itsm_m22_ids.json';
$journal = ['entity' => 0, 'source' => 0];
$save = function () use (&$journal, $journalFile) { file_put_contents($journalFile, json_encode($journal)); };
$wipeKb = function (int $e) use ($DB) {
    $kb = [];
    foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_knowbaseitems', 'WHERE' => ['entities_id' => $e]]) as $r) { $kb[] = (int) $r['id']; }
    foreach ($kb as $id) {
        (new KnowbaseItem())->delete(['id' => $id], true); // GLPI purge: its relations (categories, visibility, documents) go too
        // Fallback for anything the purge left behind.
        foreach (['glpi_knowbaseitems_knowbaseitemcategories', 'glpi_entities_knowbaseitems', 'glpi_knowbaseitems_revisions', 'glpi_knowbaseitemtranslations', 'glpi_knowbaseitems_users', 'glpi_groups_knowbaseitems', 'glpi_knowbaseitems_profiles', 'glpi_knowbaseitems_comments'] as $tb) {
            if ($DB->tableExists($tb)) { $DB->delete($tb, ['knowbaseitems_id' => $id]); }
        }
        $DB->delete('glpi_documents_items', ['itemtype' => 'KnowbaseItem', 'items_id' => $id]);
        $DB->delete('glpi_knowbaseitems', ['id' => $id]);
    }
    foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_documents', 'WHERE' => ['entities_id' => $e]]) as $d) {
        (new Document())->delete(['id' => (int) $d['id']], true); // removes the file too
        $DB->delete('glpi_documents_items', ['documents_id' => (int) $d['id']]);
    }
    // Deepest first: a category with children cannot go before them.
    foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_knowbaseitemcategories', 'WHERE' => ['entities_id' => $e], 'ORDER' => 'level DESC']) as $c) {
        (new KnowbaseItemCategory())->delete(['id' => (int) $c['id']], true);
        $DB->delete('glpi_knowbaseitemcategories', ['id' => (int) $c['id']]);
    }
};
$purge = function (array $j) use ($DB, $wipeKb) {
    $e = (int) ($j['entity'] ?? 0); $sid = (int) ($j['source'] ?? 0);
    if ($e > 0) { $wipeKb($e); }
    if ($sid > 0) { $DB->delete('glpi_plugin_itsmmigrator_maps', ['sources_id' => $sid]); $DB->delete('glpi_plugin_itsmmigrator_runs', ['sources_id' => $sid]); $DB->delete('glpi_plugin_itsmmigrator_sources', ['id' => $sid]); }
    if ($e > 0) { (new Entity())->delete(['id' => $e], true); $DB->delete('glpi_entities', ['id' => $e]); }
};
if (is_file($journalFile)) { $old = json_decode((string) file_get_contents($journalFile), true); if (is_array($old)) { $purge($old); echo "cleaned up a crashed earlier run by its journal\n"; } @unlink($journalFile); }

$tag = 'itsmtest' . substr(md5((string) microtime(true)), 0, 6);
$entity = (int) (new Entity())->add(['name' => "$tag-target", 'entities_id' => 0]);
$journal['entity'] = $entity; $save();
$_SESSION['glpiactiveentities'] = [0, $entity]; $_SESSION['glpiactiveentities_string'] = "'0','$entity'";
$now = date('Y-m-d H:i:s');
$DB->insert('glpi_plugin_itsmmigrator_sources', ['name' => "$tag-src", 'adapter' => 'freshservice', 'base_url' => 'https://fs.example.test', 'api_key' => (new GLPIKey())->encrypt('k'),
    'entities_id' => $entity, 'schedule' => 'manual', 'is_active' => 1, 'date_creation' => $now, 'date_mod' => $now]);
$sid = (int) $DB->insertId();
$journal['source'] = $sid; $save();
$src = function () use ($sid) { global $DB; $r = $DB->request(['FROM' => 'glpi_plugin_itsmmigrator_sources', 'WHERE' => ['id' => $sid]])->current(); unset($r['api_key']); return $r; };

// A 1x1 PNG, so GLPI stores a real picture.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==');
$cat = "$tag Support";
$transport = function (string $url, array $h, ?string $sink) use ($png, $cat): array {
    $ok = fn (array $b) => ['status' => 200, 'headers' => [], 'body' => json_encode($b)];
    if (str_contains($url, 'files.example.test/ok/')) { file_put_contents($sink, $png); return ['status' => 200, 'headers' => [], 'body' => '']; }
    if (str_contains($url, 'files.example.test/')) { return ['status' => 404, 'headers' => [], 'body' => '']; }
    if (str_contains($url, '/solutions/categories')) { return $ok(['categories' => [['id' => 1, 'name' => $cat]]]); }
    if (str_contains($url, '/solutions/folders')) { return $ok(['folders' => [['id' => 11, 'name' => 'Laptops', 'visibility' => 1], ['id' => 12, 'name' => 'Network', 'visibility' => 3]]]); }
    if (str_contains($url, 'folder_id=11')) {
        return $ok(['articles' => [
            ['id' => 601, 'title' => 'Reset a laptop', 'status' => 2, 'user_id' => 999999, 'created_at' => '2024-05-01T02:00:00Z', 'updated_at' => '2024-06-01T02:00:00Z',
                'description' => '<p>Step one</p><p><img src="https://files.example.test/ok/step1.png?sig=a" alt="s1"></p>',
                'attachments' => [['id' => 7601, 'name' => 'step1-copy.png', 'size' => 70, 'content_type' => 'image/png', 'attachment_url' => 'https://files.example.test/ok/att.png']]],
            ['id' => 602, 'title' => 'Draft article', 'status' => 1, 'description' => '<p>not yet</p>'],
        ], 'meta' => ['has_more' => false]]);
    }
    if (str_contains($url, 'folder_id=12')) {
        return $ok(['articles' => [
            ['id' => 603, 'title' => 'Switch ports', 'status' => 2, 'description' => '<p>x</p><img src="https://files.example.test/gone/p.png">'],
        ], 'meta' => ['has_more' => false]]);
    }
    return $ok([]);
};
$mkAdapter = fn () => new FreshserviceAdapter(new FreshserviceClient('https://fs.example.test', 'k', $transport, fn (float $s) => null, 0.0));
AdapterFactory::setOverride(fn (array $s, string $k) => $mkAdapter());
$log = []; $logger = function (string $m) use (&$log) { $log[] = $m; };
$run = fn (array $flags = []) => (new Engine($mkAdapter()))->run($src(), 'cli', ['kb'], $flags, $logger);
$kbIn = fn () => $count('glpi_knowbaseitems', ['entities_id' => $entity]);
$kbByName = fn (string $n) => $DB->request(['FROM' => 'glpi_knowbaseitems', 'WHERE' => ['entities_id' => $entity, 'name' => $n]])->current();
$det = fn (array $res, string $k) => (int) ($res['details']['kb'][$k] ?? 0);
$cnt = fn (array $res, string $k) => (int) ($res['counters']['kb'][$k] ?? 0);

try {
    // ---- 1. dry run: nothing is written
    $res = $run(['dry_run' => true]);
    chk('dry run: success, 2 articles counted created, draft left out', $res['status'] === 'success' && $cnt($res, 'created') === 2 && $det($res, 'drafts_left_out') === 1, json_encode($res));
    chk('dry run: no KB article, KB category, document or map row written',
        $kbIn() === 0 && $count('glpi_knowbaseitemcategories', ['entities_id' => $entity]) === 0 && $count('glpi_documents', ['entities_id' => $entity]) === 0 && $count('glpi_plugin_itsmmigrator_maps', ['sources_id' => $sid]) === 0);

    // ---- 2. real run
    $res = $run();
    chk('run: success, 2 created, 0 failed, the draft left out', $res['status'] === 'success' && $cnt($res, 'created') === 2 && $cnt($res, 'failed') === 0 && $det($res, 'drafts_left_out') === 1, json_encode($res));
    $leaf = $DB->request(['FROM' => 'glpi_knowbaseitemcategories', 'WHERE' => ['entities_id' => $entity, 'name' => 'Laptops']])->current();
    chk('KB categories: "<category> > Laptops" and "> Network" in the target entity, not recursive',
        $count('glpi_knowbaseitemcategories', ['entities_id' => $entity]) === 3 && $leaf !== null && (string) $leaf['completename'] === "$cat > Laptops" && (int) $leaf['is_recursive'] === 0, json_encode($leaf));
    $a = $kbByName('Reset a laptop');
    chk('article: in the target entity, not recursive, FAQ (folder shown to all users)', $a !== null && (int) $a['is_recursive'] === 0 && (int) $a['is_faq'] === 1, json_encode($a));
    chk('article: source dates kept', $a !== null && (string) $a['date_creation'] === Mapping::localDate(new DateTimeImmutable('2024-05-01T02:00:00Z')) && (string) $a['date_mod'] === Mapping::localDate(new DateTimeImmutable('2024-06-01T02:00:00Z')), json_encode([$a['date_creation'] ?? null, $a['date_mod'] ?? null]));
    chk('article: linked to its KB category', $a !== null && $count('glpi_knowbaseitems_knowbaseitemcategories', ['knowbaseitems_id' => $a['id'], 'knowbaseitemcategories_id' => $leaf['id']]) === 1);
    chk('article: visible in the target entity only, not recursive (one Entity_KnowbaseItem row)',
        $a !== null && $count('glpi_entities_knowbaseitems', ['knowbaseitems_id' => $a['id']]) === 1 && $count('glpi_entities_knowbaseitems', ['knowbaseitems_id' => $a['id'], 'entities_id' => $entity, 'is_recursive' => 0]) === 1);
    chk('article: the picture and the attached file are Documents of the article', $a !== null && $count('glpi_documents_items', ['itemtype' => 'KnowbaseItem', 'items_id' => $a['id']]) >= 1, json_encode($res['details'] ?? []));
    chk('article: the picture link points at GLPI, no source link left', $a !== null && str_contains((string) $a['answer'], 'document.send.php?docid=') && str_contains((string) $a['answer'], 'items_id=' . $a['id']) && !str_contains((string) $a['answer'], 'files.example.test'), (string) ($a['answer'] ?? ''));
    chk('details: picture copied, file copied', $det($res, 'pictures_copied') === 1 && $det($res, 'files_copied') === 1, json_encode($res['details'] ?? []));
    $b = $kbByName('Switch ports');
    chk('second article: not FAQ (agents-only folder)', $b !== null && (int) $b['is_faq'] === 0);
    chk('a picture that cannot be fetched keeps its source link and is counted', $b !== null && str_contains((string) $b['answer'], 'files.example.test/gone/p.png') && $det($res, 'pictures_kept_at_source') === 1, json_encode($res['details'] ?? []));
    chk('the draft is not in GLPI', $kbByName('Draft article') === null);
    chk('documents in the target entity only, not recursive', $count('glpi_documents', ['entities_id' => $entity, 'is_recursive' => 0]) >= 1 && $count('glpi_documents', ['entities_id' => $entity, 'is_recursive' => 1]) === 0);

    // ---- 3. a second run creates nothing
    $kb1 = $kbIn(); $docs1 = $count('glpi_documents', ['entities_id' => $entity]); $links1 = $count('glpi_documents_items', ['itemtype' => 'KnowbaseItem']);
    $res = $run();
    chk('second run: nothing created, nothing failed', $cnt($res, 'created') === 0 && $cnt($res, 'failed') === 0 && $kbIn() === $kb1 && $count('glpi_documents', ['entities_id' => $entity]) === $docs1 && $count('glpi_documents_items', ['itemtype' => 'KnowbaseItem']) === $links1, json_encode($res));

    // ---- 4. drafts on request
    $res = $run(['include_drafts' => true]);
    chk('--include-drafts: the draft is created, the others are skipped', $cnt($res, 'created') === 1 && $kbByName('Draft article') !== null && $kbIn() === $kb1 + 1, json_encode($res));

    // ---- 5. natural key: the map row of an article is lost, the article is adopted, not created again
    $DB->delete('glpi_plugin_itsmmigrator_maps', ['sources_id' => $sid, 'src_type' => 'kb_article', 'src_id' => '601']);
    $res = $run();
    chk('lost map row: the article is matched by name and category, no second copy', $cnt($res, 'matched') === 1 && $cnt($res, 'created') === 0 && $count('glpi_knowbaseitems', ['entities_id' => $entity, 'name' => 'Reset a laptop']) === 1, json_encode($res));

    // ---- 6. verify stays clean
    // dup_users and dup_titles are instance-wide (not per source): staging's own data may trip them, so they are left out here.
    $report = (new GlpiPlugin\Itsmmigrator\Verifier())->run($sid);
    $problems = [];
    foreach ($report as $id => $r) { if (!in_array($id, ['dup_users', 'dup_titles'], true) && (int) $r['total'] > 0) { $problems[$id] = $r['findings']; } }
    chk('verify: nothing found for this source (isolation, missing, unfinished, duplicate documents)', $problems === [], json_encode($problems));
} finally {
    // ---- cleanup (only what this tool made)
    AdapterFactory::setOverride(null);
    $purge(['entity' => $entity, 'source' => $sid]);
    @unlink($journalFile);
}

$after = [];
foreach ($shared as $t) { $after[$t] = $count($t); }
chk('cleanup: every shared table has its count from before', $after === $before, json_encode(array_filter(array_map(null, $before, $after), fn ($p) => $p[0] !== $p[1])));
echo $fail === 0 ? "ALL PASS ($pass passed, 0 failed)\n" : "FAILED ($pass passed, $fail failed)\n";
exit($fail === 0 ? 0 : 1);
