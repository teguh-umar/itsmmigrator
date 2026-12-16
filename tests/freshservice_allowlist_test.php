<?php

// FreshserviceClient checks every URL against GLPI's server-side URL allowlist before curl (0.1.0-rc37).
require __DIR__ . '/bootstrap.php';
require_once ITSM_ROOT . '/src/Adapter/ClientException.php';
require_once ITSM_ROOT . '/src/Adapter/Freshservice/FreshserviceClient.php';

use GlpiPlugin\Itsmmigrator\Adapter\ClientException;
use GlpiPlugin\Itsmmigrator\Adapter\Freshservice\FreshserviceClient as C;

/** Stand-in for GLPI's Toolbox::isUrlSafe(): GLPI's default list shape (http(s), host, path; no port or query). */
class Toolbox
{
    /** @var list<string> */
    public static array $seen = [];
    public static function isUrlSafe(string $url): bool
    {
        self::$seen[] = $url;
        return (bool) preg_match('#^https?://(acme\.example\.test|files\.example\.test)(/[^?\#]*)?$#i', $url);
    }
}

// ---- allowlistCopy (pure)
check('copy: plain https', C::allowlistCopy('https://acme.example.test/api/v2/agents') === 'https://acme.example.test/api/v2/agents');
check('copy: query dropped', C::allowlistCopy('https://acme.example.test/api/v2/tickets?page=2&per_page=100') === 'https://acme.example.test/api/v2/tickets');
check('copy: port dropped', C::allowlistCopy('https://acme.example.test:8443/api/v2/x') === 'https://acme.example.test/api/v2/x');
check('copy: credentials dropped', C::allowlistCopy('https://u:p@acme.example.test/a') === 'https://acme.example.test/a');
check('copy: fragment dropped', C::allowlistCopy('https://acme.example.test/a#f') === 'https://acme.example.test/a');
check('copy: scheme lowercased', C::allowlistCopy('HTTPS://acme.example.test/a') === 'https://acme.example.test/a');
check('copy: host only', C::allowlistCopy('https://acme.example.test') === 'https://acme.example.test');
check('copy: ftp refused', C::allowlistCopy('ftp://acme.example.test/a') === null);
check('copy: file refused', C::allowlistCopy('file:///etc/passwd') === null);
check('copy: no scheme refused', C::allowlistCopy('acme.example.test/a') === null);
check('copy: garbage refused', C::allowlistCopy('http:///nohost') === null);

// ---- isUrlAllowed through the Toolbox stand-in
Toolbox::$seen = [];
check('allowed: API URL with query', C::isUrlAllowed('https://acme.example.test/api/v2/tickets?page=3'));
check('Toolbox sees the copy without the query', Toolbox::$seen === ['https://acme.example.test/api/v2/tickets']);
check('allowed: pre-signed attachment link', C::isUrlAllowed('https://files.example.test/att/1.pdf?X-Amz-Signature=abc'));
check('refused: other host', !C::isUrlAllowed('https://evil.example.test/a'));
check('refused: internal address', !C::isUrlAllowed('https://169.254.169.254/latest/meta-data'));
check('refused: non-http scheme never reaches Toolbox', (function () {
    Toolbox::$seen = [];
    return !C::isUrlAllowed('gopher://acme.example.test/x') && Toolbox::$seen === [];
})());

// ---- the production transport refuses before curl (private curlTransport, called through reflection)
$client = new C('https://acme.example.test', 'SECRET-KEY-123');
$m = new ReflectionMethod(C::class, 'curlTransport');
$m->setAccessible(true);
$sink = sys_get_temp_dir() . '/itsm_allowlist_' . getmypid() . '.bin';
@unlink($sink);
try {
    $m->invoke($client, 'https://evil.example.test/steal', ['Accept: */*'], $sink);
    check('transport refuses a URL outside the allowlist', false);
} catch (ClientException $e) {
    check('transport refuses a URL outside the allowlist', $e->reason === 'config');
    check('refusal message does not echo the URL', !str_contains($e->getMessage(), 'evil'));
}
check('no sink file opened for a refused URL', !file_exists($sink));

// ---- source checks: every curl_init in the client follows the check, redirects stay off
$src = (string) file_get_contents(ITSM_ROOT . '/src/Adapter/Freshservice/FreshserviceClient.php');
check('one curl_init, after isUrlAllowed', substr_count($src, 'curl_init(') === 1
    && strpos($src, 'if (!self::isUrlAllowed($url))') < strpos($src, 'curl_init('));
check('FOLLOWLOCATION false', str_contains($src, 'CURLOPT_FOLLOWLOCATION => false'));
check('URL passed through CURLOPT_URL', str_contains($src, 'CURLOPT_URL            => $url'));
$others = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ITSM_ROOT . '/src', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() === 'php' && str_contains((string) file_get_contents($f->getPathname()), 'curl_init(')
        && !str_ends_with(str_replace('\\', '/', $f->getPathname()), 'Freshservice/FreshserviceClient.php')
        && !str_ends_with(str_replace('\\', '/', $f->getPathname()), 'Sdp/SdpClient.php')) {
        $others[] = $f->getFilename();
    }
}
check('no other curl_init in src/ (only the Freshservice and SDP clients)', $others === [], implode(', ', $others));
// The SDP client (M4) goes through the same allowlist check before curl is opened.
$sdp = (string) file_get_contents(ITSM_ROOT . '/src/Adapter/Sdp/SdpClient.php');
$pa = strpos($sdp, 'FreshserviceClient::isUrlAllowed($url)');
$pc = strpos($sdp, 'curl_init(');
check('SDP client: allowlist checked before curl_init', $pa !== false && $pc !== false && $pa < $pc);

done();
