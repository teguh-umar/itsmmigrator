<?php

require __DIR__ . '/bootstrap.php';
require_once ITSM_ROOT . '/src/Matching/UserMatcher.php';
require_once ITSM_ROOT . '/src/Matching/VisibleMatcher.php';
require_once ITSM_ROOT . '/src/MapRepository.php';
require_once ITSM_ROOT . '/src/Lock.php';
require_once ITSM_ROOT . '/src/Counters.php';

use GlpiPlugin\Itsmmigrator\Counters;
use GlpiPlugin\Itsmmigrator\Lock;
use GlpiPlugin\Itsmmigrator\MapRepository;
use GlpiPlugin\Itsmmigrator\Matching\UserMatcher as U;
use GlpiPlugin\Itsmmigrator\Matching\VisibleMatcher as V;

// ---- e-mails and logins
check('emails are lower-cased, trimmed, deduplicated', U::normalizeEmails([' A@X.com ', 'a@x.com', '', 'nomail']) === ['a@x.com']);
check('login drops DOMAIN\\ prefix', U::normalizeLogin('CORP\\Budi.S') === 'budi.s');
check('login drops @domain suffix', U::normalizeLogin('budi.s@corp.example') === 'budi.s');
check('empty login is empty', U::normalizeLogin(null) === '');

$pairs = [['old.example.co.id', 'new.example.com']];
check('alias: old -> new', U::aliasEmails(['ani@old.example.co.id'], $pairs) === ['ani@new.example.com']);
check('alias: new -> old (both directions)', U::aliasEmails(['ani@new.example.com'], $pairs) === ['ani@old.example.co.id']);
check('alias: unrelated domain gives nothing', U::aliasEmails(['ani@other.org'], $pairs) === []);
check('alias: a direct address is not repeated', U::aliasEmails(['a@old.example.co.id', 'a@new.example.com'], $pairs) === []);

// ---- decisions
$d = U::decide([7], []);
check('one email hit -> matched', $d['outcome'] === U::MATCHED && $d['users_id'] === 7);
$d = U::decide([7], [7]);
check('email and login agree -> matched', $d['outcome'] === U::MATCHED && $d['users_id'] === 7);
$d = U::decide([7], [9]);
check('email and login on different users -> needs_review with both', $d['outcome'] === U::NEEDS_REVIEW && $d['candidates'] === [7, 9] && $d['users_id'] === null);
$d = U::decide([7, 8], []);
check('email shared by two users -> needs_review', $d['outcome'] === U::NEEDS_REVIEW && $d['candidates'] === [7, 8]);
$d = U::decide([], [5]);
check('login only -> matched', $d['outcome'] === U::MATCHED && $d['users_id'] === 5);
$d = U::decide([], [5, 6]);
check('two login hits -> needs_review', $d['outcome'] === U::NEEDS_REVIEW);
$d = U::decide([], []);
check('nothing -> not_found', $d['outcome'] === U::NOT_FOUND && $d['users_id'] === null);
$d = U::decide([7, 7], []);
check('the same user twice is not ambiguity', $d['outcome'] === U::MATCHED);

// ---- visibility (groups, categories)
// Tree: 0 root > 1 parent > 2 target; 3 is a sibling branch.
$anc = [1, 0];
$rows = [
    ['id' => 10, 'entities_id' => 1, 'is_recursive' => 1], // parent, recursive: visible
    ['id' => 11, 'entities_id' => 1, 'is_recursive' => 0], // parent, not recursive: invisible
    ['id' => 12, 'entities_id' => 3, 'is_recursive' => 1], // sibling branch: invisible
    ['id' => 13, 'entities_id' => 0, 'is_recursive' => 1], // root, recursive: visible
    ['id' => 14, 'entities_id' => 2, 'is_recursive' => 0], // the target itself
];
$vis = array_column(V::visible($rows, 2, $anc), 'id');
check('visible: target first, then nearest ancestor, then root', $vis === [14, 10, 13], json_encode($vis));
check('visible: non-recursive ancestor row is hidden', !in_array(11, $vis, true));
check('visible: another branch is hidden', !in_array(12, $vis, true));
check('visible: nothing matches -> empty', V::visible([['id' => 1, 'entities_id' => 3, 'is_recursive' => 1]], 2, $anc) === []);
check('key is case/space insensitive', V::key('  ITOC   Team ') === V::key('itoc team'));

// ---- map decisions (spec §5 rule 1)
check('no row -> create', MapRepository::decide(null) === 'create');
check('ok -> skip', MapRepository::decide(['status' => 'ok']) === 'skip');
check('in_progress -> resume, never a new parent', MapRepository::decide(['status' => 'in_progress']) === 'resume');
check('failed -> skip by default', MapRepository::decide(['status' => 'failed']) === 'skip');
check('failed -> retry with --retry-failed', MapRepository::decide(['status' => 'failed'], ['retry_failed' => true]) === 'retry');
check('orphan -> skip by default', MapRepository::decide(['status' => 'orphan']) === 'skip');
check('orphan -> create with --recreate-missing', MapRepository::decide(['status' => 'orphan'], ['recreate_missing' => true]) === 'create');
check('needs_review -> skip until an admin resolves it', MapRepository::decide(['status' => 'needs_review']) === 'skip');
check('skipped / source_deleted -> skip', MapRepository::decide(['status' => 'skipped']) === 'skip' && MapRepository::decide(['status' => 'source_deleted']) === 'skip');

// ---- lock decisions (spec §5 rule 4)
$now = 1_000_000;
$live  = [['id' => 1, 'sources_id' => 3, 'runner' => 'cli', 'started_at' => 'T0', 'heartbeat_at' => date('Y-m-d H:i:s', $now - 60)]];
$stale = [['id' => 2, 'sources_id' => 3, 'runner' => 'web', 'started_at' => 'T0', 'heartbeat_at' => date('Y-m-d H:i:s', $now - 1000)]];
$v = Lock::evaluate([], $now, false);
check('lock: free -> proceed', $v['proceed'] === true && $v['abort_ids'] === []);
$v = Lock::evaluate($live, $now, false);
check('lock: live run refuses, names source/runner/started_at', !$v['proceed'] && str_contains($v['message'], 'Run already active') && str_contains($v['message'], 'cli') && str_contains($v['message'], 'T0'));
$v = Lock::evaluate($live, $now, true);
check('lock: --force-unlock never aborts a LIVE run', !$v['proceed'] && $v['abort_ids'] === []);
$v = Lock::evaluate($stale, $now, false);
check('lock: stale run still refuses, and says to force', !$v['proceed'] && $v['stale'] && str_contains($v['message'], 'force'));
$v = Lock::evaluate($stale, $now, true);
check('lock: stale run + force -> proceed and abort that run', $v['proceed'] && $v['abort_ids'] === [2]);
$v = Lock::evaluate(array_merge($stale, $live), $now, true);
check('lock: one live among stale rows is still live', !$v['proceed']);

// ---- rc43: e-mail domains of unmatched people, and aliases reach the LDAP search
check('domain: first e-mail, lower case', U::domainOf(['Ani@Corp.Example.CO.ID', 'x@y.org']) === 'corp.example.co.id');
check('domain: none -> (no e-mail)', U::domainOf([]) === '(no e-mail)' && U::domainOf(['']) === '(no e-mail)' && U::domainOf(['nomail']) === '(no e-mail)');
check('domain: not a plain domain -> (other)', U::domainOf(['a@localhost']) === '(other)' && U::domainOf(['a@bad_dom.com']) === '(other)');
$lines = Counters::detailLines('users', ['skipped_no_match' => 5, Counters::DOMAIN_DETAIL . 'b.com' => 2, Counters::DOMAIN_DETAIL . 'a.com' => 2, Counters::DOMAIN_DETAIL . 'z.org' => 3]);
check('detailLines: plain details on line 1', ($lines[0] ?? '') === 'users detail: skipped_no_match 5', json_encode($lines));
check('detailLines: domains on line 2, count desc then name', ($lines[1] ?? '') === 'users not matched, by e-mail domain: z.org 3, a.com 2, b.com 2', json_encode($lines));
check('detailLines: only domains -> one line', Counters::detailLines('users', [Counters::DOMAIN_DETAIL . 'a.com' => 1]) === ['users not matched, by e-mail domain: a.com 1']);
check('detailLines: empty -> none', Counters::detailLines('users', []) === []);
$uw = (string) file_get_contents(ITSM_ROOT . '/src/Writer/UserWriter.php');
check('UserWriter: LDAP search gets the alias e-mails', str_contains($uw, 'UserMatcher::aliasEmails($emails') && str_contains($uw, 'findAndImport($ldapEmails'));
check('UserWriter: unmatched person counts its domain', str_contains($uw, 'Counters::DOMAIN_DETAIL . UserMatcher::domainOf($emails)'));
check('UserWriter: no name or address in the domain detail', !preg_match('/DOMAIN_DETAIL\s*\.\s*\$(emails|login|name)/', $uw));

// ---- rc44: --email-alias on the command line
$r = U::parseAliasPairs(['OLD.example.co.id:new.example.com', ' corp.old.example.co.id : new.example.com ', 'old.example.co.id:new.example.com']);
check('alias option: two pairs, lower-cased, trimmed, deduplicated', $r['errors'] === [] && $r['pairs'] === [['old.example.co.id', 'new.example.com'], ['corp.old.example.co.id', 'new.example.com']], json_encode($r));
$r = U::parseAliasPairs(['old.example.co.id', 'a.com:b.com:c.com', 'https://x.com:y.com', 'a.com:a.com', 'localhost:b.com', 'ok.com:fine.org']);
check('alias option: bad values are errors by position, never echoed', count($r['errors']) === 5 && str_contains($r['errors'][0], 'number 1') && !str_contains(implode(' ', $r['errors']), 'x.com') && $r['pairs'] === [['ok.com', 'fine.org']], json_encode($r));
check('alias option: old.example.co.id person is also tried at new.example.com', U::aliasEmails(['ani@old.example.co.id'], U::parseAliasPairs(['old.example.co.id:new.example.com'])['pairs']) === ['ani@new.example.com']);
$rc = (string) file_get_contents(ITSM_ROOT . '/src/Console/RunCommand.php');
check('RunCommand: --email-alias exists, refuses bad values, adds to email_aliases in memory only', str_contains($rc, "addOption('email-alias'") && str_contains($rc, 'parseAliasPairs(') && str_contains($rc, "\$opts['email_aliases'] = array_merge(") && !preg_match('/email.alias[^\n]*->(update|add)\(/', $rc));

done();
