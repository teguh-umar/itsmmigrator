<?php

namespace GlpiPlugin\Itsmmigrator\Adapter\Sdp;

use GlpiPlugin\Itsmmigrator\Adapter\ClientException;
use GlpiPlugin\Itsmmigrator\Adapter\Freshservice\FreshserviceClient;

/**
 * ServiceDesk Plus on-premises REST API v3, GET only (spec §8.1).
 *
 * - Every call is `{base}/api/v3/{path}`. Lists take one query parameter `input_data`, a JSON object with a `list_info`
 *   (row_count, start_index, sort, search criteria); the answer carries `list_info.has_more_rows`.
 * - Headers: `Accept: application/vnd.manageengine.sdp.v3+json` and `authtoken: <technician API key>`.
 * - SDP reports success in the body: `response_status.status_code` 2000 (or a list of statuses that are all 2000).
 *   Anything else is an error, with the reason in `response_status.messages[]`.
 * - 429 and 5xx are retried (Retry-After, else exponential); a dropped connection is retried too (GET only).
 * - The base URL must be https. Plain http is accepted for a loopback host only (a local test install).
 * - The key is sent to the source host only. Attachment links are relative to the source and fetched from it.
 * - TLS is always verified (CA bundle for an internal CA). Redirects are never followed.
 */
final class SdpClient
{
    public const ROW_COUNT = 100;
    public const MAX_RETRIES = 5;
    public const MAX_NETWORK_RETRIES = 4;
    public const ACCEPT = 'application/vnd.manageengine.sdp.v3+json';

    /** @var callable(string,array<int,string>,?string):array{status:int,headers:array<string,string>,body:string} */
    private $transport;
    /** @var callable(float):void */
    private $sleeper;
    private float $lastRequestAt = 0.0;
    private string $base;

    /**
     * @param callable|null $transport fn(string $url, list<string> $headerLines, ?string $sinkPath): array{status,headers,body}
     * @param callable|null $sleeper   fn(float $seconds): void
     */
    public function __construct(
        string $baseUrl,
        private readonly string $apiKey,
        ?callable $transport = null,
        ?callable $sleeper = null,
        private readonly float $minGapSeconds = 0.2,
        private readonly ?string $caBundle = null,
    ) {
        $this->base = rtrim(trim($baseUrl), '/');
        if (!self::isBaseAccepted($this->base)) {
            throw new ClientException('The ServiceDesk Plus base URL must be https://<host>[:port] (http only for localhost)', 0, 'config');
        }
        $this->transport = $transport ?? [$this, 'curlTransport'];
        $this->sleeper   = $sleeper ?? static function (float $s): void {
            usleep((int) ($s * 1_000_000));
        };
    }

    /** PURE. https://host[:port][/path], or http only when the host is a loopback name or address. */
    public static function isBaseAccepted(string $base): bool
    {
        if (!preg_match('#^(https?)://([^\s/:@?\#]+)(:\d{1,5})?(/[^\s?\#]*)?$#i', $base, $m)) {
            return false;
        }
        if (strtolower($m[1]) === 'https') {
            return true;
        }
        return in_array(strtolower($m[2]), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /**
     * PURE. The `input_data` value of a list call.
     *
     * @param list<array<string,mixed>> $criteria search_criteria entries
     */
    public static function listInput(int $startIndex, int $rowCount = self::ROW_COUNT, ?string $sortField = null, array $criteria = [], bool $totalCount = false): string
    {
        $li = ['row_count' => $rowCount, 'start_index' => $startIndex];
        if ($sortField !== null) {
            $li['sort_field'] = $sortField;
            $li['sort_order'] = 'asc';
        }
        if ($totalCount) {
            $li['get_total_count'] = true;
        }
        if ($criteria !== []) {
            $li['search_criteria'] = count($criteria) === 1 ? $criteria[0] : $criteria;
        }
        return (string) json_encode(['list_info' => $li], JSON_UNESCAPED_SLASHES);
    }

    /**
     * One GET of `/api/v3/{path}`, decoded and checked. $inputData is sent as `input_data` when given.
     *
     * @return array<mixed>
     * @throws ClientException
     */
    public function get(string $path, ?string $inputData = null): array
    {
        $url = $this->base . '/api/v3/' . ltrim($path, '/');
        if ($inputData !== null) {
            $url .= '?' . http_build_query(['input_data' => $inputData]);
        }
        $res  = $this->request($url, $this->headers(), null);
        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            throw new ClientException("ServiceDesk Plus answered a non-JSON body for $path", $res['status'], 'format');
        }
        $err = self::statusError($json);
        if ($err !== null) {
            throw new ClientException("ServiceDesk Plus refused $path: $err", $res['status'], 'api');
        }
        return $json;
    }

    /**
     * Download an attachment. $link is what SDP gives (`content_url`, a path on the source such as
     * `/api/v3/requests/12/_uploads/...`, or a full URL on the same host). Sent WITH the key, to the source host only.
     *
     * @throws ClientException
     */
    public function download(string $link, string $destPath): void
    {
        $url = self::resolveLink($this->base, $link);
        if ($url === null) {
            throw new ClientException('The attachment link does not point at the ServiceDesk Plus host', 0, 'config');
        }
        $res = $this->request($url, $this->headers('*/*'), $destPath);
        if ($res['status'] !== 200) {
            throw new ClientException('Attachment download failed (HTTP ' . $res['status'] . ')', $res['status']);
        }
    }

    /** PURE. A full URL for $link on $base's scheme, host and port; null when $link names another host. */
    public static function resolveLink(string $base, string $link): ?string
    {
        $link = trim($link);
        if ($link === '') {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $link)) {
            $b = parse_url($base);
            $l = parse_url($link);
            if (!is_array($b) || !is_array($l)) {
                return null;
            }
            $same = strtolower((string) ($b['scheme'] ?? '')) === strtolower((string) ($l['scheme'] ?? ''))
                && strtolower((string) ($b['host'] ?? '')) === strtolower((string) ($l['host'] ?? ''))
                && (int) ($b['port'] ?? 0) === (int) ($l['port'] ?? 0);
            return $same ? $link : null;
        }
        if (str_starts_with($link, '//')) {
            return null;
        }
        $origin = preg_replace('#^(https?://[^/]+).*$#i', '$1', $base);
        return $origin . '/' . ltrim($link, '/');
    }

    /**
     * PURE. Null when the body says success, else the messages joined. SDP puts one status object, or a list of them
     * (one per item of a batch), in `response_status`.
     *
     * @param array<mixed> $json
     */
    public static function statusError(array $json): ?string
    {
        $rs = $json['response_status'] ?? null;
        if (!is_array($rs)) {
            return null; // some single-item answers carry no status block; the HTTP status already said 2xx
        }
        $list = array_is_list($rs) ? $rs : [$rs];
        $bad = [];
        foreach ($list as $s) {
            if (!is_array($s)) {
                continue;
            }
            $code = (int) ($s['status_code'] ?? 2000);
            if ($code !== 2000) {
                $msgs = [];
                foreach ((array) ($s['messages'] ?? []) as $m) {
                    if (is_array($m)) {
                        $msgs[] = trim(($m['message'] ?? '') . ' ' . (isset($m['field']) ? '(' . $m['field'] . ')' : '') . ' ' . (isset($m['status_code']) ? '[' . $m['status_code'] . ']' : ''));
                    }
                }
                $bad[] = 'status ' . $code . ($msgs !== [] ? ': ' . implode('; ', $msgs) : '');
            }
        }
        return $bad === [] ? null : implode(' | ', $bad);
    }

    /** @return list<string> */
    private function headers(string $accept = self::ACCEPT): array
    {
        return ['Accept: ' . $accept, 'authtoken: ' . $this->apiKey];
    }

    /**
     * @param list<string> $headers
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function request(string $url, array $headers, ?string $sink): array
    {
        $attempt = 0;
        $netAttempt = 0;
        while (true) {
            $this->throttle();
            try {
                $res = ($this->transport)($url, $headers, $sink);
            } catch (ClientException $e) {
                $this->lastRequestAt = microtime(true);
                if ($e->reason === 'network' && $netAttempt < self::MAX_NETWORK_RETRIES) {
                    ($this->sleeper)((float) (2 ** ($netAttempt + 1)));
                    $netAttempt++;
                    continue;
                }
                throw $e;
            }
            $this->lastRequestAt = microtime(true);
            $st = (int) $res['status'];
            if ($st >= 200 && $st < 300) {
                return $res;
            }
            if ($st === 429 || $st >= 500) {
                if ($attempt >= self::MAX_RETRIES) {
                    throw new ClientException("Giving up after $attempt retries (HTTP $st)", $st, $st === 429 ? 'rate_limit' : 'server');
                }
                ($this->sleeper)($st === 429 ? FreshserviceClient::retryAfter($res['headers']) : (float) (2 ** $attempt));
                $attempt++;
                continue;
            }
            // SDP explains a 4xx in the body: keep its message.
            $detail = null;
            $json = json_decode((string) $res['body'], true);
            if (is_array($json)) {
                $detail = self::statusError($json);
            }
            $reason = $st === 401 || $st === 403 ? 'auth' : ($st === 404 ? 'not_found' : 'http');
            throw new ClientException(self::describe($st) . ($detail !== null ? ": $detail" : ''), $st, $reason);
        }
    }

    private static function describe(int $status): string
    {
        return match (true) {
            $status === 401 => 'ServiceDesk Plus refused the API key (HTTP 401)',
            $status === 403 => 'The technician of this API key has no access to this resource (HTTP 403)',
            $status === 404 => 'ServiceDesk Plus has no such resource (HTTP 404)',
            default         => "ServiceDesk Plus answered HTTP $status",
        };
    }

    private function throttle(): void
    {
        $gap = $this->minGapSeconds - (microtime(true) - $this->lastRequestAt);
        if ($this->lastRequestAt > 0.0 && $gap > 0) {
            ($this->sleeper)($gap);
        }
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private function curlTransport(string $url, array $headers, ?string $sink): array
    {
        if (!FreshserviceClient::isUrlAllowed($url)) {
            throw new ClientException('URL refused by GLPI_SERVERSIDE_URL_ALLOWLIST', 0, 'config');
        }
        $respHeaders = [];
        $fh = $sink !== null ? fopen($sink, 'wb') : null;
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_HTTPGET        => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[trim($k)] = trim($v);
                }
                return strlen($line);
            },
        ]);
        if ($this->caBundle !== null && $this->caBundle !== '') {
            curl_setopt($ch, CURLOPT_CAINFO, $this->caBundle);
        }
        if ($fh !== null) {
            curl_setopt($ch, CURLOPT_FILE, $fh);
        } else {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        }
        $body = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($fh !== null) {
            fclose($fh);
        }
        if ($body === false) {
            throw new ClientException('Network error talking to ServiceDesk Plus: ' . $err, 0, 'network');
        }
        return ['status' => $code, 'headers' => $respHeaders, 'body' => $sink !== null ? '' : (string) $body];
    }
}
