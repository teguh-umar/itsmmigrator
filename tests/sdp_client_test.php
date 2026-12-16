<?php

// SdpClient: ServiceDesk Plus on-prem API v3 (M4, GET only). Pure helpers and the request loop through a scripted transport.
require __DIR__ . '/bootstrap.php';
require_once ITSM_ROOT . '/src/Adapter/ClientException.php';
require_once ITSM_ROOT . '/src/Adapter/Freshservice/FreshserviceClient.php';
require_once ITSM_ROOT . '/src/Adapter/Sdp/SdpClient.php';

use GlpiPlugin\Itsmmigrator\Adapter\ClientException;
use GlpiPlugin\Itsmmigrator\Adapter\Sdp\SdpClient as C;

// ---- base URL
check('base: https host', C::isBaseAccepted('https://sdp.example.test'));
check('base: https host and port', C::isBaseAccepted('https://sdp.example.test:8443'));
check('base: http on localhost only', C::isBaseAccepted('http://localhost:8080') && C::isBaseAccepted('http://127.0.0.1:8080') && !C::isBaseAccepted('http://sdp.example.test:8080'));
check('base: credentials refused', !C::isBaseAccepted('https://u:p@sdp.example.test'));
check('base: query refused', !C::isBaseAccepted('https://sdp.example.test/?x=1'));
check('base: other scheme refused', !C::isBaseAccepted('ftp://sdp.example.test'));
$threw = false;
try { new C('http://sdp.example.test', 'k', fn () => []); } catch (ClientException $e) { $threw = $e->reason === 'config'; }
check('constructor: refuses plain http on a real host', $threw);

// ---- input_data
$in = json_decode(C::listInput(101, 100, 'last_updated_time', [['field' => 'last_updated_time', 'condition' => 'greater than', 'value' => '1700000000000']], true), true);
check('input: list_info row_count and start_index', $in['list_info']['row_count'] === 100 && $in['list_info']['start_index'] === 101);
check('input: sort ascending', $in['list_info']['sort_field'] === 'last_updated_time' && $in['list_info']['sort_order'] === 'asc');
check('input: one criterion is an object', isset($in['list_info']['search_criteria']['field']) && $in['list_info']['get_total_count'] === true);
$in2 = json_decode(C::listInput(1), true);
check('input: no sort, no criteria by default', !isset($in2['list_info']['sort_field']) && !isset($in2['list_info']['search_criteria']));

// ---- response_status
check('status: 2000 is success', C::statusError(['response_status' => ['status_code' => 2000, 'status' => 'success']]) === null);
check('status: no block is success', C::statusError(['request' => ['id' => '1']]) === null);
check('status: a list of 2000 is success', C::statusError(['response_status' => [['status_code' => 2000], ['status_code' => 2000]]]) === null);
$e = C::statusError(['response_status' => ['status_code' => 4000, 'messages' => [['status_code' => 4001, 'field' => 'input_data', 'message' => 'Invalid input']]]]);
check('status: 4000 explained with the message, field and code', $e !== null && str_contains($e, '4000') && str_contains($e, 'Invalid input') && str_contains($e, 'input_data') && str_contains($e, '4001'));

// ---- links
$b = 'https://sdp.example.test:8443';
check('link: a path joins the source origin', C::resolveLink($b, '/api/v3/requests/5/_uploads/x.png') === 'https://sdp.example.test:8443/api/v3/requests/5/_uploads/x.png');
check('link: a path without a leading slash too', C::resolveLink($b . '/', 'api/v3/x') === 'https://sdp.example.test:8443/api/v3/x');
check('link: a full URL on the same host and port is kept', C::resolveLink($b, 'https://sdp.example.test:8443/a/b') === 'https://sdp.example.test:8443/a/b');
check('link: another host is refused (the key never leaves)', C::resolveLink($b, 'https://evil.example.test/a') === null && C::resolveLink($b, '//evil.example.test/a') === null);
check('link: another port is refused', C::resolveLink($b, 'https://sdp.example.test/a') === null);
check('link: empty is refused', C::resolveLink($b, '  ') === null);

// ---- request loop
$calls = [];
$script = [];
$transport = function (string $url, array $h, ?string $sink) use (&$calls, &$script): array {
    $calls[] = ['url' => $url, 'h' => $h];
    $next = array_shift($script);
    if ($next instanceof ClientException) {
        throw $next;
    }
    return $next;
};
$sleeps = [];
$c = new C('https://sdp.example.test', 'SECRET-KEY', $transport, function (float $s) use (&$sleeps) { $sleeps[] = $s; }, 0.0);

$script = [['status' => 200, 'headers' => [], 'body' => json_encode(['requests' => [['id' => '7']], 'list_info' => ['has_more_rows' => false], 'response_status' => [['status_code' => 2000]]])]];
$r = $c->get('requests', C::listInput(1));
check('get: decoded body', ($r['requests'][0]['id'] ?? null) === '7');
check('get: url is /api/v3/<path>?input_data=', str_starts_with($calls[0]['url'], 'https://sdp.example.test/api/v3/requests?input_data='));
check('get: input_data is URL-encoded JSON', json_decode(urldecode(substr($calls[0]['url'], strpos($calls[0]['url'], '=') + 1)), true)['list_info']['start_index'] === 1);
check('get: v3 Accept and the authtoken header', in_array('Accept: application/vnd.manageengine.sdp.v3+json', $calls[0]['h'], true) && in_array('authtoken: SECRET-KEY', $calls[0]['h'], true));

$calls = []; $sleeps = [];
$script = [['status' => 429, 'headers' => ['Retry-After' => '3'], 'body' => ''], ['status' => 503, 'headers' => [], 'body' => ''], ['status' => 200, 'headers' => [], 'body' => '{"request":{"id":"9"}}']];
$r = $c->get('requests/9');
check('retry: 429 waits Retry-After, 5xx backs off, then succeeds', ($r['request']['id'] ?? null) === '9' && count($calls) === 3 && $sleeps === [3.0, 2.0]);

$calls = []; $sleeps = [];
$script = [new ClientException('reset', 0, 'network'), ['status' => 200, 'headers' => [], 'body' => '{"request":{"id":"9"}}']];
$c->get('requests/9');
check('retry: a dropped connection is retried', count($calls) === 2 && $sleeps === [2.0]);

$script = [['status' => 200, 'headers' => [], 'body' => json_encode(['response_status' => ['status_code' => 4000, 'messages' => [['message' => 'Invalid URL']]]])]];
$reason = null; $msg = '';
try { $c->get('nope'); } catch (ClientException $e) { $reason = $e->reason; $msg = $e->getMessage(); }
check('api error: a 2xx with status_code 4000 is an error with the message', $reason === 'api' && str_contains($msg, 'Invalid URL'));

$script = [['status' => 401, 'headers' => [], 'body' => json_encode(['response_status' => ['status_code' => 4000, 'messages' => [['status_code' => 4002, 'message' => 'UNAUTHORISED']]]])]];
$reason = null; $msg = '';
try { $c->get('requests'); } catch (ClientException $e) { $reason = $e->reason; $msg = $e->getMessage(); }
check('auth error: 401 is "auth", with the SDP message, never the key', $reason === 'auth' && str_contains($msg, 'UNAUTHORISED') && !str_contains($msg, 'SECRET-KEY'));

$script = [['status' => 200, 'headers' => [], 'body' => '<html>login</html>']];
$reason = null;
try { $c->get('requests'); } catch (ClientException $e) { $reason = $e->reason; }
check('format: a non-JSON answer (a login page) is refused', $reason === 'format');

// ---- download
$calls = [];
$script = [['status' => 200, 'headers' => [], 'body' => '']];
$c->download('/api/v3/requests/5/_uploads/a.png', sys_get_temp_dir() . '/sdp_dl_test.bin');
check('download: relative link fetched from the source with the key', $calls[0]['url'] === 'https://sdp.example.test/api/v3/requests/5/_uploads/a.png' && in_array('authtoken: SECRET-KEY', $calls[0]['h'], true));
$calls = []; $reason = null;
try { $c->download('https://elsewhere.example.test/a.png', sys_get_temp_dir() . '/sdp_dl_test.bin'); } catch (ClientException $e) { $reason = $e->reason; }
check('download: a link to another host is refused before any request', $reason === 'config' && $calls === []);

// ---- GET only
$src = (string) file_get_contents(ITSM_ROOT . '/src/Adapter/Sdp/SdpClient.php');
check('GET only: no POST, PUT or DELETE in the client', !preg_match('/CURLOPT_(POST|PUT|CUSTOMREQUEST)/', $src));
check('TLS: peer and host verified, redirects not followed', str_contains($src, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($src, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($src, 'CURLOPT_FOLLOWLOCATION => false'));

done();
