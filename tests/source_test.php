<?php

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/fixtures/glpi_stubs.php';
require_once ITSM_ROOT . '/src/Adapter/ClientException.php';
require_once ITSM_ROOT . '/src/Adapter/Freshservice/FreshserviceClient.php';
require_once ITSM_ROOT . '/src/Adapter/Sdp/SdpClient.php';
load_src('RightDefinition', 'DateRange', 'Source');

use GlpiPlugin\Itsmmigrator\Source;

$good = ['name' => 'FS legacy', 'adapter' => 'freshservice', 'base_url' => 'https://example.freshservice.com', 'entities_id' => 5];

check('a good source has no errors', Source::errors($good, []) === []);
check('empty name refused', Source::errors(['name' => ' '] + $good, []) !== []);
check('unknown adapter refused', Source::errors(['adapter' => 'jira'] + $good, []) !== []);
check('root entity refused', Source::errors(['entities_id' => 0] + $good, []) !== []);
check('missing entity refused on add', Source::errors(array_diff_key($good, ['entities_id' => 1]), []) !== []);
check('http base_url refused (TLS is never optional)', Source::errors(['base_url' => 'http://sdp.example:8080'] + $good, []) !== []);
check('https base_url with port accepted', Source::errors(['base_url' => 'https://sdp.example:8080'] + $good, []) === []);
check('sdp: http on localhost accepted (local test install)', Source::errors(['adapter' => 'sdp', 'base_url' => 'http://localhost:8080'] + $good, []) === []);
check('sdp: http on a real host refused', Source::errors(['adapter' => 'sdp', 'base_url' => 'http://sdp.example:8080'] + $good, []) !== []);
check('freshservice: http on localhost still refused', Source::errors(['base_url' => 'http://localhost:8080'] + $good, []) !== []);
check('bad schedule refused', Source::errors(['schedule' => 'daily'] + $good, []) !== []);
check('bad JSON map refused', Source::errors(['status_map' => '{oops'] + $good, []) !== []);
check('valid JSON map accepted', Source::errors(['status_map' => '{"Open":2}'] + $good, []) === []);

// Update: only the posted keys are checked, so a partial post does not trip on stored values.
$stored = $good + ['id' => 1];
check('update with only api_key posted is fine', Source::errors(['api_key' => 'x'], $stored) === []);
check('update cannot move the source to root', Source::errors(['entities_id' => 0], $stored) !== []);

// One active source per adapter (the maps key has no sources_id, spec §3).
check('second active source on the same adapter refused', Source::errors($good, [], ['FS legacy']) !== []);
check('add without is_active counts as active', Source::errors($good, [], ['x']) !== []);
check('an inactive source may share the adapter', Source::errors(['is_active' => 0] + $good, [], ['FS legacy']) === []);
check('saving the only active source is fine', Source::errors($good, [], []) === []);
check('reactivating while another is active is refused', Source::errors(['is_active' => 1], ['is_active' => 0] + $stored, ['other']) !== []);
check('editing an inactive source without touching is_active still reports a clash only if active',
    Source::errors(['name' => 'renamed'], ['is_active' => 0] + $stored, ['other']) === []);

$enc = static fn (string $s): string => 'ENC(' . $s . ')';
$out = Source::prepare(['api_key' => 'secret', 'base_url' => ' https://x.example/ ', 'is_recursive' => 1, 'options' => ''], $enc);
check('api_key is encrypted', ($out['api_key'] ?? '') === 'ENC(secret)');
check('empty api_key keeps the stored one (key dropped from the update)', !array_key_exists('api_key', Source::prepare(['api_key' => ''], $enc)));
check('is_recursive is never passed on', !array_key_exists('is_recursive', $out));
check('base_url is trimmed, trailing slash removed', ($out['base_url'] ?? '') === 'https://x.example');
check('empty JSON field stored as NULL', array_key_exists('options', $out) && $out['options'] === null);
check('plaintext key is never in the prepared input', !str_contains(json_encode($out), '"secret"'));

// ---- import_since
check('import_since: a date is accepted, an empty one too', Source::errors(['import_since' => '2026-01-01'] + $good, []) === [] && Source::errors(['import_since' => ''] + $good, []) === []);
check('import_since: rubbish is refused', Source::errors(['import_since' => 'last year'] + $good, []) !== [] && Source::errors(['import_since' => '01/01/2026'] + $good, []) !== []);
$o = json_decode((string) Source::prepare(['import_since' => '2026-01-01', 'ticket_categories_text' => "A\nB"], static fn ($s) => $s, ['options' => json_encode(['email_aliases' => [['a', 'b']]])])['options'], true);
check('import_since and the category list are both kept in options, other options untouched', $o === ['email_aliases' => [['a', 'b']], 'ticket_categories' => ['A', 'B'], 'import_since' => '2026-01-01']);
$o2 = Source::prepare(['import_since' => ''], static fn ($s) => $s, ['options' => json_encode(['import_since' => '2025-01-01'])]);
check('import_since: emptying the field removes it (options become null when nothing else is left)', $o2['options'] === null);
// ---- import_until / import_date_basis
check('import_until: a date is accepted, rubbish refused', Source::errors(['import_until' => '2026-01-31'] + $good, []) === [] && Source::errors(['import_until' => 'soon'] + $good, []) !== []);
check('import_date_basis: updated, created or empty only', Source::errors(['import_date_basis' => 'created'] + $good, []) === [] && Source::errors(['import_date_basis' => 'updated'] + $good, []) === [] && Source::errors(['import_date_basis' => ''] + $good, []) === [] && Source::errors(['import_date_basis' => 'whenever'] + $good, []) !== []);
check('a start date after the end date is refused', Source::errors(['import_since' => '2026-02-01', 'import_until' => '2026-01-31'] + $good, []) !== [] && Source::errors(['import_since' => '2026-01-01', 'import_until' => '2026-01-31'] + $good, []) === []);
$o = json_decode((string) Source::prepare(['import_since' => '2026-01-01', 'import_until' => '2026-01-31', 'import_date_basis' => 'created'], static fn ($s) => $s, ['options' => json_encode(['email_aliases' => [['a', 'b']]])])['options'], true);
check('range settings are kept in options next to the others', $o === ['email_aliases' => [['a', 'b']], 'import_since' => '2026-01-01', 'import_until' => '2026-01-31', 'import_date_basis' => 'created']);
$o3 = Source::prepare(['import_until' => '', 'import_date_basis' => 'updated'], static fn ($s) => $s, ['options' => json_encode(['import_until' => '2026-01-31', 'import_date_basis' => 'created'])]);
check('emptying the end date / choosing "updated" (the default) removes them', $o3['options'] === null);

// ---- WAF case 9 (0.1.0-rc38.1): the form posts no URL and no path; the server builds them.
$fs  = ['adapter' => 'freshservice', 'base_url' => 'https://acme.freshservice.com'];
[$in, $e] = Source::fromForm(['adapter' => 'freshservice', 'fs_account' => ' Acme '], [], '/srv/ca', []);
check('account -> https://<account>.freshservice.com', $e === [] && $in['base_url'] === 'https://acme.freshservice.com' && !array_key_exists('fs_account', $in));
[$in, $e] = Source::fromForm(['adapter' => 'freshservice', 'fs_account' => 'acme.freshservice.com'], [], '/srv/ca', []);
check('a pasted acme.freshservice.com gives the same address', $e === [] && $in['base_url'] === 'https://acme.freshservice.com');
foreach (['https://acme.freshservice.com', 'acme.evil.example', 'ac me', 'acme/../x', str_repeat('a', 64)] as $bad) {
    [$in, $e] = Source::fromForm(['adapter' => 'freshservice', 'fs_account' => $bad], [], '/srv/ca', []);
    check("account refused: $bad", $e !== [] && !array_key_exists('base_url', $in));
}
[$in, $e] = Source::fromForm(['adapter' => 'freshservice', 'fs_account' => ''], $fs, '/srv/ca', []);
check('empty account keeps the stored address (nothing posted back)', $e === [] && !array_key_exists('base_url', $in));
[$in, $e] = Source::fromForm(['adapter' => 'freshservice', 'fs_account' => ''], [], '/srv/ca', []);
check('add without an account: errors() asks for the account', Source::errors(['name' => 'n', 'entities_id' => 5] + $in, []) !== []
    && in_array('Enter the Freshservice account (the word before .freshservice.com).', Source::errors(['name' => 'n', 'entities_id' => 5] + $in, []), true));
check('fsAccount reads the stored account, nothing else', Source::fsAccount('https://acme.freshservice.com') === 'acme' && Source::fsAccount('https://x.example') === '');

[$in, $e] = Source::fromForm(['adapter' => 'sdp', 'sdp_scheme' => 'https', 'sdp_host' => 'SDP.example.org', 'sdp_port' => '8443'], [], '/srv/ca', []);
check('sdp host + port -> https://host:port', $e === [] && $in['base_url'] === 'https://sdp.example.org:8443' && !array_key_exists('sdp_host', $in));
[$in, $e] = Source::fromForm(['adapter' => 'sdp', 'sdp_scheme' => 'https', 'sdp_host' => 'sdp.example.org', 'sdp_port' => ''], [], '/srv/ca', []);
check('sdp without a port', $e === [] && $in['base_url'] === 'https://sdp.example.org');
foreach ([['https', 'sdp.example.org/x', ''], ['https', 'sdp.example.org', '99999'], ['ftp', 'sdp.example.org', ''], ['https', 'a b', '']] as [$s, $h, $p]) {
    [$in, $e] = Source::fromForm(['adapter' => 'sdp', 'sdp_scheme' => $s, 'sdp_host' => $h, 'sdp_port' => $p], [], '/srv/ca', []);
    check("sdp refused: $s $h $p", $e !== [] && !array_key_exists('base_url', $in));
}
[$in, $e] = Source::fromForm(['adapter' => 'freshservice', 'fs_account' => 'acme', 'sdp_scheme' => 'https', 'sdp_host' => '', 'sdp_port' => ''], [], '/srv/ca', []);
check('the SDP fields are ignored for a Freshservice source', $e === [] && $in['base_url'] === 'https://acme.freshservice.com' && !array_key_exists('sdp_scheme', $in));

[$in, $e] = Source::fromForm(['ca_bundle_file' => 'corp-ca.pem'], [], '/srv/ca', ['corp-ca.pem']);
check('CA bundle: a listed file name -> the path in the ca folder', $e === [] && $in['ca_bundle_path'] === '/srv/ca/corp-ca.pem');
[$in, $e] = Source::fromForm(['ca_bundle_file' => ''], [], '/srv/ca', ['corp-ca.pem']);
check('CA bundle: empty = none', $e === [] && array_key_exists('ca_bundle_path', $in) && $in['ca_bundle_path'] === null);
[$in, $e] = Source::fromForm(['ca_bundle_file' => 'current'], ['ca_bundle_path' => '/etc/x.pem'], '/srv/ca', []);
check('CA bundle: "current" keeps the stored path', $e === [] && !array_key_exists('ca_bundle_path', $in));
foreach (['../../etc/passwd', 'other.pem', '/etc/ssl/a.pem'] as $bad) {
    [$in, $e] = Source::fromForm(['ca_bundle_file' => $bad], [], '/srv/ca', ['corp-ca.pem']);
    check("CA bundle refused: $bad", $e !== [] && !array_key_exists('ca_bundle_path', $in));
}

// The rendered fields: no input value and no option value holds a URL, a scheme or a path.
$html = Source::addressFields(['adapter' => 'freshservice', 'base_url' => 'https://acme.freshservice.com'], '', false)
    . Source::addressFields(['adapter' => 'sdp', 'base_url' => 'https://sdp.example.org:8443'], '', false)
    . Source::caField('/srv/elsewhere/corp-ca.pem', '', ['corp-ca.pem', 'other.crt']);
preg_match_all('/\svalue="([^"]*)"/', $html, $vals);
$leaks = array_filter($vals[1], static fn (string $v): bool => stripos($v, 'http') !== false && !in_array($v, ['https', 'http'], true) || str_contains($v, '/') || str_contains($v, '\\') || str_contains($v, '://'));
check('form HTML: no URL or path in any value (only the words https/http in the protocol select)', $leaks === [] && $vals[1] !== [], implode(', ', $leaks));
check('form HTML: no base_url or ca_bundle_path field is posted any more', !str_contains($html, 'name="base_url"') && !str_contains($html, 'name="ca_bundle_path"'));
check('form HTML: the stored account is shown only as a placeholder', str_contains($html, 'placeholder="acme"') && str_contains($html, 'name="fs_account" value=""'));
check('form HTML: a stored CA file outside the list is kept as "current"', str_contains($html, '<option value="current" selected>'));
// rc38.2: only the chosen adapter's fields show; the other fieldset is hidden AND disabled (so it is not posted).
$fsHtml  = Source::addressFields(['adapter' => 'freshservice', 'base_url' => ''], '', true);
$sdpHtml = Source::addressFields(['adapter' => 'sdp', 'base_url' => 'https://sdp.example.org'], '', false);
check('freshservice: its fieldset is shown, the SDP one hidden and disabled',
    str_contains($fsHtml, '<fieldset data-itsm-adapter="freshservice">') && str_contains($fsHtml, '<fieldset data-itsm-adapter="sdp" hidden disabled>'));
check('sdp: its fieldset is shown, the Freshservice one hidden and disabled',
    str_contains($sdpHtml, '<fieldset data-itsm-adapter="sdp">') && str_contains($sdpHtml, '<fieldset data-itsm-adapter="freshservice" hidden disabled>'));
check('labels no longer repeat the adapter name', !str_contains($fsHtml, '(adapter ') && substr_count($fsHtml, '<fieldset') === 2 && substr_count($fsHtml, '</fieldset>') === 2);
check('the switch script toggles hidden and disabled on adapter change',
    str_contains(Source::addressScript(), "addEventListener('change'") && str_contains(Source::addressScript(), 'fs.disabled = !on') && str_contains(Source::addressScript(), 'fs.hidden = !on'));
// rc42: the LDAP directories to search, stored in options; ids only in the form.
$p = Source::prepare(['ldap_directories_sent' => '1', 'ldap_directories' => ['2', '0', 'x', '2']], static fn ($s) => $s, ['options' => json_encode(['import_since' => '2026-01-01'])]);
check('ldap directories: ids kept in options, junk and duplicates dropped, other options untouched',
    json_decode((string) $p['options'], true) === ['import_since' => '2026-01-01', 'ldap_directories' => [2]] && !array_key_exists('ldap_directories_sent', $p) && !array_key_exists('ldap_directories', $p));
$p = Source::prepare(['ldap_directories_sent' => '1'], static fn ($s) => $s, ['options' => json_encode(['ldap_directories' => [2]])]);
check('ldap directories: none chosen = removed (every active one)', $p['options'] === null);
check('ldapDirectories reads the stored choice', Source::ldapDirectories(['options' => json_encode(['ldap_directories' => [2, 3]])]) === [2, 3] && Source::ldapDirectories(['options' => null]) === []);
$lh = Source::ldapField([2], '', [1 => ['name' => 'AD One', 'active' => true], 2 => ['name' => 'AD Two', 'active' => true], 4 => ['name' => 'AD Four', 'active' => false]]);
check('ldap field: posts ids only, the chosen one selected, an inactive one marked',
    str_contains($lh, 'name="ldap_directories[]" multiple') && str_contains($lh, '<option value="2" selected>AD Two (2)</option>') && str_contains($lh, 'AD Four (4) - not active') && str_contains($lh, 'name="ldap_directories_sent" value="1"'));
$form = (string) file_get_contents(ITSM_ROOT . '/src/Source.php');
check('showForm shows the LDAP directory field', str_contains($form, 'echo self::ldapField(self::ldapDirectories($f), $dis, self::ldapChoices());'));
check('showForm loads the switch script', str_contains($form, 'echo Html::scriptBlock(self::addressScript());'));
check('showForm uses the WAF-safe fields', str_contains($form, 'echo self::addressFields(') && str_contains($form, 'echo self::caField(') && !str_contains($form, 'name="base_url"'));
check('add and update go through fromForm first', substr_count($form, 'self::fromForm($input') === 2);
done();
