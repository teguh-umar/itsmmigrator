<?php

namespace GlpiPlugin\Itsmmigrator;

use CommonDBTM;
use GLPIKey;
use Html;
use Session;

/**
 * One configured ITSM source, with ONE target entity (> 0, never recursive). The API key lives in
 * `api_key`, encrypted with GLPIKey. The form never renders it back; an empty value on update
 * keeps the stored one.
 */
class Source extends CommonDBTM
{
    public static $rightname = RightDefinition::CONFIG;

    public const ADAPTERS  = ['freshservice', 'sdp'];
    public const SCHEDULES = ['manual', 'weekly'];

    /** The production WAF reads a URL or a path in a POST field as an attack (hub rule 11, WAF case 9). */
    public const FS_SUFFIX = '.freshservice.com';
    private const ACCOUNT_RE = '/^([a-z0-9-]{1,63})(?:\.freshservice\.com)?$/';
    private const HOST_RE    = '/^[a-z0-9](?:[a-z0-9.-]{0,252})$/';
    private const CA_FILE_RE = '/^[A-Za-z0-9._-]{1,100}\.(?:pem|crt)$/';

    /** The account name of a stored `https://<name>.freshservice.com`, '' for anything else. */
    public static function fsAccount(string $baseUrl): string
    {
        return preg_match('#^https://([a-z0-9-]{1,63})\.freshservice\.com/?$#i', trim($baseUrl), $m) === 1 ? strtolower($m[1]) : '';
    }

    /** @return array{scheme:string,host:string,port:string} the parts of a stored SDP base URL (empty strings when absent) */
    public static function urlParts(string $baseUrl): array
    {
        $p = parse_url(trim($baseUrl));
        return [
            'scheme' => is_array($p) ? strtolower((string) ($p['scheme'] ?? '')) : '',
            'host'   => is_array($p) ? strtolower((string) ($p['host'] ?? '')) : '',
            'port'   => is_array($p) && isset($p['port']) ? (string) $p['port'] : '',
        ];
    }

    /** The folder that holds CA bundles an administrator puts on the server; the form only posts a file name. */
    public static function caDir(): string
    {
        return (defined('GLPI_PLUGIN_DOC_DIR') ? GLPI_PLUGIN_DOC_DIR : sys_get_temp_dir()) . '/itsmmigrator/ca';
    }

    /** @return string[] the CA bundle file names in $dir, sorted */
    public static function caFiles(string $dir): array
    {
        $out = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f) {
            if (preg_match(self::CA_FILE_RE, $f) === 1 && is_file($dir . '/' . $f)) {
                $out[] = $f;
            }
        }
        sort($out);
        return $out;
    }

    /**
     * Turns the form's WAF-safe fields into the stored columns. The form posts no URL and no path:
     * - `fs_account` (a single word) -> base_url `https://<account>.freshservice.com`;
     * - `sdp_scheme` + `sdp_host` + `sdp_port` -> base_url of an SDP source;
     * - `ca_bundle_file` (a file name from caDir(), '' = none, 'current' = keep) -> ca_bundle_path.
     * An empty account or host keeps the stored base URL (the stored value is never posted back).
     * Pure apart from the file list passed in.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $stored
     * @param string[] $caFiles
     * @return array{0: array<string,mixed>, 1: string[]} the input with the columns, and the errors
     */
    public static function fromForm(array $input, array $stored, string $caDir, array $caFiles): array
    {
        $errors  = [];
        $adapter = (string) ($input['adapter'] ?? $stored['adapter'] ?? '');

        if (array_key_exists('fs_account', $input)) {
            $v = strtolower(trim((string) $input['fs_account']));
            unset($input['fs_account']);
            if ($v !== '' && $adapter === 'freshservice') {
                if (preg_match(self::ACCOUNT_RE, $v, $m) === 1) {
                    $input['base_url'] = 'https://' . $m[1] . self::FS_SUFFIX;
                } else {
                    $errors[] = __('The Freshservice account is the single word before .freshservice.com (letters, digits and dashes).', 'itsmmigrator');
                }
            }
        }

        $host = array_key_exists('sdp_host', $input) ? strtolower(trim((string) $input['sdp_host'])) : '';
        $port = trim((string) ($input['sdp_port'] ?? ''));
        $scheme = (string) ($input['sdp_scheme'] ?? 'https');
        unset($input['sdp_host'], $input['sdp_port'], $input['sdp_scheme']);
        if ($host !== '' && $adapter === 'sdp') {
            if (preg_match(self::HOST_RE, $host) !== 1 || !in_array($scheme, ['https', 'http'], true)
                || ($port !== '' && (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535))) {
                $errors[] = __('ServiceDesk Plus server: a host name (letters, digits, dots, dashes) and an optional port 1-65535.', 'itsmmigrator');
            } else {
                $input['base_url'] = $scheme . '://' . $host . ($port !== '' ? ':' . (int) $port : '');
            }
        }

        if (array_key_exists('ca_bundle_file', $input)) {
            $v = trim((string) $input['ca_bundle_file']);
            unset($input['ca_bundle_file']);
            if ($v === '') {
                $input['ca_bundle_path'] = null;
            } elseif ($v !== 'current') {
                if (preg_match(self::CA_FILE_RE, $v) === 1 && in_array($v, $caFiles, true)) {
                    $input['ca_bundle_path'] = rtrim($caDir, '/') . '/' . $v;
                } else {
                    $errors[] = __('Choose a CA bundle from the list.', 'itsmmigrator');
                }
            }
        }
        return [$input, $errors];
    }

    public static function getTable($classname = null)
    {
        return 'glpi_plugin_itsmmigrator_sources';
    }

    public static function getTypeName($nb = 0)
    {
        return _n('ITSM source', 'ITSM sources', $nb, 'itsmmigrator');
    }

    public static function getIcon()
    {
        return 'ti ti-database-import';
    }

    /** Instance method on purpose: CommonDBTM declares it non-static. */
    public function isEntityAssign()
    {
        return true;
    }

    /** Never recursive: a source's target entity is isolated (spec §0 principle 5). */
    public function maybeRecursive()
    {
        return false;
    }

    /** Core's getHeaderParameters() composes [title, '', ...these]. */
    public static function getSectorizedDetails(): array
    {
        return [\GlpiPlugin\Berkahsuite\Menu::SECTOR, 'itsmmigrator', 'source'];
    }

    public function rawSearchOptions()
    {
        $t = self::getTable();
        $o = static fn (int $id, string $field, string $name, string $type) => ['id' => $id, 'table' => $t, 'field' => $field, 'name' => $name, 'datatype' => $type, 'massiveaction' => false];
        return [
            ['id' => 'common', 'name' => self::getTypeName(2)],
            $o(1, 'name', __('Name'), 'itemlink'),
            $o(2, 'adapter', __('Adapter', 'itsmmigrator'), 'string'),
            $o(3, 'base_url', __('Base URL', 'itsmmigrator'), 'string'),
            $o(4, 'schedule', __('Schedule', 'itsmmigrator'), 'string'),
            $o(5, 'watermark', __('Watermark', 'itsmmigrator'), 'datetime'),
            $o(6, 'is_active', __('Active'), 'bool'),
            ['id' => 80, 'table' => 'glpi_entities', 'field' => 'completename', 'name' => \Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false],
        ];
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight(RightDefinition::CONFIG, READ);
    }

    public static function canCreate(): bool
    {
        return (bool) Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }

    public static function canUpdate(): bool
    {
        return (bool) Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }

    public static function canPurge(): bool
    {
        return (bool) Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }

    /**
     * Validation errors for a posted source. Pure: no GLPI calls, so tests can assert on it.
     *
     * @param array<string,mixed> $input  posted fields (only keys present are checked)
     * @param array<string,mixed> $stored current row ([] on add)
     * @param string[] $otherActive names of the OTHER active sources that use the same adapter
     *                              (the maps key has no sources_id, spec §3: one active source per adapter)
     * @return string[]
     */
    public static function errors(array $input, array $stored, array $otherActive = []): array
    {
        $merged = array_merge($stored, $input);
        $add    = $stored === [];
        $errors = [];

        if ($add || array_key_exists('name', $input)) {
            if (trim((string) ($merged['name'] ?? '')) === '') {
                $errors[] = __('The name is required.', 'itsmmigrator');
            }
        }
        if ($add || array_key_exists('adapter', $input)) {
            if (!in_array((string) ($merged['adapter'] ?? ''), self::ADAPTERS, true)) {
                $errors[] = __('Choose an adapter.', 'itsmmigrator');
            }
        }
        if ($add || array_key_exists('entities_id', $input)) {
            // Nothing lands in the Root Entity (spec §0 principle 5).
            if ((int) ($merged['entities_id'] ?? 0) <= 0) {
                $errors[] = __('Choose a target entity below the root entity.', 'itsmmigrator');
            }
        }
        if ($add || array_key_exists('base_url', $input)) {
            // TLS is always verified: plain http is refused, except an SDP on this machine (a local test install).
            $url = trim((string) ($merged['base_url'] ?? ''));
            $ok  = ($merged['adapter'] ?? '') === 'sdp'
                ? \GlpiPlugin\Itsmmigrator\Adapter\Sdp\SdpClient::isBaseAccepted(rtrim($url, '/'))
                : (bool) preg_match('#^https://[^\s/]+#i', $url);
            if (!$ok) {
                $errors[] = match ((string) ($merged['adapter'] ?? '')) {
                    'freshservice' => __('Enter the Freshservice account (the word before .freshservice.com).', 'itsmmigrator'),
                    'sdp'          => __('The base URL must start with https:// (http only for localhost).', 'itsmmigrator'),
                    default        => __('The base URL must start with https://.', 'itsmmigrator'),
                };
            }
        }
        // is_active defaults to 1 in the table, so an add without the field is active too.
        if ($otherActive !== [] && (int) ($merged['is_active'] ?? 1) === 1) {
            $errors[] = sprintf(
                __('Another active source already uses the %1$s adapter (%2$s). Deactivate it first: only one active source per adapter is supported.', 'itsmmigrator'),
                (string) ($merged['adapter'] ?? ''),
                implode(', ', $otherActive)
            );
        }
        // The end of the range and which date it is about.
        if (array_key_exists('import_until', $input) && trim((string) $input['import_until']) !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?Z?)?$/', trim((string) $input['import_until']))) {
            $errors[] = __('Import tickets until: use a date like 2026-01-31.', 'itsmmigrator');
        }
        if (array_key_exists('import_date_basis', $input) && !in_array((string) $input['import_date_basis'], ['', 'updated', 'created'], true)) {
            $errors[] = __('Unknown date to use for the range.', 'itsmmigrator');
        }
        if (trim((string) ($input['import_since'] ?? '')) !== '' && trim((string) ($input['import_until'] ?? '')) !== ''
            && DateRange::parse($input['import_since'], false) !== null && DateRange::parse($input['import_until'], true) !== null
            && DateRange::parse($input['import_since'], false) > DateRange::parse($input['import_until'], true)) {
            $errors[] = __('The start date is after the end date.', 'itsmmigrator');
        }
        // Import tickets updated since: a date (or an ISO time), checked before it is stored in the options.
        if (array_key_exists('import_since', $input) && trim((string) $input['import_since']) !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?Z?)?$/', trim((string) $input['import_since']))) {
            $errors[] = __('Import tickets updated since: use a date like 2026-01-01.', 'itsmmigrator');
        }
        if (array_key_exists('schedule', $input) &&!in_array((string) $input['schedule'], self::SCHEDULES, true)) {
            $errors[] = __('Unknown schedule.', 'itsmmigrator');
        }
        foreach (['status_map', 'priority_map', 'type_map', 'options'] as $json) {
            $v = trim((string) ($input[$json] ?? ''));
            if ($v !== '' && !is_array(json_decode($v, true))) {
                $errors[] = sprintf(__('%s is not valid JSON.', 'itsmmigrator'), $json);
            }
        }
        return $errors;
    }

    /**
     * Shapes a posted source for storage. Pure except for the injected encrypter, so tests can
     * pass a fake. An empty api_key keeps the stored one.
     *
     * @param array<string,mixed> $input
     * @param callable(string):string $encrypt
     * @return array<string,mixed>
     */
    public static function prepare(array $input, callable $encrypt, array $stored = []): array
    {
        // A source is never recursive, whatever the form posted.
        unset($input['is_recursive']);

        if (array_key_exists('api_key', $input)) {
            $key = (string) $input['api_key'];
            if ($key === '') {
                unset($input['api_key']);
            } else {
                $input['api_key'] = $encrypt($key);
            }
        }
        foreach (['status_map', 'priority_map', 'type_map', 'options'] as $json) {
            if (array_key_exists($json, $input) && trim((string) $input[$json]) === '') {
                $input[$json] = null;
            }
        }
        // Two settings live in the options JSON and have their own form fields: the category list (one path per line)
        // and the "import tickets updated since" date. Everything else in options is kept as it is.
        if (array_key_exists('ticket_categories_text', $input) || array_key_exists('import_since', $input) || array_key_exists('import_until', $input) || array_key_exists('import_date_basis', $input) || array_key_exists('import_approvals', $input) || array_key_exists('ldap_directories_sent', $input)) {
            $options = json_decode((string) ($input['options'] ?? $stored['options'] ?? ''), true);
            $options = is_array($options) ? $options : [];
            // The LDAP directories to search (rc42). A multiple select posts nothing when none is chosen, so the
            // form also posts ldap_directories_sent: then "none chosen" means "every active directory".
            if (array_key_exists('ldap_directories_sent', $input)) {
                $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($input['ldap_directories'] ?? [])), static fn (int $i): bool => $i > 0)));
                if ($ids === []) {
                    unset($options['ldap_directories']);
                } else {
                    $options['ldap_directories'] = $ids;
                }
                unset($input['ldap_directories_sent'], $input['ldap_directories']);
            }
            if (array_key_exists('ticket_categories_text', $input)) {
                $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $input['ticket_categories_text']) ?: []), static fn (string $l): bool => $l !== ''));
                if ($lines === []) {
                    unset($options['ticket_categories']);
                } else {
                    $options['ticket_categories'] = $lines;
                }
                unset($input['ticket_categories_text']);
            }
            if (array_key_exists('import_since', $input)) {
                $d = trim((string) $input['import_since']);
                if ($d === '') {
                    unset($options['import_since']);
                } else {
                    $options['import_since'] = $d;
                }
                unset($input['import_since']);
            }
            if (array_key_exists('import_approvals', $input)) {
                if (empty($input['import_approvals'])) {
                    unset($options['import_approvals']);
                } else {
                    $options['import_approvals'] = true;
                }
                unset($input['import_approvals']);
            }
            foreach (['import_until', 'import_date_basis'] as $key) {
                if (array_key_exists($key, $input)) {
                    $v = trim((string) $input[$key]);
                    if ($v === '' || ($key === 'import_date_basis' && $v === 'updated')) {
                        unset($options[$key]); // empty = off; "updated" is the default
                    } else {
                        $options[$key] = $v;
                    }
                    unset($input[$key]);
                }
            }
            $input['options'] = $options === [] ? null : json_encode($options, JSON_UNESCAPED_UNICODE);
        }        if (array_key_exists('base_url', $input)) {
            $input['base_url'] = rtrim(trim((string) $input['base_url']), '/');
        }
        return $input;
    }

    /** Shows each error and returns true when there is at least one. */
    private function refuse(array $errors): bool
    {
        foreach ($errors as $e) {
            Session::addMessageAfterRedirect(htmlescape($e), false, ERROR);
        }
        return $errors !== [];
    }

    private static function encrypter(): callable
    {
        return static fn (string $plain): string => (new GLPIKey())->encrypt($plain);
    }

    /**
     * Names of the other ACTIVE sources on this adapter (excluding $exceptId).
     *
     * @return string[]
     */
    private static function otherActiveOnAdapter(string $adapter, int $exceptId): array
    {
        global $DB;
        if ($adapter === '') {
            return [];
        }
        $names = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['adapter' => $adapter, 'is_active' => 1, ['NOT' => ['id' => $exceptId]]],
        ]) as $row) {
            $names[] = (string) $row['name'];
        }
        return $names;
    }

    public function prepareInputForAdd($input)
    {
        [$input, $formErrors] = self::fromForm($input, [], self::caDir(), self::caFiles(self::caDir()));
        $others = self::otherActiveOnAdapter((string) ($input['adapter'] ?? ''), 0);
        return $this->refuse(array_merge($formErrors, self::errors($input, [], $others))) ? false : self::prepare($input, self::encrypter());
    }

    public function prepareInputForUpdate($input)
    {
        [$input, $formErrors] = self::fromForm($input, $this->fields, self::caDir(), self::caFiles(self::caDir()));
        $adapter = (string) ($input['adapter'] ?? $this->fields['adapter'] ?? '');
        $others  = self::otherActiveOnAdapter($adapter, (int) ($this->fields['id'] ?? 0));
        return $this->refuse(array_merge($formErrors, self::errors($input, $this->fields, $others))) ? false : self::prepare($input, self::encrypter(), $this->fields);
    }

    /**
     * The source an id from a request points at, only when the signed-in user may reach its target entity (hub entity
     * rule 6: an id that comes from a request is always access-checked). The caller has already checked the right it
     * needs (the run right for a run or the catalog, the configuration right for the category list): `can()` is not
     * used here because on a Source it means the CONFIGURATION right, which a user who may only run does not have.
     * Null when the source does not exist or its entity is out of reach, so a caller answers "unknown source" and never
     * says which.
     */
    public static function accessible(int $id): ?self
    {
        $src = new self();
        if ($id <= 0 || !$src->getFromDB($id)) {
            return null;
        }
        return \Session::haveAccessToEntity((int) $src->fields['entities_id']) ? $src : null;
    }

    /** The only place a stored key is decrypted. */
    public function apiKey(): string
    {
        $raw = (string) ($this->fields['api_key'] ?? '');
        return $raw === '' ? '' : (string) ((new GLPIKey())->decrypt($raw) ?? '');
    }

    public function showForm($ID, array $options = [])
    {
        $ID = (int) $ID;
        if ($ID > 0) {
            if (!$this->can($ID, READ)) {
                return false;
            }
            $f = $this->fields;
        } else {
            if (!static::canCreate()) {
                return false;
            }
            $f = ['name' => '', 'adapter' => 'freshservice', 'base_url' => '', 'api_key' => '', 'ca_bundle_path' => '',
                'entities_id' => 0, 'schedule' => 'manual', 'is_active' => 1];
        }
        $canedit = $ID > 0 ? $this->can($ID, UPDATE) : true;
        $dis     = $canedit ? '' : ' disabled';
        $has     = (string) $f['api_key'] !== '';

        echo "<div class='card'><div class='card-body'>";
        echo '<form method="post" action="' . htmlescape(static::getFormURL()) . '">';
        echo Html::hidden('id', ['value' => $ID]);

        echo '<div class="mb-2"><label class="form-label" for="itsmmigrator-src-name">' . __s('Name') . '</label>';
        echo '<input type="text" class="form-control" id="itsmmigrator-src-name" name="name" value="' . htmlescape((string) $f['name']) . '"' . $dis . '></div>';

        echo '<div class="mb-2"><label class="form-label" for="itsmmigrator-src-adapter">' . __s('Adapter', 'itsmmigrator') . '</label>';
        echo '<select class="form-select" id="itsmmigrator-src-adapter" name="adapter"' . $dis . '>';
        foreach (self::ADAPTERS as $a) {
            echo '<option value="' . htmlescape($a) . '"' . ($a === $f['adapter'] ? ' selected' : '') . '>' . htmlescape($a) . '</option>';
        }
        echo '</select></div>';

        echo self::addressFields($f, $dis, $ID === 0);
        echo Html::scriptBlock(self::addressScript());

        // The stored key is never written into the page: no value attribute, only a placeholder.
        echo '<div class="mb-2"><label class="form-label" for="itsmmigrator-src-key">' . __s('API key', 'itsmmigrator') . '</label>';
        echo '<input type="password" autocomplete="new-password" class="form-control" id="itsmmigrator-src-key" name="api_key" placeholder="' . htmlescape($has ? __('Stored - leave blank to keep', 'itsmmigrator') : __('Not set', 'itsmmigrator')) . '"' . $dis . '></div>';

        echo self::caField((string) ($f['ca_bundle_path'] ?? ''), $dis, self::caFiles(self::caDir()));
        echo self::ldapField(self::ldapDirectories($f), $dis, self::ldapChoices());

        echo '<div class="mb-2"><label class="form-label">' . __s('Target entity', 'itsmmigrator') . '</label>';
        \Entity::dropdown(['name' => 'entities_id', 'value' => (int) $f['entities_id'], 'entity' => -1, 'readonly' => !$canedit, 'rand' => 'itsmsrc']);
        echo '</div>';

        $optsAll = json_decode((string) ($f['options'] ?? ''), true);
        $sinceVal = is_array($optsAll) ? (string) ($optsAll['import_since'] ?? '') : '';
        echo '<div class="mb-2" style="max-width:20rem"><label class="form-label" for="itsmmigrator-src-since">' . __s('Import tickets updated since', 'itsmmigrator') . '</label>';
        echo '<input type="date" class="form-control" id="itsmmigrator-src-since" name="import_since" value="' . htmlescape($sinceVal) . '"' . $dis . '>';
        echo '<div class="form-text">' . __s('Tickets last updated before this date are left out. To add an older period later, lower the date and run with "Read everything": tickets already imported are skipped.', 'itsmmigrator') . '</div></div>';
        $untilVal = is_array($optsAll) ? (string) ($optsAll['import_until'] ?? '') : '';
        $basisVal = is_array($optsAll) ? (string) ($optsAll['import_date_basis'] ?? 'updated') : 'updated';
        echo '<div class="mb-2" style="max-width:20rem"><label class="form-label" for="itsmmigrator-src-until">' . __s('Import tickets until', 'itsmmigrator') . '</label>';
        echo '<input type="date" class="form-control" id="itsmmigrator-src-until" name="import_until" value="' . htmlescape($untilVal) . '"' . $dis . '>';
        echo '<div class="form-text">' . __s('Empty = no end date. With both dates, only that period is imported (the whole end day counts).', 'itsmmigrator') . '</div></div>';
        echo '<div class="mb-2" style="max-width:20rem"><label class="form-label" for="itsmmigrator-src-basis">' . __s('The dates are about', 'itsmmigrator') . '</label><select class="form-select" id="itsmmigrator-src-basis" name="import_date_basis"' . $dis . '>';
        echo '<option value="updated"' . ($basisVal !== 'created' ? ' selected' : '') . '>' . __s('the last update of the ticket (faster)', 'itsmmigrator') . '</option>';
        echo '<option value="created"' . ($basisVal === 'created' ? ' selected' : '') . '>' . __s('the day the ticket was created (reads more, slower)', 'itsmmigrator') . '</option></select></div>';
        $opts = json_decode((string) ($f['options'] ?? ''), true);
        echo '<div class="mb-2"><input type="hidden" name="import_approvals" value="0"><label class="form-check"><input type="checkbox" class="form-check-input" name="import_approvals" value="1"' . (is_array($opts) && !empty($opts['import_approvals']) ? ' checked' : '') . $dis . '> ' . __s('Import the approvals of each ticket (one more request per ticket; the approver must already be a GLPI user)', 'itsmmigrator') . '</label></div>';
        $catsText = is_array($opts) && is_array($opts['ticket_categories'] ?? null) ? implode("\n", array_map('strval', $opts['ticket_categories'])) : '';
        echo '<div class="mb-2"><label class="form-label" for="itsmmigrator-src-cats">' . __s('Import only these ticket categories', 'itsmmigrator') . '</label>';
        echo '<textarea class="form-control" rows="3" id="itsmmigrator-src-cats" name="ticket_categories_text" placeholder="' . htmlescape(__('One category path per line, e.g. Hardware > Laptop. Empty = all categories.', 'itsmmigrator')) . '"' . $dis . '>' . htmlescape($catsText) . '</textarea>';
        echo '<div class="form-text">' . __s('A path includes everything below it. Tickets of other categories are left out (and are picked up later if you widen this list).', 'itsmmigrator') . '</div></div>';
        // Read-only picker: lists the source's category paths (one GET, nothing stored or logged) so the paths can be chosen, not typed.
        if ($ID > 0 && $canedit) {
            echo '<div class="mb-3" id="itsm-cat-picker">';
            echo '<button type="button" class="btn btn-sm btn-outline-secondary" id="itsm-cat-load"><i class="ti ti-list-tree me-1"></i>' . __s('Show the categories of this source', 'itsmmigrator') . '</button>';
            echo '<div id="itsm-cat-box" class="mt-2" style="display:none"><input type="search" class="form-control form-control-sm mb-2" id="itsm-cat-filter" placeholder="' . htmlescape(__('Filter...', 'itsmmigrator')) . '">';
            echo '<div id="itsm-cat-list" class="border rounded p-2" style="max-height:18rem;overflow:auto"></div>';
            echo '<div class="form-text">' . __s('Click a category to add it to the list above. Only paths are shown; nothing is saved until you press Save.', 'itsmmigrator') . '</div></div>';
            echo '<div id="itsm-cat-msg" class="form-text text-danger"></div></div>';
            echo Html::scriptBlock(self::pickerScript($ID));
        } elseif ($ID === 0) {
            echo '<div class="form-text mb-3">' . __s('Save the source first: then its categories can be listed here.', 'itsmmigrator') . '</div>';
        }
        echo '<div class="mb-3"><label class="form-label" for="itsmmigrator-src-schedule">' . __s('Schedule', 'itsmmigrator') . '</label>';
        echo '<select class="form-select" id="itsmmigrator-src-schedule" name="schedule"' . $dis . '>';
        foreach (self::SCHEDULES as $s) {
            echo '<option value="' . htmlescape($s) . '"' . ($s === $f['schedule'] ? ' selected' : '') . '>' . htmlescape($s) . '</option>';
        }
        echo '</select></div>';

        echo '<div class="form-check mb-3"><input type="hidden" name="is_active" value="0">'
            . '<input class="form-check-input" type="checkbox" id="itsmmigrator-src-active" name="is_active" value="1"' . ((int) $f['is_active'] === 1 ? ' checked' : '') . $dis . '>'
            . '<label class="form-check-label" for="itsmmigrator-src-active">' . __s('Active') . '</label></div>';

        if ($canedit) {
            if ($ID > 0) {
                echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary me-2']);
                if (static::canPurge()) {
                    echo Html::submit(_sx('button', 'Delete permanently'), ['name' => 'purge', 'class' => 'btn btn-outline-danger', 'confirm' => __('Delete this source? Its mapping rows stay.', 'itsmmigrator')]);
                }
            } else {
                echo Html::submit(_sx('button', 'Add'), ['name' => 'add', 'class' => 'btn btn-primary']);
            }
        }
        Html::closeForm();
        echo '</div></div>';
        return true;
    }

    /**
     * The address fields. No input carries a URL or a stored value (WAF case 9): the Freshservice account is one word,
     * the SDP server is a host and a port, and an empty field keeps what is stored (shown as text only).
     *
     * @param array<string,mixed> $f the source row
     */
    public static function addressFields(array $f, string $dis, bool $isNew): string
    {
        $base    = (string) ($f['base_url'] ?? '');
        $adapter = (string) ($f['adapter'] ?? 'freshservice');
        $account = $adapter === 'freshservice' ? self::fsAccount($base) : '';
        $parts   = $adapter === 'sdp' ? self::urlParts($base) : ['scheme' => 'https', 'host' => '', 'port' => ''];
        $keep    = __('Leave empty to keep the stored address.', 'itsmmigrator');

        // One fieldset per adapter: only the chosen one shows. A disabled fieldset is not posted, so the hidden one never is.
        $set = static fn (string $a): string => '<fieldset data-itsm-adapter="' . $a . '"' . ($a === $adapter ? '' : ' hidden disabled') . '>';
        $h = $set('freshservice') . '<div class="mb-2" style="max-width:32rem"><label class="form-label" for="itsmmigrator-src-account">' . __s('Freshservice account', 'itsmmigrator') . '</label>';
        $h .= '<div class="input-group"><input type="text" class="form-control" id="itsmmigrator-src-account" name="fs_account" value="" autocomplete="off" spellcheck="false"'
            . ' placeholder="' . htmlescape($account !== '' ? $account : 'acme') . '"' . $dis . '><span class="input-group-text">' . htmlescape(self::FS_SUFFIX) . '</span></div>';
        $h .= '<div class="form-text">' . htmlescape(__('Only the word before .freshservice.com; the connection always uses https.', 'itsmmigrator'));
        if (!$isNew && $adapter === 'freshservice') {
            $h .= ' ' . htmlescape($account !== '' ? sprintf(__('Stored: %s.', 'itsmmigrator'), $account) : __('Stored: another address.', 'itsmmigrator')) . ' ' . htmlescape($keep);
        }
        $h .= '</div></div></fieldset>';

        $h .= $set('sdp') . '<div class="mb-2"><label class="form-label" for="itsmmigrator-src-sdphost">' . __s('ServiceDesk Plus server', 'itsmmigrator') . '</label>';
        $h .= '<div class="row g-2" style="max-width:40rem"><div class="col-3"><select class="form-select" name="sdp_scheme" aria-label="' . __s('Protocol', 'itsmmigrator') . '"' . $dis . '>';
        foreach (['https', 'http'] as $s) {
            $h .= '<option value="' . $s . '"' . (($parts['scheme'] ?: 'https') === $s ? ' selected' : '') . '>' . $s . '</option>';
        }
        $h .= '</select></div>';
        $h .= '<div class="col-6"><input type="text" class="form-control" id="itsmmigrator-src-sdphost" name="sdp_host" value="" autocomplete="off" spellcheck="false" placeholder="'
            . htmlescape($parts['host'] !== '' ? $parts['host'] : __('host name', 'itsmmigrator')) . '"' . $dis . '></div>';
        $h .= '<div class="col-3"><input type="text" inputmode="numeric" class="form-control" name="sdp_port" value="" aria-label="' . __s('Port', 'itsmmigrator') . '" placeholder="'
            . htmlescape($parts['port'] !== '' ? $parts['port'] : __('port', 'itsmmigrator')) . '"' . $dis . '></div></div>';
        if (!$isNew && $adapter === 'sdp') {
            $h .= '<div class="form-text">' . htmlescape($keep) . '</div>';
        }
        $h .= '</div></fieldset>';
        return $h;
    }

    /** Shows the fieldset of the chosen adapter and disables the other one (a disabled fieldset is not posted). */
    public static function addressScript(): string
    {
        return <<<'JS'
(function () {
    const sel = document.getElementById('itsmmigrator-src-adapter');
    if (!sel) { return; }
    function show() {
        document.querySelectorAll('fieldset[data-itsm-adapter]').forEach(function (fs) {
            const on = fs.getAttribute('data-itsm-adapter') === sel.value;
            fs.hidden = !on;
            fs.disabled = !on;
        });
    }
    sel.addEventListener('change', show);
    show();
})();
JS;
    }

    /**
     * The CA bundle: a list of the files an administrator put in caDir(), never a typed path (WAF case 9).
     *
     * @param string[] $files
     */
    public static function caField(string $stored, string $dis, array $files): string
    {
        $h = '<div class="mb-2" style="max-width:32rem"><label class="form-label" for="itsmmigrator-src-ca">' . __s('CA bundle (internal CA)', 'itsmmigrator') . '</label>';
        $h .= '<select class="form-select" id="itsmmigrator-src-ca" name="ca_bundle_file"' . $dis . '>';
        $h .= '<option value=""' . ($stored === '' ? ' selected' : '') . '>' . __s('None (the server\'s own CAs)', 'itsmmigrator') . '</option>';
        $inList = false;
        foreach ($files as $file) {
            $sel = $stored !== '' && basename($stored) === $file && dirname($stored) === self::caDir();
            $inList = $inList || $sel;
            $h .= '<option value="' . htmlescape($file) . '"' . ($sel ? ' selected' : '') . '>' . htmlescape($file) . '</option>';
        }
        if ($stored !== '' && !$inList) {
            $h .= '<option value="current" selected>' . __s('The file set earlier (kept)', 'itsmmigrator') . '</option>';
        }
        $h .= '</select><div class="form-text">' . __s('A PEM file placed by an administrator in the plugin\'s ca folder (files/_plugins/itsmmigrator/ca) on the GLPI server.', 'itsmmigrator') . '</div></div>';
        return $h;
    }

    /**
     * The LDAP directories chosen on a source (options JSON), in their order; [] = every active one. Pure.
     *
     * @param array<string,mixed> $fields a source row
     * @return list<int>
     */
    public static function ldapDirectories(array $fields): array
    {
        $o = json_decode((string) ($fields['options'] ?? ''), true);
        $ids = is_array($o) && is_array($o['ldap_directories'] ?? null) ? $o['ldap_directories'] : [];
        return array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
    }

    /** @return array<int,array{name:string,active:bool}> GLPI's LDAP directories (id => name, active), for the form */
    public static function ldapChoices(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_active'], 'FROM' => 'glpi_authldaps', 'ORDER' => ['id ASC']]) as $r) {
            $out[(int) $r['id']] = ['name' => (string) $r['name'], 'active' => (int) $r['is_active'] === 1];
        }
        return $out;
    }

    /**
     * Which LDAP directories the people lookup searches: ids only are posted (WAF-safe). None chosen = every active one.
     *
     * @param list<int> $chosen
     * @param array<int,array{name:string,active:bool}> $choices
     */
    public static function ldapField(array $chosen, string $dis, array $choices): string
    {
        $h = '<div class="mb-2" style="max-width:32rem"><label class="form-label" for="itsmmigrator-src-ldap">' . __s('LDAP directories to search for people', 'itsmmigrator') . '</label>';
        $h .= '<input type="hidden" name="ldap_directories_sent" value="1">';
        $h .= '<select class="form-select" id="itsmmigrator-src-ldap" name="ldap_directories[]" multiple size="' . max(2, min(6, count($choices))) . '"' . $dis . '>';
        foreach ($choices as $id => $c) {
            $label = $c['name'] . ' (' . $id . ')' . ($c['active'] ? '' : ' - ' . __('not active', 'itsmmigrator'));
            $h .= '<option value="' . (int) $id . '"' . (in_array((int) $id, $chosen, true) ? ' selected' : '') . '>' . htmlescape($label) . '</option>';
        }
        $h .= '</select><div class="form-text">' . __s('None selected = every active directory, the default one first. Only an active directory can be searched (Setup > Authentication > LDAP directories).', 'itsmmigrator') . '</div></div>';
        return $h;
    }

    /** The picker's script: one POST to ajax/categories.php, then a filterable list; a click appends the path. */
    private static function pickerScript(int $id): string
    {
        $url = json_encode('/plugins/itsmmigrator/ajax/categories.php');
        $sid = (int) $id;
        return <<<JS
(function () {
    const btn = document.getElementById('itsm-cat-load'), box = document.getElementById('itsm-cat-box'), list = document.getElementById('itsm-cat-list'),
          filter = document.getElementById('itsm-cat-filter'), msg = document.getElementById('itsm-cat-msg'), area = document.getElementById('itsmmigrator-src-cats');
    if (!btn || !area) { return; }
    let paths = [];
    function token() { const m = document.querySelector('meta[property="glpi:csrf_token"]'); return m ? m.getAttribute('content') : ''; }
    function chosen() { return area.value.split(/\\r?\\n/).map(s => s.trim().toLowerCase()); }
    function render() {
        const q = filter.value.trim().toLowerCase(), have = chosen();
        list.textContent = '';
        paths.filter(p => !q || p.toLowerCase().includes(q)).slice(0, 400).forEach(p => {
            const depth = p.split(' > ').length - 1, row = document.createElement('div');
            row.style.cssText = 'cursor:pointer;padding:1px 0;padding-left:' + (depth * 1.1) + 'rem';
            row.textContent = (have.includes(p.toLowerCase()) ? '\\u2713 ' : '') + p.split(' > ').pop();
            row.title = p;
            row.addEventListener('click', () => { if (!have.includes(p.toLowerCase())) { area.value = (area.value.trim() ? area.value.replace(/\\s+$/, '') + '\\n' : '') + p; } render(); });
            list.appendChild(row);
        });
    }
    btn.addEventListener('click', function () {
        msg.textContent = ''; btn.disabled = true;
        fetch({$url}, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ sources_id: '{$sid}' }),
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': token() } })
            .then(r => r.text().then(t => { try { return JSON.parse(t); } catch (e) { throw new Error('HTTP ' + r.status + ': not JSON'); } }))
            .then(r => { if (!r.success) { throw new Error(r.message || 'failed'); } paths = r.paths || []; box.style.display = ''; render(); if (r.truncated) { msg.textContent = 'The list is long: only the first part is shown, use the filter.'; } })
            .catch(e => { msg.textContent = e.message; })
            .finally(() => { btn.disabled = false; });
    });
    filter.addEventListener('input', render);
})();
JS;
    }
}
