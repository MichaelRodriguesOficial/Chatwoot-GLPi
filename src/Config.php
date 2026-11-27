<?php

namespace GlpiPlugin\Chatwoot;

use CommonDBTM;
use CommonGLPI;
use Entity;
use GLPIKey;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Toolbox\IPUtilities;
use Location;
use Session;
use User;

class Config extends CommonDBTM
{
    public static string $rightname = 'config';

    /**
     * Fields stored encrypted (GLPIKey).
     * Kept in sync with Hooks::SECURED_FIELDS in setup.php.
     */
    public const ENCRYPTED_FIELDS = ['api_key', 'hmac_token', 'dashboard_app_token'];

    /**
     * Kind of payload inside each GLPIKey-encrypted token. Every verifier
     * checks its own kind, so a per-document link can never be replayed as a
     * capability (or the other way round) — they share the same encryption
     * key and the same `uid`/`exp` fields.
     */
    private const TOKEN_TYPE_CAPABILITY    = 'cap';
    private const TOKEN_TYPE_DOCUMENT_LINK = 'doc';

    /** Seconds a capability minted by dashboard_identify.php stays valid. */
    public const CAPABILITY_TTL = 300;

    /**
     * Throttle for dashboard_identify.php — the only endpoint that accepts a
     * raw identifier/phone, and therefore the only one an enumeration attempt
     * could use. Counted per source IP; sized for a whole team of agents
     * behind one office NAT (each agent identifies once per conversation and
     * then reuses the capability for up to CAPABILITY_TTL seconds).
     */
    private const ACCESS_LOG_WINDOW_SECONDS = 60;
    private const ACCESS_LOG_MAX_PER_WINDOW = 60;

    /**
     * Records an unexpected failure in GLPI's own php-errors log
     * (files/_log/php-errors.log) without interrupting the request — used by
     * every graceful-degradation path, so a missing list or label always
     * leaves a trace instead of failing silently. Toolbox::logInFile() rather
     * than trigger_error(): in debug mode GLPI's error handler may turn a
     * warning into an exception, which would defeat the fallback itself.
     */
    public static function logError(string $where, \Throwable|string $error): void
    {
        $message = $error instanceof \Throwable
            ? sprintf("[chatwoot] %s: %s (%s:%d)\n", $where, $error->getMessage(), basename($error->getFile()), $error->getLine())
            : sprintf("[chatwoot] %s: %s\n", $where, $error);
        try {
            if (class_exists('\\Toolbox') && method_exists('\\Toolbox', 'logInFile')) {
                \Toolbox::logInFile('php-errors', $message);
                return;
            }
        } catch (\Throwable $ignored) {
            // Fall through to PHP's own log below.
        }
        error_log(rtrim($message));
    }

    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_chatwoot_configs';
    }

    public static function getTypeName($nb = 0): string
    {
        return __('Chatwoot', 'chatwoot');
    }

    public static function canCreate(): bool
    {
        // Single row (id=1), created on install. Never through the generic form.
        return false;
    }

    public function canPurgeItem(): bool
    {
        return false;
    }

    /**
     * Fetches (or creates, if missing) the single configuration row.
     */
    public static function getInstance(): self
    {
        $config = new self();
        if (!$config->getFromDB(1)) {
            $config->add(['id' => 1]);
            $config->getFromDB(1);
        }
        return $config;
    }

    /**
     * Returns the configuration with sensitive fields already decrypted,
     * ready for internal use (must never be exposed directly to the browser).
     */
    public static function getConfig(): array
    {
        $fields  = self::getInstance()->fields;
        $glpikey = new GLPIKey();

        foreach (self::ENCRYPTED_FIELDS as $field) {
            if (!empty($fields[$field])) {
                $fields[$field] = $glpikey->decrypt($fields[$field]);
            }
        }

        return $fields;
    }

    /**
     * Temporarily switches GLPI's active gettext language for the rest of
     * this request only — used by the public dashboard endpoints so ticket
     * status/priority/solution labels match the language the Chatwoot panel
     * resolved (Config::getAccountLocale()), without touching any real
     * user's session. There is no session to touch in the first place in
     * this unauthenticated context ($_SESSION here is a fresh, throwaway one
     * tied only to this one request, not any logged-in GLPI user's actual
     * session), so this can't leak into or affect anyone's normal GLPI usage.
     */
    public static function applyRequestLanguage(string $lang): void
    {
        $map = [
            'en'    => 'en_GB',
            'pt_BR' => 'pt_BR',
        ];
        $glpi_lang = $map[$lang] ?? null;
        if ($glpi_lang === null) {
            return;
        }

        try {
            if (class_exists(\Session::class) && method_exists(\Session::class, 'loadLanguage')) {
                \Session::loadLanguage($glpi_lang);
            }
        } catch (\Throwable $e) {
            // Best effort — if this fails for any reason (missing intl
            // extension, unexpected environment, etc.), labels just stay in
            // GLPI's default system language, same as before this existed.
            self::logError('Switching the request language failed', $e);
        }
    }

    /**
     * Validates a Chatwoot base URL before it's ever handed to curl — the
     * same check `ajax/test.php` already applied on "Test connection", now
     * also enforced here so every caller (the config save, the hourly cron,
     * and the test button) is covered, not just one of them (MEDIUM 4).
     */
    public static function isValidBaseUrl(string $base_url): bool
    {
        return $base_url !== ''
            && preg_match('#^https?://#i', $base_url) === 1
            && filter_var($base_url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Baseline hardening shared by every curl call this plugin makes:
     * restricts both the initial request and any redirect to http(s) (no
     * file://, no gopher://, …) and makes TLS verification explicit rather
     * than relying on curl's compiled-in default.
     */
    private static function curlSecurityOptions(): array
    {
        return [
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
    }

    /**
     * Fetches the Inbox data directly from the Chatwoot API (website_token,
     * hmac_token, and the official embed script), so the user doesn't need to
     * copy those values manually, and the widget stays aligned with whatever
     * Chatwoot itself recommends — even if the format of that script changes
     * in the future (bubble, text box, new options, etc.).
     * Uses the same endpoint documented by Chatwoot:
     * GET /api/v1/accounts/{account_id}/inboxes/{inbox_id}.
     *
     * @return array{ok: bool, website_token?: string, hmac_token?: string, widget_script?: string, name?: string, error?: string}
     */
    public static function fetchInboxDetails(string $base_url, string $api_key, string $account_id, string $inbox_id): array
    {
        $base_url = rtrim($base_url, '/');

        if (!self::isValidBaseUrl($base_url)) {
            return ['ok' => false, 'error' => __('Invalid Chatwoot URL. Use the format https://your-chatwoot.com', 'chatwoot')];
        }

        $url = sprintf(
            '%s/api/v1/accounts/%s/inboxes/%s',
            $base_url,
            rawurlencode($account_id),
            rawurlencode($inbox_id)
        );

        $ch = curl_init($url);
        curl_setopt_array($ch, self::curlSecurityOptions() + [
            CURLOPT_RETURNTRANSFER => true,
            // Never follow redirects on a request carrying the API Access
            // Token header — curl replays custom headers across redirects,
            // including to a different host, which would hand the token to
            // whoever controls the redirect target (MEDIUM 4 of the review).
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPGET        => true,
            CURLOPT_HTTPHEADER     => ['api_access_token: ' . $api_key, 'Content-Type: application/json'],
            CURLOPT_USERAGENT      => 'GLPI-Chatwoot-Plugin/' . PLUGIN_CHATWOOT_VERSION,
        ]);
        $body       = curl_exec($ch);
        $http_code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);

        if ($curl_error !== '') {
            return ['ok' => false, 'error' => sprintf(__('Could not connect: %s', 'chatwoot'), $curl_error)];
        }

        if ($http_code === 401) {
            return ['ok' => false, 'error' => __('API Access Token rejected by Chatwoot.', 'chatwoot')];
        }

        if ($http_code === 404) {
            return ['ok' => false, 'error' => __('Account ID or Inbox ID not found.', 'chatwoot')];
        }

        if ($http_code !== 200) {
            return ['ok' => false, 'error' => sprintf(__('The Chatwoot API responded with HTTP code %d.', 'chatwoot'), $http_code)];
        }

        $data = json_decode((string) $body, true);
        if (!is_array($data) || empty($data['website_token'])) {
            return ['ok' => false, 'error' => __('The API response did not include a Website Token for this Inbox.', 'chatwoot')];
        }

        return [
            'ok'            => true,
            'website_token' => (string) $data['website_token'],
            'hmac_token'    => (string) ($data['hmac_token'] ?? ''),
            // Previously stored the remote web_widget_script verbatim and
            // executed it on every authenticated GLPI page (MEDIUM 5 of the
            // 1.0.0 security review: a compromised or redirect-hijacked
            // Chatwoot instance could return arbitrary JavaScript that would
            // run on GLPI's own origin). chatwoot.js.php now always uses the
            // fixed, documented SDK loader instead, so nothing from the API
            // response is ever persisted or echoed as code again.
            'widget_script' => '',
            'name'          => (string) ($data['name'] ?? ''),
        ];
    }

    /**
     * Syncs additional_attributes (city/country/country_code/company_name)
     * of a contact via the REST API — works around a known widget SDK bug,
     * where these fields sent via setUser() sometimes don't persist on the
     * contact record (chatwoot/chatwoot#7822). Looks up the contact by the
     * exact identifier and PATCHes the additional attributes.
     *
     * Doesn't fail the widget loading on error: it's just a "best effort"
     * extra, since setUser() alone already normally covers name/email/phone
     * /identity.
     */
    public static function syncContactAttributes(array $config, string $identifier, array $additional_attributes): bool
    {
        $base_url   = rtrim((string) ($config['base_url'] ?? ''), '/');
        $api_key    = (string) ($config['api_key'] ?? '');
        $account_id = (string) ($config['account_id'] ?? '');

        if ($base_url === '' || $api_key === '' || $account_id === '' || empty($additional_attributes)) {
            return false;
        }

        $contact_id = self::findContactIdByIdentifier($base_url, $api_key, $account_id, $identifier);
        if ($contact_id === null) {
            // The contact doesn't exist in Chatwoot yet at this point (the SDK
            // creates it in the identify call itself) — not an error, just
            // nothing to update yet.
            return false;
        }

        $ch = curl_init($base_url . '/api/v1/accounts/' . rawurlencode($account_id) . '/contacts/' . $contact_id);
        curl_setopt_array($ch, self::curlSecurityOptions() + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => 'PATCH',
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_HTTPHEADER     => ['api_access_token: ' . $api_key, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode(['additional_attributes' => $additional_attributes], JSON_UNESCAPED_UNICODE),
        ]);
        curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $http_code >= 200 && $http_code < 300;
    }

    private static function findContactIdByIdentifier(string $base_url, string $api_key, string $account_id, string $identifier): ?int
    {
        $ch = curl_init($base_url . '/api/v1/accounts/' . rawurlencode($account_id) . '/contacts/filter');
        curl_setopt_array($ch, self::curlSecurityOptions() + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_HTTPHEADER     => ['api_access_token: ' . $api_key, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode([
                'payload' => [[
                    'attribute_key'   => 'identifier',
                    'filter_operator' => 'equal_to',
                    'values'          => [$identifier],
                    'query_operator'  => null,
                ]],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $body      = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($http_code !== 200) {
            return null;
        }

        $data = json_decode((string) $body, true);
        $id   = $data['payload'][0]['id'] ?? null;

        return $id !== null ? (int) $id : null;
    }

    /**
     * Fetches the Chatwoot account's own configured language via
     * GET /api/v1/accounts/{account_id}, which returns a "locale" field
     * directly on the account object — confirmed against a real response
     * (e.g. {"locale": "en", "id": 2, "name": "...", ...}). This is
     * account-wide (shared by everyone in the account), not a specific
     * agent's own preference — there's no reliable, documented way to read a
     * single agent's individual language from inside the Dashboard App panel,
     * so the account default is the best available proxy for "the language
     * configured in Chatwoot".
     *
     * @return string|null 'en' or 'pt_BR', or null if not determinable
     */
    public static function getAccountLocale(array $config): ?string
    {
        $base_url   = rtrim((string) ($config['base_url'] ?? ''), '/');
        $api_key    = (string) ($config['api_key'] ?? '');
        $account_id = (string) ($config['account_id'] ?? '');

        if ($base_url === '' || $api_key === '' || $account_id === '') {
            return null;
        }

        $ch = curl_init($base_url . '/api/v1/accounts/' . rawurlencode($account_id));
        curl_setopt_array($ch, self::curlSecurityOptions() + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_HTTPHEADER     => ['api_access_token: ' . $api_key],
        ]);
        $body      = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($http_code !== 200) {
            return null;
        }

        $data = json_decode((string) $body, true);
        // Some responses come back as a bare object, others (confirmed by a
        // real test) as an array with a single item — handles both shapes.
        if (is_array($data) && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }

        $raw = is_array($data) ? ($data['locale'] ?? null) : null;
        if (!$raw) {
            return null;
        }

        return stripos((string) $raw, 'pt') === 0 ? 'pt_BR' : 'en';
    }

    /**
     * Generates a random integration token (used to protect the Dashboard
     * App's public panel — see public/dashboard_app.php). Only generated
     * once; subsequent calls reuse the token already saved.
     */
    public static function ensureDashboardAppToken(array $config): string
    {
        $token = (string) ($config['dashboard_app_token'] ?? '');
        if ($token !== '') {
            return $token;
        }

        $token = bin2hex(random_bytes(32));
        $item  = self::getInstance();
        $item->update(['id' => 1, 'dashboard_app_token' => $token]);

        return $token;
    }

    /**
     * Forces a brand new integration token regardless of whether one already
     * exists — the "regenerate token" control the 1.0.0 review found
     * missing (MEDIUM 3): ensureDashboardAppToken() alone could never revoke
     * a leaked token because it always keeps the existing value.
     */
    public static function rotateDashboardAppToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $item  = self::getInstance();
        $item->update(['id' => 1, 'dashboard_app_token' => $token]);

        return $token;
    }

    /**
     * Creates (or updates, if it already exists) the "GLPI" Dashboard App in
     * Chatwoot, pointing to this plugin's public panel. Called automatically
     * when the configuration is saved, so it doesn't need to be set up
     * manually under Integrations > Dashboard Apps in Chatwoot.
     */
    public static function registerDashboardApp(array $config, string $panel_url): array
    {
        $base_url   = rtrim((string) ($config['base_url'] ?? ''), '/');
        $api_key    = (string) ($config['api_key'] ?? '');
        $account_id = (string) ($config['account_id'] ?? '');

        if ($base_url === '' || $api_key === '' || $account_id === '') {
            return ['ok' => false, 'error' => __('Incomplete configuration.', 'chatwoot')];
        }

        $payload = [
            'dashboard_app' => [
                'title'   => 'GLPI',
                'content' => [
                    ['type' => 'frame', 'url' => $panel_url],
                ],
            ],
        ];

        $existing_id = !empty($config['dashboard_app_id']) ? (int) $config['dashboard_app_id'] : null;

        // If there's already a saved ID, try to update first (PATCH). If it
        // no longer exists on the Chatwoot side (was manually deleted there),
        // create it again.
        if ($existing_id !== null) {
            $result = self::callDashboardAppApi('PATCH', $base_url, $api_key, $account_id, $existing_id, $payload);
            if ($result['ok']) {
                return ['ok' => true, 'id' => $existing_id];
            }
        }

        $result = self::callDashboardAppApi('POST', $base_url, $api_key, $account_id, null, $payload);
        if (!$result['ok']) {
            return $result;
        }

        return ['ok' => true, 'id' => $result['id']];
    }

    private static function callDashboardAppApi(string $method, string $base_url, string $api_key, string $account_id, ?int $id, array $payload): array
    {
        $url = $base_url . '/api/v1/accounts/' . rawurlencode($account_id) . '/dashboard_apps';
        if ($id !== null) {
            $url .= '/' . $id;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, self::curlSecurityOptions() + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['api_access_token: ' . $api_key, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);
        $body      = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error     = curl_error($ch);
        curl_close($ch);

        if ($error !== '') {
            return ['ok' => false, 'error' => $error];
        }
        if ($http_code < 200 || $http_code >= 300) {
            return ['ok' => false, 'error' => sprintf(__('HTTP %d while registering the Dashboard App.', 'chatwoot'), $http_code)];
        }

        $data = json_decode((string) $body, true);
        return ['ok' => true, 'id' => (int) ($data['id'] ?? $id)];
    }

    /**
     * Dashboard App panel: validates the integration token against the one
     * saved in the configuration.
     */
    public static function isValidDashboardAppToken(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        $config = self::getConfig();
        $saved  = (string) ($config['dashboard_app_token'] ?? '');
        return $saved !== '' && hash_equals($saved, $token);
    }

    /**
     * Seconds a per-document link stays valid. Long enough for an agent to
     * read a ticket and click its attachments; short enough that a link
     * copied out of an access log is useless soon after.
     */
    public const DOCUMENT_LINK_TTL = 600;

    /**
     * A link to ONE document, bound to the user, the ticket and the document
     * (GLPIKey authenticated encryption — unforgeable and tamper-proof), the
     * same pattern as an S3 pre-signed URL. Unlike the instance-wide
     * integration token or the capability, leaking it exposes at most that
     * single file for a few minutes, so it can live in a URL: the panel then
     * uses plain <img src>/<a target="_blank"> links, and the file is opened
     * top-level with the server's own Content-Disposition/nosniff headers.
     * Relative to the panel page, so it works wherever GLPI is installed.
     */
    public static function mintDocumentLink(int $user_id, int $ticket_id, int $doc_id): string
    {
        $payload = json_encode([
            'typ' => self::TOKEN_TYPE_DOCUMENT_LINK,
            'uid' => $user_id,
            'tid' => $ticket_id,
            'did' => $doc_id,
            'exp' => time() + self::DOCUMENT_LINK_TTL,
        ]);

        return 'dashboard_document.php?d=' . rawurlencode((new GLPIKey())->encrypt((string) $payload));
    }

    /**
     * @return array{uid:int, tid:int, did:int}|null
     */
    public static function verifyDocumentLink(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        try {
            $decrypted = (new GLPIKey())->decrypt($token);
        } catch (\Throwable $e) {
            // Not logged on purpose: an invalid or forged token is expected
            // input on a public endpoint, and logging it would let anyone
            // flood the log.
            return null;
        }
        $payload = json_decode((string) $decrypted, true);
        if (
            !is_array($payload)
            || ($payload['typ'] ?? null) !== self::TOKEN_TYPE_DOCUMENT_LINK
            || empty($payload['uid']) || empty($payload['tid']) || empty($payload['did']) || empty($payload['exp'])
            || (int) $payload['exp'] < time()
        ) {
            return null;
        }

        return ['uid' => (int) $payload['uid'], 'tid' => (int) $payload['tid'], 'did' => (int) $payload['did']];
    }

    /**
     * Mints a short-lived capability for a resolved GLPI user — replaces
     * passing a raw `identifier`/`phone` to the ticket-data endpoints (see
     * dashboard_identify.php). Authenticated encryption (GLPIKey, the same
     * primitive already used by avatar.php) gives both confidentiality and
     * integrity in one step, so the payload can't be tampered with to swap
     * the bound user id, and it can't be read without the server's key.
     *
     * Also carries the Chatwoot conversation it was minted for (`cid`): a
     * capability only ever comes out of a real conversation, resolved
     * server-side through the Chatwoot API (see resolveConversationUser()).
     *
     * A single base64 layer: GLPIKey::encrypt() already returns base64, so —
     * unlike the pre-1.0.1 avatar token — nothing wraps it again.
     */
    public static function mintCapability(int $user_id, int $conversation_id = 0): string
    {
        $payload = json_encode([
            'typ' => self::TOKEN_TYPE_CAPABILITY,
            'uid' => $user_id,
            'cid' => $conversation_id,
            'exp' => time() + self::CAPABILITY_TTL,
        ], JSON_UNESCAPED_SLASHES);
        $glpikey = new GLPIKey();
        return rawurlencode($glpikey->encrypt($payload));
    }

    /**
     * Verifies a capability minted above and returns the still-resolvable
     * user it was bound to (re-checked for is_active/is_deleted at
     * verification time, not just at mint time) — or null if the capability
     * is malformed, expired, tampered with, or no longer valid.
     *
     * @return array{id:int, name:string, realname:string, firstname:string}|null
     */
    public static function verifyCapability(string $capability): ?array
    {
        global $DB;

        if ($capability === '' || !$DB->tableExists('glpi_users')) {
            return null;
        }

        $glpikey = new GLPIKey();

        try {
            $decrypted = $glpikey->decrypt(rawurldecode($capability));
        } catch (\Throwable $e) {
            // Not logged on purpose: an invalid or forged token is expected
            // input on a public endpoint, and logging it would let anyone
            // flood the log.
            return null;
        }

        $payload = json_decode((string) $decrypted, true);
        if (
            !is_array($payload)
            || ($payload['typ'] ?? null) !== self::TOKEN_TYPE_CAPABILITY
            || empty($payload['uid']) || empty($payload['exp'])
        ) {
            return null;
        }
        if ((int) $payload['exp'] < time()) {
            return null;
        }

        $rows = iterator_to_array($DB->request([
            'SELECT' => ['id', 'name', 'realname', 'firstname'],
            'FROM'   => 'glpi_users',
            'WHERE'  => array_merge(['id' => (int) $payload['uid']], self::activeUserWhere('User')),
            'LIMIT'  => 1,
        ]));
        $user = reset($rows);

        return $user ?: null;
    }

    /**
     * Throttle + audit trail for identity resolution (dashboard_identify.php).
     * Returns false (caller should reject the request with 429) when the
     * given IP has made too many calls in the recent window — a cheap
     * mitigation against identifier/phone enumeration and against the full
     * table scan in findUserIdByPhone() being hammered. Deliberately NOT
     * applied to the ticket/detail/document endpoints: those already require
     * a capability bound to one user, so they can't enumerate anyone, and
     * a single ticket view can legitimately fire a dozen image requests.
     */
    public static function checkAndLogAccess(string $context, string $ip, bool $matched = false): bool
    {
        global $DB;

        $table = 'glpi_plugin_chatwoot_access_log';
        if (!$DB->tableExists($table)) {
            return true;
        }

        $ip = substr($ip, 0, 45);

        $count = 0;
        foreach ($DB->request([
            'COUNT'  => 'c',
            'FROM'   => $table,
            'WHERE'  => [
                'ip'         => $ip,
                'created_at' => ['>', date('Y-m-d H:i:s', time() - self::ACCESS_LOG_WINDOW_SECONDS)],
            ],
        ]) as $row) {
            $count = (int) $row['c'];
        }

        $allowed = $count < self::ACCESS_LOG_MAX_PER_WINDOW;

        $DB->insert($table, [
            'created_at' => date('Y-m-d H:i:s'),
            'ip'         => $ip,
            'context'    => substr($context, 0, 32),
            'matched'    => $matched ? 1 : 0,
        ]);

        // ~1% chance per call: opportunistic cleanup, no cron needed for a
        // table that only ever holds a short rolling window of rows.
        if (random_int(1, 100) === 1) {
            self::pruneAccessLog();
        }

        return $allowed;
    }

    private static function pruneAccessLog(): void
    {
        global $DB;

        $table = 'glpi_plugin_chatwoot_access_log';
        if (!$DB->tableExists($table)) {
            return;
        }

        $DB->delete($table, ['created_at' => ['<', date('Y-m-d H:i:s', time() - DAY_TIMESTAMP)]]);
    }

    /**
     * Real client IP, as GLPI itself resolves it: forwarded headers are only
     * honoured when the request comes from a proxy listed in
     * GLPI_TRUSTED_REVERSE_PROXIES, so a client can't spoof its address to
     * dodge the rate limit. Without trusted proxies this is REMOTE_ADDR.
     */
    public static function clientIp(): string
    {
        $ip = null;
        try {
            $ip = IPUtilities::getClientIP();
        } catch (\Throwable) {
            // No kernel/main request (e.g. CLI): fall back below.
        }

        return (string) ($ip ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    /**
     * Looks up the GLPI user by identifier (username) and returns the
     * tickets where they are the requester, most recent first. Used by the
     * Dashboard App panel — each returned ticket already comes with a direct
     * link to open it in GLPI.
     * Accepts search by title/number and a status filter — every call
     * queries the database directly, so it isn't limited to what was loaded
     * initially (the panel sends a fresh request on every search/filter).
     *
     * @return array{user_found: bool, user_name?: string, tickets: array<int, array>}
     */
    public static function getTicketsForUser(int $user_id, string $search = '', int $status = 0, int $limit = 50): array
    {
        global $DB;

        $rows = iterator_to_array($DB->request([
            'SELECT' => ['id', 'name', 'realname', 'firstname'],
            'FROM'   => 'glpi_users',
            'WHERE'  => array_merge(['id' => $user_id], self::activeUserWhere('User')),
            'LIMIT'  => 1,
        ]));
        $user = reset($rows);
        if (!$user) {
            return ['user_found' => false, 'tickets' => []];
        }

        $user_name = trim((string) $user['firstname'] . ' ' . (string) $user['realname']) ?: (string) $user['name'];

        $where = [
            'glpi_tickets_users.users_id' => (int) $user['id'],
            'glpi_tickets_users.type'     => 1, // 1 = CommonITILActor::REQUESTER
            'glpi_tickets.is_deleted'     => 0,
        ];

        $allowed_entities = self::allowedEntityIds();
        if ($allowed_entities !== null) {
            // Restriction enabled: empty list fails closed (no entities
            // allowed), rather than silently behaving as "unrestricted".
            $where['glpi_tickets.entities_id'] = empty($allowed_entities) ? ['-1'] : $allowed_entities;
        }

        if ($status > 0) {
            $where['glpi_tickets.status'] = $status;
        }

        $search = trim($search);
        if ($search !== '') {
            $or = [['glpi_tickets.name' => ['LIKE', '%' . $search . '%']]];
            if (ctype_digit($search)) {
                $or[] = ['glpi_tickets.id' => (int) $search];
            }
            $where[] = ['OR' => $or];
        }

        $tickets = [];
        if ($DB->tableExists('glpi_tickets_users') && $DB->tableExists('glpi_tickets')) {
            $criteria = [
                'SELECT' => [
                    'glpi_tickets.id',
                    'glpi_tickets.name',
                    'glpi_tickets.status',
                    'glpi_tickets.date',
                    'glpi_tickets.date_mod',
                    'glpi_tickets.time_to_resolve',
                    'glpi_tickets.solvedate',
                    'glpi_tickets.closedate',
                ],
                'FROM'      => 'glpi_tickets_users',
                'INNER JOIN' => [
                    'glpi_tickets' => [
                        'FKEY' => ['glpi_tickets_users' => 'tickets_id', 'glpi_tickets' => 'id'],
                    ],
                ],
                'WHERE'  => $where,
                'ORDER'  => 'glpi_tickets.date_mod DESC',
                'LIMIT'  => $limit,
            ];

            $has_locations = $DB->tableExists('glpi_locations') && $DB->fieldExists('glpi_tickets', 'locations_id');
            if ($has_locations) {
                $criteria['SELECT'][] = 'glpi_locations.name AS location_name';
                $criteria['LEFT JOIN'] = [
                    'glpi_locations' => ['FKEY' => ['glpi_tickets' => 'locations_id', 'glpi_locations' => 'id']],
                ];
            }

            foreach ($DB->request($criteria) as $row) {
                $sla = self::computeSlaProgress($row);
                $tickets[(int) $row['id']] = [
                    'id'          => (int) $row['id'],
                    'title'       => (string) $row['name'],
                    'status'      => self::ticketStatusLabel((int) $row['status']),
                    'status_id'   => (int) $row['status'],
                    'date'        => (string) $row['date'],
                    'date_mod'    => (string) $row['date_mod'],
                    'location'    => $has_locations ? (string) ($row['location_name'] ?? '') : '',
                    'technician'  => '',
                    'sla_percent' => $sla['percent'],
                    'sla_color'   => $sla['color'],
                    'url'         => '/front/ticket.form.php?id=' . (int) $row['id'],
                ];
            }

            self::attachTechnicians($tickets);
        }

        return ['user_found' => true, 'user_name' => $user_name, 'tickets' => array_values($tickets)];
    }

    /**
     * Looks up the GLPI user by identifier (username) and, if not found,
     * tries again by phone — useful for old conversations or contacts where
     * the identifier didn't match for some reason, but the phone number is
     * the same one registered in GLPI.
     *
     * @return array{id: int, name: string, realname: string, firstname: string}|null
     */
    private static function resolveUser(string $identifier, string $phone = ''): ?array
    {
        global $DB;

        if (!$DB->tableExists('glpi_users')) {
            return null;
        }

        // Only active, non-deleted accounts are resolvable through this
        // unauthenticated surface — mirrors activeUserWhere() below. A
        // disabled or soft-deleted account shouldn't still be queryable for
        // its ticket history just because its username/phone is known.
        $active_where = self::activeUserWhere('User');

        if ($identifier !== '') {
            $rows = iterator_to_array($DB->request([
                'SELECT' => ['id', 'name', 'realname', 'firstname'],
                'FROM'   => 'glpi_users',
                'WHERE'  => array_merge(['name' => $identifier], $active_where),
                'LIMIT'  => 1,
            ]));
            $user = reset($rows);
            if ($user) {
                return $user;
            }
        }

        if ($phone !== '') {
            $user_id = self::findUserIdByPhone($phone);
            if ($user_id !== null) {
                $rows = iterator_to_array($DB->request([
                    'SELECT' => ['id', 'name', 'realname', 'firstname'],
                    'FROM'   => 'glpi_users',
                    'WHERE'  => array_merge(['id' => $user_id], $active_where),
                    'LIMIT'  => 1,
                ]));
                $user = reset($rows);
                if ($user) {
                    return $user;
                }
            }
        }

        return null;
    }

    /**
     * Resolves the GLPI user behind a Chatwoot conversation — the only way
     * the panel can obtain a capability (HIGH 1 of the 1.0.0 security review).
     *
     * The browser only says WHICH conversation is open; WHO the contact is
     * comes from the Chatwoot API itself (GET /conversations/{id}, using the
     * configured API Access Token), never from values the browser sends. The
     * lookup is then exactly the one the panel always did: the contact's
     * `identifier` (the GLPI login, set by this plugin's widget through
     * setUser()) first, then its phone number (WhatsApp and other channels
     * where the contact has no identifier) against GLPI's three phone fields.
     *
     * @return array{ok: bool, user?: array|null, error?: string}
     */
    public static function resolveConversationUser(int $conversation_id): array
    {
        $contact = self::fetchConversationContact($conversation_id);
        if (!$contact['ok']) {
            return $contact;
        }

        // Only conversations from the inboxes the administrator enabled for
        // the panel: a leaked panel token can't reach every inbox of the
        // account (1.0.1 re-review of HIGH 1). Fails closed when none is set.
        if (!self::isPanelInboxAllowed($contact['inbox_id'])) {
            return ['ok' => false, 'error' => 'inbox_not_allowed'];
        }

        return [
            'ok'   => true,
            'user' => self::resolveUser($contact['identifier'], $contact['phone']),
        ];
    }

    /**
     * @return array{ok: bool, identifier?: string, phone?: string, inbox_id?: int, error?: string}
     */
    private static function fetchConversationContact(int $conversation_id): array
    {
        $config     = self::getConfig();
        $base_url   = rtrim((string) ($config['base_url'] ?? ''), '/');
        $api_key    = (string) ($config['api_key'] ?? '');
        $account_id = (string) ($config['account_id'] ?? '');

        if ($conversation_id <= 0) {
            return ['ok' => false, 'error' => 'invalid_conversation'];
        }
        if (!self::isValidBaseUrl($base_url) || $api_key === '' || $account_id === '') {
            return ['ok' => false, 'error' => 'not_configured'];
        }

        $ch = curl_init($base_url . '/api/v1/accounts/' . rawurlencode($account_id) . '/conversations/' . $conversation_id);
        curl_setopt_array($ch, self::curlSecurityOptions() + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_HTTPHEADER     => ['api_access_token: ' . $api_key, 'Accept: application/json'],
        ]);
        $body      = curl_exec($ch);
        $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err  = curl_error($ch);
        curl_close($ch);

        if ($http_code === 404) {
            // Not in this account, or not visible to the API token's agent.
            return ['ok' => false, 'error' => 'conversation_not_found'];
        }
        if ($http_code !== 200) {
            self::logError(
                'Chatwoot API: fetching conversation ' . $conversation_id . ' failed',
                $curl_err !== '' ? $curl_err : 'HTTP ' . $http_code
            );
            return ['ok' => false, 'error' => 'chatwoot_unreachable'];
        }

        $data = json_decode((string) $body, true);
        if (!is_array($data)) {
            self::logError('Chatwoot API: unexpected conversation response', 'not JSON');
            return ['ok' => false, 'error' => 'chatwoot_unreachable'];
        }

        return ['ok' => true, 'inbox_id' => (int) ($data['inbox_id'] ?? 0)] + self::extractConversationContact($data);
    }

    /**
     * Inbox ids whose conversations the "GLPI" panel may serve
     * (`panel_inbox_ids`, comma-separated). Empty = none (fail closed).
     *
     * @return int[]
     */
    public static function panelInboxIds(?array $config = null): array
    {
        $config = $config ?? self::getConfig();
        $ids    = array_map('intval', explode(',', (string) ($config['panel_inbox_ids'] ?? '')));
        return array_values(array_unique(array_filter($ids, static fn (int $id) => $id > 0)));
    }

    public static function isPanelInboxAllowed(int $inbox_id): bool
    {
        return $inbox_id > 0 && in_array($inbox_id, self::panelInboxIds(), true);
    }

    /**
     * Normalizes the inbox ids submitted by the configuration form (checkbox
     * list, or the comma-separated fallback field) into the stored format.
     */
    public static function normalizePanelInboxIds(array $ids): string
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id) => $id > 0)));
        sort($ids);
        return implode(',', $ids);
    }

    /**
     * Inboxes of the configured Chatwoot account, for the configuration
     * screen's "panel inboxes" checklist (GET /api/v1/accounts/{id}/inboxes).
     *
     * @return array{ok: bool, inboxes?: array<int, array{id:int, name:string, channel:string}>, error?: string}
     */
    public static function fetchAccountInboxes(): array
    {
        $config     = self::getConfig();
        $base_url   = rtrim((string) ($config['base_url'] ?? ''), '/');
        $api_key    = (string) ($config['api_key'] ?? '');
        $account_id = (string) ($config['account_id'] ?? '');

        if (!self::isValidBaseUrl($base_url) || $api_key === '' || $account_id === '') {
            return ['ok' => false, 'error' => 'not_configured'];
        }

        $ch = curl_init($base_url . '/api/v1/accounts/' . rawurlencode($account_id) . '/inboxes');
        curl_setopt_array($ch, self::curlSecurityOptions() + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_HTTPHEADER     => ['api_access_token: ' . $api_key, 'Accept: application/json'],
        ]);
        $body      = curl_exec($ch);
        $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($http_code !== 200) {
            return ['ok' => false, 'error' => 'HTTP ' . $http_code];
        }

        $data = json_decode((string) $body, true);
        return ['ok' => true, 'inboxes' => self::extractInboxes(is_array($data) ? $data : [])];
    }

    /**
     * @return array<int, array{id:int, name:string, channel:string}>
     */
    public static function extractInboxes(array $response): array
    {
        $inboxes = [];
        foreach ((array) ($response['payload'] ?? []) as $inbox) {
            $id = (int) ($inbox['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $inboxes[] = [
                'id'      => $id,
                'name'    => trim((string) ($inbox['name'] ?? '')) ?: ('#' . $id),
                // "Channel::Whatsapp" -> "Whatsapp", "Channel::WebWidget" -> "WebWidget"
                'channel' => preg_replace('/^Channel::/', '', (string) ($inbox['channel_type'] ?? '')),
            ];
        }
        usort($inboxes, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        return $inboxes;
    }

    /**
     * Pulls the contact's identifier and phone out of a Chatwoot conversation
     * payload: `meta.sender` is the conversation's contact (`contact` is
     * accepted too, for payload variants).
     *
     * @return array{identifier: string, phone: string}
     */
    public static function extractConversationContact(array $conversation): array
    {
        $sender = $conversation['meta']['sender'] ?? $conversation['contact'] ?? [];
        if (!is_array($sender)) {
            $sender = [];
        }

        return [
            'identifier' => trim((string) ($sender['identifier'] ?? '')),
            'phone'      => trim((string) ($sender['phone_number'] ?? '')),
        ];
    }

    /**
     * Entities the Dashboard App panel is allowed to surface tickets for,
     * when the administrator enabled "Restrict to entities" — reuses the
     * same Profile/Group/User targets table with itemtype 'Entity', so no
     * extra table is needed. Empty list while the restriction is enabled
     * means "nothing" (fail closed), not "everything".
     *
     * @return int[]|null null = no restriction configured (any entity allowed)
     */
    private static function allowedEntityIds(): ?array
    {
        $config = self::getConfig();
        if (empty($config['restrict_entities'])) {
            return null;
        }

        $selected = self::getTargets()['Entity'] ?? [];

        // Same convention as GLPI's own recursive entity rights: selecting an
        // entity also covers every sub-entity below it.
        $allowed = [];
        foreach ($selected as $entity_id) {
            $allowed[] = (int) $entity_id;
            if (class_exists('\\DbUtils') && method_exists('\\DbUtils', 'getSonsOf')) {
                foreach ((new \DbUtils())->getSonsOf('glpi_entities', (int) $entity_id) as $son_id) {
                    $allowed[] = (int) $son_id;
                }
            }
        }

        return array_values(array_unique($allowed));
    }

    /**
     * Whether internal/private follow-ups are exposed through the Dashboard
     * App panel — an explicit administrator opt-in, disabled by default
     * (HIGH 1 of the 1.0.0 security review: these were always returned
     * unconditionally).
     */
    public static function showPrivateFollowups(): bool
    {
        return !empty(self::getConfig()['show_private_followups']);
    }

    /**
     * Looks up a user by phone, checking the three fields GLPI has (Phone,
     * Mobile phone, Phone 2), comparing only the digits on both sides — GLPI
     * usually stores it formatted ("55 11 9411-9832"), and Chatwoot sends it
     * in E.164 format ("+5511941198320"). They can't be compared directly:
     * both are normalized by removing everything that isn't a digit.
     *
     * Since formatting can break a LIKE search in the middle of the digits
     * (the dash in "9411-9832" splits the sequence), this can't be safely
     * filtered directly in SQL — we compare user by user in PHP. For
     * installations with tens of thousands of users this can get slow; in
     * that case this function should be revisited before using it in production.
     */
    private static function findUserIdByPhone(string $raw_phone): ?int
    {
        global $DB;

        $digits = preg_replace('/\D+/', '', $raw_phone);
        if ($digits === '' || !$DB->tableExists('glpi_users')) {
            return null;
        }

        $has_mobile = $DB->fieldExists('glpi_users', 'mobile');
        $has_phone  = $DB->fieldExists('glpi_users', 'phone');
        $has_phone2 = $DB->fieldExists('glpi_users', 'phone2');
        if (!$has_mobile && !$has_phone && !$has_phone2) {
            return null;
        }

        $select = ['id'];
        $or     = [];
        if ($has_mobile) {
            $select[] = 'mobile';
            $or[] = ['glpi_users.mobile' => ['<>', '']];
        }
        if ($has_phone) {
            $select[] = 'phone';
            $or[] = ['glpi_users.phone' => ['<>', '']];
        }
        if ($has_phone2) {
            $select[] = 'phone2';
            $or[] = ['glpi_users.phone2' => ['<>', '']];
        }

        foreach ($DB->request([
            'SELECT' => $select,
            'FROM'   => 'glpi_users',
            'WHERE'  => ['OR' => $or],
        ]) as $row) {
            foreach (['mobile', 'phone', 'phone2'] as $field) {
                if (empty($row[$field])) {
                    continue;
                }
                // Some records store more than one number in the same field
                // (e.g. "11 1234-5678 / 11 9876-5432") — split before
                // normalizing, otherwise the digits of both numbers end up
                // glued into a single sequence and never match by suffix.
                $parts = preg_split('/[\/;,]+|\bou\b/i', (string) $row[$field]) ?: [(string) $row[$field]];
                foreach ($parts as $part) {
                    $candidate = preg_replace('/\D+/', '', $part);
                    if ($candidate === '') {
                        continue;
                    }
                    $match = $candidate === $digits
                        || (strlen($candidate) >= 8 && str_ends_with($digits, $candidate))
                        || (strlen($digits) >= 8 && str_ends_with($candidate, $digits));
                    if ($match) {
                        return (int) $row['id'];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Approximation of the SLA progress that GLPI shows in the ticket
     * listing: uses the real deadline already computed by GLPI
     * (time_to_resolve, which already accounts for the calendar/holidays of
     * the applied SLA), so the deadline DATE is exact — only the color
     * thresholds (green/orange/red) are our own approximation, since there
     * is no public documentation confirming the exact values GLPI uses internally.
     *
     * @return array{percent: ?int, color: string} color: 'none'|'green'|'orange'|'red'
     */
    private static function computeSlaProgress(array $row): array
    {
        $status  = (int) $row['status'];
        $created = !empty($row['date']) ? strtotime((string) $row['date']) : false;
        $ttr     = !empty($row['time_to_resolve']) ? strtotime((string) $row['time_to_resolve']) : false;

        // 5 = Solved, 6 = Closed
        if (in_array($status, [5, 6], true)) {
            $resolved_at = !empty($row['solvedate'])
                ? strtotime((string) $row['solvedate'])
                : (!empty($row['closedate']) ? strtotime((string) $row['closedate']) : false);

            if ($ttr && $resolved_at) {
                return ['percent' => 100, 'color' => $resolved_at > $ttr ? 'red' : 'green'];
            }
            return ['percent' => 100, 'color' => 'green'];
        }

        // No SLA (time_to_resolve) set for this ticket.
        if (!$ttr || !$created || $ttr <= $created) {
            return ['percent' => null, 'color' => 'none'];
        }

        $now     = time();
        $elapsed = $now - $created;
        $total   = $ttr - $created;
        $percent = (int) round(max(0, min(100, $elapsed / $total * 100)));

        $color = 'green';
        if ($now > $ttr) {
            $color   = 'red';
            $percent = 100;
        } elseif ($percent >= 75) {
            $color = 'orange';
        }

        return ['percent' => $percent, 'color' => $color];
    }

    /**
     * Fetches the assigned technicians for several tickets at once (avoids
     * one query per ticket) and fills the 'technician' field of each item in
     * the array passed by reference.
     *
     * @param array<int, array> $tickets Indexed by ticket ID.
     */
    private static function attachTechnicians(array &$tickets): void
    {
        global $DB;

        $ticket_ids = array_keys($tickets);
        if (empty($ticket_ids) || !$DB->tableExists('glpi_users')) {
            return;
        }

        $names_by_ticket = [];
        foreach ($DB->request([
            'SELECT' => ['glpi_tickets_users.tickets_id', 'glpi_users.name', 'glpi_users.realname', 'glpi_users.firstname'],
            'FROM'   => 'glpi_tickets_users',
            'INNER JOIN' => [
                'glpi_users' => ['FKEY' => ['glpi_tickets_users' => 'users_id', 'glpi_users' => 'id']],
            ],
            'WHERE'  => [
                'glpi_tickets_users.tickets_id' => $ticket_ids,
                'glpi_tickets_users.type'       => 2, // 2 = CommonITILActor::ASSIGN
            ],
        ]) as $row) {
            $label = trim((string) $row['firstname'] . ' ' . (string) $row['realname']) ?: (string) $row['name'];
            $names_by_ticket[(int) $row['tickets_id']][] = $label;
        }

        foreach ($names_by_ticket as $ticket_id => $names) {
            if (isset($tickets[$ticket_id])) {
                $tickets[$ticket_id]['technician'] = implode(', ', array_unique($names));
            }
        }
    }

    /**
     * Full detail of a specific ticket — only returns data if the ticket
     * really belongs to the identified person as requester (same security
     * check as the listing, so this can't become a way to snoop on anyone's
     * tickets by guessing the number).
     */
    public static function getTicketDetailForUser(int $user_id, int $ticket_id): ?array
    {
        global $DB;

        if ($ticket_id <= 0 || $user_id <= 0 || (!$DB->tableExists('glpi_users'))) {
            return null;
        }

        $rows = iterator_to_array($DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_users',
            'WHERE'  => array_merge(['id' => $user_id], self::activeUserWhere('User')),
            'LIMIT'  => 1,
        ]));
        if (!reset($rows)) {
            return null;
        }

        $where = [
            'glpi_tickets_users.users_id' => $user_id,
            'glpi_tickets_users.type'     => 1, // requester
            'glpi_tickets.id'             => $ticket_id,
            'glpi_tickets.is_deleted'     => 0,
        ];
        $allowed_entities = self::allowedEntityIds();
        if ($allowed_entities !== null) {
            $where['glpi_tickets.entities_id'] = empty($allowed_entities) ? ['-1'] : $allowed_entities;
        }

        $criteria = [
            'SELECT' => [
                'glpi_tickets.id',
                'glpi_tickets.name',
                'glpi_tickets.status',
                'glpi_tickets.priority',
                'glpi_tickets.content',
                'glpi_tickets.date',
                'glpi_tickets.date_mod',
                'glpi_tickets.time_to_resolve',
                'glpi_tickets.solvedate',
                'glpi_tickets.closedate',
            ],
            'FROM'      => 'glpi_tickets_users',
            'INNER JOIN' => [
                'glpi_tickets' => ['FKEY' => ['glpi_tickets_users' => 'tickets_id', 'glpi_tickets' => 'id']],
            ],
            'WHERE'  => $where,
            'LIMIT'  => 1,
        ];

        $has_locations = $DB->tableExists('glpi_locations') && $DB->fieldExists('glpi_tickets', 'locations_id');
        if ($has_locations) {
            $criteria['SELECT'][] = 'glpi_locations.name AS location_name';
            $criteria['LEFT JOIN'] = [
                'glpi_locations' => ['FKEY' => ['glpi_tickets' => 'locations_id', 'glpi_locations' => 'id']],
            ];
        }

        $rows = iterator_to_array($DB->request($criteria));
        $row  = reset($rows);
        if (!$row) {
            return null;
        }

        $technician = '';
        foreach ($DB->request([
            'SELECT' => ['glpi_users.name', 'glpi_users.realname', 'glpi_users.firstname'],
            'FROM'   => 'glpi_tickets_users',
            'INNER JOIN' => [
                'glpi_users' => ['FKEY' => ['glpi_tickets_users' => 'users_id', 'glpi_users' => 'id']],
            ],
            'WHERE'  => ['glpi_tickets_users.tickets_id' => $ticket_id, 'glpi_tickets_users.type' => 2],
        ]) as $trow) {
            $label = trim((string) $trow['firstname'] . ' ' . (string) $trow['realname']) ?: (string) $trow['name'];
            $technician = $technician === '' ? $label : $technician . ', ' . $label;
        }

        // Ticket content in GLPI comes with HTML — before converting to
        // plain text, we keep the IDs of embedded images (captured from the
        // raw HTML), so they can be shown separately as thumbnails (served
        // by our own proxy, see streamTicketDocumentForUser()).
        $raw_content        = (string) ($row['content'] ?? '');
        $description_images = self::extractInlineImageIds($raw_content);
        $description        = trim(html_entity_decode(strip_tags($raw_content), ENT_QUOTES, 'UTF-8'));
        $sla                 = self::computeSlaProgress($row);

        $detail = [
            'id'          => (int) $row['id'],
            'title'       => (string) $row['name'],
            'status'      => self::ticketStatusLabel((int) $row['status']),
            'status_id'   => (int) $row['status'],
            'priority'    => self::ticketPriorityLabel((int) ($row['priority'] ?? 0)),
            'description' => $description,
            'description_images' => $description_images,
            'location'    => $has_locations ? (string) ($row['location_name'] ?? '') : '',
            'technician'  => $technician,
            'sla_percent' => $sla['percent'],
            'sla_color'   => $sla['color'],
            'date'        => (string) $row['date'],
            'date_mod'    => (string) $row['date_mod'],
            'url'         => '/front/ticket.form.php?id=' . (int) $row['id'],
            'timeline'    => self::getTicketTimeline($ticket_id, $user_id, self::showPrivateFollowups()),
        ];

        // Documents attached to the ticket itself AND to the follow-ups and
        // solution shown above — since GLPI 11 a file added while replying is
        // linked to the ITILFollowup, not to the Ticket. Built from the
        // timeline the panel actually shows, so a private follow-up hidden by
        // configuration never leaks its attachments either. Images already
        // shown as thumbnails are left out of the lists.
        $inline_ids = $description_images;
        foreach ($detail['timeline'] as $item) {
            foreach ((array) ($item['images'] ?? []) as $id) {
                $inline_ids[] = (int) $id;
            }
        }
        $all_attachments = self::getTicketAttachments($ticket_id, $detail['timeline'], $inline_ids);
        $by_item = [];
        foreach ($all_attachments as $attachment) {
            $by_item[$attachment['source']][] = $attachment;
        }
        foreach ($detail['timeline'] as &$item) {
            $item['attachments'] = array_map(
                static fn ($a) => ['id' => $a['id'], 'name' => $a['name'], 'size' => $a['size']],
                $by_item[$item['item_key']] ?? []
            );
            unset($item['item_key']);
        }
        unset($item);
        $detail['attachments'] = array_map(
            static fn ($a) => ['id' => $a['id'], 'name' => $a['name'], 'size' => $a['size']],
            $all_attachments
        );

        // One short-lived link per document shown in this view (embedded
        // images in the description and follow-ups, plus attachments), so
        // the panel can use plain <img src>/<a href> — see mintDocumentLink().
        $doc_ids = $detail['description_images'];
        foreach ($detail['timeline'] as $item) {
            foreach ((array) ($item['images'] ?? []) as $id) {
                $doc_ids[] = $id;
            }
        }
        foreach ($detail['attachments'] as $attachment) {
            $doc_ids[] = $attachment['id'] ?? 0;
        }
        $detail['doc_links'] = [];
        foreach (array_unique(array_map('intval', $doc_ids)) as $doc_id) {
            if ($doc_id > 0) {
                $detail['doc_links'][$doc_id] = self::mintDocumentLink($user_id, $ticket_id, $doc_id);
            }
        }

        return $detail;
    }

    /**
     * Looks for <img> tags in an HTML string and extracts the referenced
     * GLPI document IDs (pattern "document.send.php?docid=123", used by
     * GLPI's rich text editor for images pasted/embedded in the content).
     *
     * @return array<int, int>
     */
    private static function extractInlineImageIds(string $html): array
    {
        if ($html === '' || stripos($html, '<img') === false) {
            return [];
        }

        preg_match_all('/<img[^>]+src=["\']([^"\']+)["\']/i', $html, $matches);

        $ids = [];
        foreach ($matches[1] as $src) {
            if (preg_match('/docid=(\d+)/', $src, $m)) {
                $ids[] = (int) $m[1];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Builds the ticket timeline (follow-ups from both sides + solution), in
     * chronological order. Each item is marked whether it's from the
     * requester themselves (to style it like a conversation, matching the
     * rest of the panel). Private follow-ups (internal notes, not visible to
     * the requester in the GLPI portal) are only included when $show_private
     * is true — an explicit administrator opt-in (Config::showPrivateFollowups()),
     * since by default a Chatwoot agent should see the same thing the
     * requester would see in the GLPI portal, not internal technician notes.
     *
     * Each query is protected by a column check + try/catch: if a field name
     * doesn't match this installation's schema, that piece is simply left
     * out, instead of breaking the whole screen with a 500.
     *
     * @return array<int, array>
     */
    private static function getTicketTimeline(int $ticket_id, int $requester_id, bool $show_private = false): array
    {
        global $DB;

        $timeline = [];

        if ($DB->tableExists('glpi_itilfollowups')) {
            try {
                $select = ['glpi_itilfollowups.id', 'glpi_itilfollowups.content', 'glpi_itilfollowups.date_creation'];
                $has_private = $DB->fieldExists('glpi_itilfollowups', 'is_private');
                $has_users   = $DB->fieldExists('glpi_itilfollowups', 'users_id');
                $has_source  = $DB->fieldExists('glpi_itilfollowups', 'requesttypes_id') && $DB->tableExists('glpi_requesttypes');
                if ($has_private) {
                    $select[] = 'glpi_itilfollowups.is_private';
                }
                if ($has_users) {
                    $select[] = 'glpi_itilfollowups.users_id';
                }
                if ($has_source) {
                    $select[] = 'glpi_itilfollowups.requesttypes_id';
                }

                $criteria = [
                    'SELECT' => $select,
                    'FROM'   => 'glpi_itilfollowups',
                    'WHERE'  => ['glpi_itilfollowups.itemtype' => 'Ticket', 'glpi_itilfollowups.items_id' => $ticket_id],
                ];

                if ($has_users && $DB->tableExists('glpi_users')) {
                    $criteria['SELECT'] = array_merge($criteria['SELECT'], ['glpi_users.name', 'glpi_users.realname', 'glpi_users.firstname']);
                    $criteria['LEFT JOIN']['glpi_users'] = ['FKEY' => ['glpi_itilfollowups' => 'users_id', 'glpi_users' => 'id']];
                }
                if ($has_source) {
                    $criteria['SELECT'][] = 'glpi_requesttypes.name AS source_name';
                    $criteria['LEFT JOIN']['glpi_requesttypes'] = ['FKEY' => ['glpi_itilfollowups' => 'requesttypes_id', 'glpi_requesttypes' => 'id']];
                }

                foreach ($DB->request($criteria) as $frow) {
                    $is_private = $has_private && !empty($frow['is_private']);
                    if ($is_private && !$show_private) {
                        continue;
                    }
                    $author = trim((string) ($frow['firstname'] ?? '') . ' ' . (string) ($frow['realname'] ?? ''))
                        ?: (string) ($frow['name'] ?? __('Unknown', 'chatwoot'));
                    $raw = (string) ($frow['content'] ?? '');
                    $timeline[] = [
                        'item_key'     => 'ITILFollowup:' . (int) $frow['id'],
                        'type'         => 'followup',
                        'author'       => $author,
                        'is_requester' => $has_users && (int) ($frow['users_id'] ?? 0) === $requester_id,
                        'is_private'   => $is_private,
                        'source'       => $has_source ? (string) ($frow['source_name'] ?? '') : '',
                        'date'         => (string) ($frow['date_creation'] ?? ''),
                        'content'      => trim(html_entity_decode(strip_tags($raw), ENT_QUOTES, 'UTF-8')),
                        'images'       => self::extractInlineImageIds($raw),
                    ];
                }
            } catch (\Throwable $e) {
                // Schema different than expected on this installation: no
                // follow-ups in the timeline, but the rest of the ticket
                // keeps working normally.
                self::logError('Loading the ticket follow-ups failed', $e);
            }
        }

        if ($DB->tableExists('glpi_itilsolutions')) {
            try {
                $select = ['glpi_itilsolutions.id', 'glpi_itilsolutions.content', 'glpi_itilsolutions.date_creation'];
                $has_status = $DB->fieldExists('glpi_itilsolutions', 'status');
                $has_users  = $DB->fieldExists('glpi_itilsolutions', 'users_id');
                if ($has_status) {
                    $select[] = 'glpi_itilsolutions.status';
                }
                if ($has_users) {
                    $select[] = 'glpi_itilsolutions.users_id';
                }

                $criteria = [
                    'SELECT' => $select,
                    'FROM'   => 'glpi_itilsolutions',
                    'WHERE'  => ['glpi_itilsolutions.itemtype' => 'Ticket', 'glpi_itilsolutions.items_id' => $ticket_id],
                ];

                if ($has_users && $DB->tableExists('glpi_users')) {
                    $criteria['SELECT'] = array_merge($criteria['SELECT'], ['glpi_users.name', 'glpi_users.realname', 'glpi_users.firstname']);
                    $criteria['LEFT JOIN'] = ['glpi_users' => ['FKEY' => ['glpi_itilsolutions' => 'users_id', 'glpi_users' => 'id']]];
                }

                foreach ($DB->request($criteria) as $srow) {
                    $author = trim((string) ($srow['firstname'] ?? '') . ' ' . (string) ($srow['realname'] ?? ''))
                        ?: (string) ($srow['name'] ?? __('Unknown', 'chatwoot'));
                    $raw = (string) ($srow['content'] ?? '');
                    $timeline[] = [
                        'item_key'     => 'ITILSolution:' . (int) $srow['id'],
                        'type'         => 'solution',
                        'author'       => $author,
                        'is_requester' => $has_users && (int) ($srow['users_id'] ?? 0) === $requester_id,
                        'is_private'   => false,
                        'status'       => $has_status ? self::solutionStatusLabel((int) ($srow['status'] ?? 0)) : '',
                        'status_id'    => $has_status ? (int) ($srow['status'] ?? 0) : 0,
                        'date'         => (string) ($srow['date_creation'] ?? ''),
                        'content'      => trim(html_entity_decode(strip_tags($raw), ENT_QUOTES, 'UTF-8')),
                        'images'       => self::extractInlineImageIds($raw),
                    ];
                }
            } catch (\Throwable $e) {
                // Same as above: no solution in the timeline, rest of the
                // ticket keeps working fine.
                self::logError('Loading the ticket solution failed', $e);
            }
        }

        usort($timeline, static fn ($a, $b) => strcmp($a['date'], $b['date']));

        return $timeline;
    }

    /** English label for a ticket solution's status (CommonITILSolution). */
    private static function solutionStatusLabel(int $status): string
    {
        $labels = [
            1 => __('Proposed', 'chatwoot'),
            2 => __('Refused', 'chatwoot'),
            3 => __('Accepted', 'chatwoot'),
        ];
        return $labels[$status] ?? __('Proposed', 'chatwoot');
    }

    /**
     * Lists the ticket's attachments (id, name, size). The actual download
     * goes through streamTicketDocumentForUser(), which checks again that the
     * document belongs to this ticket before serving any byte.
     *
     * @return array<int, array{id: int, name: string, size: string}>
     */
    /**
     * @param array<int, array> $timeline   items as built by getTicketTimeline() (already privacy-filtered)
     * @param int[]             $exclude_ids documents already displayed as inline thumbnails
     * @return array<int, array{id:int, name:string, size:string, source:string}>
     */
    private static function getTicketAttachments(int $ticket_id, array $timeline = [], array $exclude_ids = []): array
    {
        global $DB;

        $attachments = [];
        if (!$DB->tableExists('glpi_documents_items') || !$DB->tableExists('glpi_documents')) {
            return $attachments;
        }

        try {
            $has_name     = $DB->fieldExists('glpi_documents', 'name');
            $has_filename = $DB->fieldExists('glpi_documents', 'filename');
            $has_filesize = $DB->fieldExists('glpi_documents', 'filesize');
            $has_doc_deleted  = $DB->fieldExists('glpi_documents', 'is_deleted');
            $has_link_deleted = $DB->fieldExists('glpi_documents_items', 'is_deleted');

            $select = ['glpi_documents.id', 'glpi_documents_items.itemtype', 'glpi_documents_items.items_id'];
            if ($has_name) {
                $select[] = 'glpi_documents.name';
            }
            if ($has_filename) {
                $select[] = 'glpi_documents.filename';
            }
            if ($has_filesize) {
                $select[] = 'glpi_documents.filesize';
            }

            $ids_by_type = ['ITILFollowup' => [], 'ITILSolution' => []];
            foreach ($timeline as $item) {
                [$type, $id] = array_pad(explode(':', (string) ($item['item_key'] ?? ''), 2), 2, '');
                if (isset($ids_by_type[$type]) && (int) $id > 0) {
                    $ids_by_type[$type][] = (int) $id;
                }
            }
            $or = [['glpi_documents_items.itemtype' => 'Ticket', 'glpi_documents_items.items_id' => $ticket_id]];
            foreach ($ids_by_type as $type => $ids) {
                if (!empty($ids)) {
                    $or[] = ['glpi_documents_items.itemtype' => $type, 'glpi_documents_items.items_id' => $ids];
                }
            }
            $where = [['OR' => $or]];
            // Deleted documents/links (trash bin) should not show up here —
            // without this check, old "ghost" entries could get mixed in
            // with the real attachments.
            if ($has_doc_deleted) {
                $where['glpi_documents.is_deleted'] = 0;
            }
            if ($has_link_deleted) {
                $where['glpi_documents_items.is_deleted'] = 0;
            }

            $seen = [];
            foreach ($DB->request([
                'SELECT'  => $select,
                'DISTINCT' => true,
                'FROM'    => 'glpi_documents_items',
                'INNER JOIN' => [
                    'glpi_documents' => ['FKEY' => ['glpi_documents_items' => 'documents_id', 'glpi_documents' => 'id']],
                ],
                'WHERE' => $where,
                'ORDER' => 'glpi_documents.id',
            ]) as $drow) {
                $doc_id = (int) ($drow['id'] ?? 0);
                if ($doc_id <= 0 || in_array($doc_id, $exclude_ids, true)) {
                    continue;
                }
                $source = (string) $drow['itemtype'] . ':' . (int) $drow['items_id'];
                if (isset($seen[$doc_id])) {
                    // Same file linked to both the ticket and a follow-up/
                    // solution: keep the more specific place, so it shows
                    // up under that follow-up rather than only at ticket level.
                    if ($drow['itemtype'] !== 'Ticket') {
                        $attachments[$seen[$doc_id]]['source'] = $source;
                    }
                    continue;
                }
                $seen[$doc_id] = count($attachments);

                $name = self::documentDisplayName(
                    trim((string) ($drow['name'] ?? '')),
                    trim((string) ($drow['filename'] ?? ''))
                );
                if ($name === '') {
                    $name = __('Unnamed file', 'chatwoot');
                }

                $attachments[] = [
                    'id'     => $doc_id,
                    'name'   => $name,
                    'size'   => $has_filesize ? self::formatFileSize((int) ($drow['filesize'] ?? 0)) : '',
                    'source' => $source,
                ];
            }
        } catch (\Throwable $e) {
            // Schema different than expected on this installation: no
            // attachments list, but the rest of the ticket keeps working
            // normally — logged instead of being swallowed silently, so the
            // cause can actually be found.
            self::logError('Loading the ticket attachments failed', $e);
        }

        return $attachments;
    }

    /**
     * Serves the content of a GLPI document (embedded image or attachment),
     * first confirming that it really belongs to a ticket where the
     * identified person is the requester — prevents the proxy from becoming
     * a way to download any document in the system just by knowing its ID.
     *
     * @return array{path: string, mime: string, name: string}|null
     */
    public static function streamTicketDocumentForUser(int $user_id, int $ticket_id, int $doc_id): ?array
    {
        global $DB;

        if ($ticket_id <= 0 || $doc_id <= 0 || $user_id <= 0) {
            return null;
        }
        if (!$DB->tableExists('glpi_users') || !$DB->tableExists('glpi_documents')) {
            return null;
        }

        $rows = iterator_to_array($DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_users',
            'WHERE'  => array_merge(['id' => $user_id], self::activeUserWhere('User')),
            'LIMIT'  => 1,
        ]));
        if (!reset($rows)) {
            return null;
        }

        // The ticket needs to belong to this user as requester, and (if
        // configured) be in an allowed entity...
        // Every column table-qualified: glpi_tickets has its own `type`
        // column (incident/request), so an unqualified `type` here is
        // ambiguous once glpi_tickets is joined, and MySQL rejects the query.
        $ticket_where = [
            'glpi_tickets_users.users_id'   => $user_id,
            'glpi_tickets_users.type'       => 1, // 1 = CommonITILActor::REQUESTER
            'glpi_tickets_users.tickets_id' => $ticket_id,
            'glpi_tickets.is_deleted'       => 0,
        ];
        $owns_ticket = iterator_to_array($DB->request([
            'SELECT' => ['glpi_tickets_users.tickets_id'],
            'FROM'  => 'glpi_tickets_users',
            'INNER JOIN' => [
                'glpi_tickets' => ['FKEY' => ['glpi_tickets_users' => 'tickets_id', 'glpi_tickets' => 'id']],
            ],
            'WHERE' => $ticket_where,
            'LIMIT' => 1,
        ]));
        if (empty($owns_ticket)) {
            return null;
        }
        $allowed_entities = self::allowedEntityIds();
        if ($allowed_entities !== null) {
            $in_entity = iterator_to_array($DB->request([
                'FROM'  => 'glpi_tickets',
                'WHERE' => ['id' => $ticket_id, 'entities_id' => empty($allowed_entities) ? ['-1'] : $allowed_entities],
                'LIMIT' => 1,
            ]));
            if (empty($in_entity)) {
                return null;
            }
        }

        // ...and the document needs to actually be linked to this ticket
        // (directly, or to one of its follow-ups/solution — images embedded
        // in replies get linked to the ITILFollowup/ITILSolution, not
        // directly to the Ticket).
        $linked = false;
        if ($DB->tableExists('glpi_documents_items')) {
            $direct = iterator_to_array($DB->request([
                'FROM'  => 'glpi_documents_items',
                'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $ticket_id, 'documents_id' => $doc_id],
                'LIMIT' => 1,
            ]));
            if (!empty($direct)) {
                $linked = true;
            }

            if (!$linked && $DB->tableExists('glpi_itilfollowups')) {
                $followup_where = ['itemtype' => 'Ticket', 'items_id' => $ticket_id];
                // Same visibility rule as the timeline: a private follow-up's
                // files are only served when private follow-ups are enabled.
                if (!self::showPrivateFollowups() && $DB->fieldExists('glpi_itilfollowups', 'is_private')) {
                    $followup_where['is_private'] = 0;
                }
                $followup_ids = array_column(iterator_to_array($DB->request([
                    'SELECT' => ['id'],
                    'FROM'   => 'glpi_itilfollowups',
                    'WHERE'  => $followup_where,
                ])), 'id');
                if (!empty($followup_ids)) {
                    $via_followup = iterator_to_array($DB->request([
                        'FROM'  => 'glpi_documents_items',
                        'WHERE' => ['itemtype' => 'ITILFollowup', 'items_id' => $followup_ids, 'documents_id' => $doc_id],
                        'LIMIT' => 1,
                    ]));
                    $linked = !empty($via_followup);
                }
            }

            if (!$linked && $DB->tableExists('glpi_itilsolutions')) {
                $solution_ids = array_column(iterator_to_array($DB->request([
                    'SELECT' => ['id'],
                    'FROM'   => 'glpi_itilsolutions',
                    'WHERE'  => ['itemtype' => 'Ticket', 'items_id' => $ticket_id],
                ])), 'id');
                if (!empty($solution_ids)) {
                    $via_solution = iterator_to_array($DB->request([
                        'FROM'  => 'glpi_documents_items',
                        'WHERE' => ['itemtype' => 'ITILSolution', 'items_id' => $solution_ids, 'documents_id' => $doc_id],
                        'LIMIT' => 1,
                    ]));
                    $linked = !empty($via_solution);
                }
            }
        }

        if (!$linked) {
            return null;
        }

        $drows = iterator_to_array($DB->request([
            'FROM'  => 'glpi_documents',
            'WHERE' => ['id' => $doc_id],
            'LIMIT' => 1,
        ]));
        $doc = reset($drows);
        if (!$doc || empty($doc['filepath'])) {
            return null;
        }

        // Resolve and re-confirm the path is really still inside GLPI_DOC_DIR
        // — realpath() collapses any "../" the stored filepath might contain,
        // closing the traversal gap GLPI core's own Toolbox::getFileAsResponse()
        // guards against but this hand-rolled concatenation didn't.
        $doc_dir       = rtrim((string) realpath(GLPI_DOC_DIR), '/');
        $candidate     = $doc_dir . '/' . ltrim((string) $doc['filepath'], '/');
        $resolved_path = realpath($candidate);
        if (
            $doc_dir === ''
            || $resolved_path === false
            || !str_starts_with($resolved_path, $doc_dir . '/')
            || !is_file($resolved_path)
        ) {
            return null;
        }
        $path = $resolved_path;

        $name = self::documentDisplayName(
            trim((string) ($doc['name'] ?? '')),
            trim((string) ($doc['filename'] ?? ''))
        );
        if ($name === '') {
            $name = basename($path);
        }

        return [
            'path' => $path,
            'mime' => (string) ($doc['mime'] ?? '') ?: 'application/octet-stream',
            'name' => $name,
        ];
    }

    /**
     * Mime types allowed to be displayed `inline` — the same allow-list GLPI
     * core applies in Toolbox::getFileAsResponse() (image/* minus the
     * explicitly-excluded image/svg+xml, see glpi-project/glpi#3873, plus
     * application/pdf). Everything else is always forced to `attachment`,
     * closing the stored-XSS gap of HIGH 2 in the 1.0.0 security review.
     */
    private static function canDisplayInline(string $mime): bool
    {
        $mime = strtolower(trim($mime));
        if ($mime === 'image/svg+xml') {
            return false;
        }
        return $mime === 'application/pdf' || str_starts_with($mime, 'image/');
    }

    /**
     * Serves a file resolved by streamTicketDocumentForUser() (path already
     * confirmed to be inside GLPI_DOC_DIR via realpath()).
     *
     * Written with plain header()/readfile() on purpose instead of returning
     * core's Toolbox::getFileAsResponse() Symfony Response: this is a legacy
     * script whose output GLPI buffers, and Response::send() ends the
     * request early under PHP-FPM (fastcgi_finish_request()), which would drop
     * the buffered body and leave attachments empty. The headers below apply
     * the same rules core does — the review's own accepted alternative for
     * HIGH 2: `inline` only inside the allow-list, `attachment` otherwise,
     * `X-Content-Type-Options: nosniff` always, plus a CSP sandbox so even a
     * mislabelled file can never run script on GLPI's origin.
     *
     * @param array{path: string, mime: string, name: string} $file
     */
    public static function serveDocument(array $file): void
    {
        $mime        = (string) ($file['mime'] ?? '');
        $mime        = preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $mime) === 1 ? $mime : 'application/octet-stream';
        $disposition = self::canDisplayInline($mime) ? 'inline' : 'attachment';

        // RFC 6266: ASCII fallback in filename="", the real UTF-8 name in filename*=.
        $name     = (string) ($file['name'] ?? 'document');
        $fallback = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?: 'document';

        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        if ($mime !== 'application/pdf') {
            // Not for PDFs: Chrome's built-in viewer refuses sandboxed documents.
            header("Content-Security-Policy: sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'");
        }
        header('Content-Disposition: ' . $disposition . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Cache-Control: private, max-age=3600');
        header('Content-Length: ' . (string) filesize($file['path']));
        readfile($file['path']);
    }

    /**
     * The name to show and to download a document under — the same one GLPI's
     * own timeline shows: `filename`, the original name of the uploaded file.
     * GLPI fills `name` with an auto-generated title for files uploaded through
     * a ticket or follow-up ("Document Ticket 521515" / "Documento do Chamado
     * 521515"), so `name` is only a fallback, completed with the extension.
     * (The physical file on disk is `filepath`, never shown.) Used both in the
     * attachments list and in the actual download, so the two never diverge.
     */
    private static function documentDisplayName(string $name, string $filename): string
    {
        if ($filename !== '') {
            return $filename;
        }
        return $name;
    }

    private static function formatFileSize(int $bytes): string
    {
        if ($bytes <= 0) {
            return '';
        }
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return round($bytes / (1024 * 1024), 1) . ' MB';
    }

    /** English label for GLPI ticket priorities (CommonITILObject). */
    private static function ticketPriorityLabel(int $priority): string
    {
        $labels = [
            1 => __('Very low', 'chatwoot'),
            2 => __('Low', 'chatwoot'),
            3 => __('Medium', 'chatwoot'),
            4 => __('High', 'chatwoot'),
            5 => __('Very high', 'chatwoot'),
            6 => __('Major', 'chatwoot'),
        ];
        return $labels[$priority] ?? __('Not set', 'chatwoot');
    }

    /** List of GLPI ticket statuses, in the order used by the filters (id => label). */
    public static function ticketStatusOptions(): array
    {
        return [
            1 => __('New', 'chatwoot'),
            2 => __('Processing (assigned)', 'chatwoot'),
            3 => __('Processing (planned)', 'chatwoot'),
            4 => __('Pending', 'chatwoot'),
            5 => __('Solved', 'chatwoot'),
            6 => __('Closed', 'chatwoot'),
        ];
    }

    /** English label for GLPI ticket statuses (CommonITILObject). */
    private static function ticketStatusLabel(int $status): string
    {
        return self::ticketStatusOptions()[$status] ?? __('Unknown', 'chatwoot');
    }

    /** Keeps only the digits and prefixes "+" (the E.164-like format Chatwoot expects). */
    private static function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw);
        return $digits !== '' ? '+' . $digits : '';
    }

    /**
     * Only reformats if it's entirely uppercase (a common data-entry pattern
     * in GLPI, e.g. "PETROLINA"); names that already have proper
     * capitalization are left untouched.
     */
    private static function normalizeCase(string $value): string
    {
        $value = trim($value);
        if ($value === '' || $value !== mb_strtoupper($value, 'UTF-8')) {
            return $value;
        }
        return mb_convert_case($value, MB_CASE_TITLE, 'UTF-8');
    }

    /** Most common country names in GLPI entities/locations -> English name + ISO code. */
    private static function countryInfo(string $raw): array
    {
        $map = [
            'brasil' => ['Brazil', 'BR'], 'brazil' => ['Brazil', 'BR'],
            'portugal' => ['Portugal', 'PT'],
            'estados unidos' => ['United States', 'US'], 'united states' => ['United States', 'US'], 'usa' => ['United States', 'US'],
            'argentina' => ['Argentina', 'AR'], 'chile' => ['Chile', 'CL'],
            'uruguai' => ['Uruguay', 'UY'], 'uruguay' => ['Uruguay', 'UY'],
            'paraguai' => ['Paraguay', 'PY'], 'paraguay' => ['Paraguay', 'PY'],
            'bolivia' => ['Bolivia', 'BO'], 'bolívia' => ['Bolivia', 'BO'],
            'mexico' => ['Mexico', 'MX'], 'méxico' => ['Mexico', 'MX'],
        ];
        $key = mb_strtolower(trim($raw));
        return $map[$key] ?? ['', ''];
    }

    /**
     * Builds the full identity of the logged-in user for Chatwoot:
     * identifier (username), name, email, phone, photo, and location — with
     * a User → Location → Entity fallback for phone/city/country, and
     * ALL-CAPS names normalized to proper capitalization. Used both when
     * loading the widget (setUser) and when syncing via the API
     * (syncContactAttributes), so the logic isn't duplicated.
     *
     * @return array{identifier:string, name:string, email:string, phone:string, avatar_url:string, city:string, country:string, country_code:string}
     */
    public static function getUserIdentity(int $user_id): array
    {
        $u = new User();
        $u->getFromDB($user_id);

        $identifier = (string) ($u->fields['name'] ?? '');
        if ($identifier === '') {
            $identifier = 'glpi-user-' . $user_id;
        }

        $name = trim((string) ($u->fields['firstname'] ?? '') . ' ' . (string) ($u->fields['realname'] ?? ''));
        if ($name === '') {
            $name = $u->getFriendlyName();
        }
        $name = self::normalizeCase($name);

        $email = (string) ($u->getDefaultEmail() ?: '');

        $raw_phone = (string) ($u->fields['mobile'] ?? '') ?: (string) ($u->fields['phone'] ?? '');
        $city      = (string) ($u->fields['town'] ?? '');
        $country   = (string) ($u->fields['country'] ?? '');

        if (($raw_phone === '' || $city === '' || $country === '') && !empty($u->fields['locations_id'])) {
            $location = new Location();
            if ($location->getFromDB((int) $u->fields['locations_id'])) {
                if ($raw_phone === '') {
                    $raw_phone = (string) ($location->fields['phonenumber'] ?? $location->fields['phone'] ?? '');
                }
                if ($city === '') {
                    $city = (string) ($location->fields['town'] ?? '');
                }
                if ($country === '') {
                    $country = (string) ($location->fields['country'] ?? '');
                }
            }
        }

        if (($raw_phone === '' || $city === '' || $country === '') && !empty($u->fields['entities_id'])) {
            $entity = new Entity();
            if ($entity->getFromDB((int) $u->fields['entities_id'])) {
                if ($raw_phone === '') {
                    $raw_phone = (string) ($entity->fields['phonenumber'] ?? $entity->fields['phone'] ?? '');
                }
                if ($city === '') {
                    $city = (string) ($entity->fields['town'] ?? '');
                }
                if ($country === '') {
                    $country = (string) ($entity->fields['country'] ?? '');
                }
            }
        }

        [$country_name, $country_code] = self::countryInfo($country);

        $avatar_url = '';
        if (!empty($u->fields['picture'])) {
            $glpikey = new GLPIKey();
            // GLPIKey::encrypt() already returns base64 — no need to wrap it
            // in a second layer (avatar.php decodes a single layer to match).
            $token   = rawurlencode($glpikey->encrypt((string) $user_id));
            $scheme  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host    = (string) ($_SERVER['HTTP_HOST'] ?? '');
            $avatar_url = $scheme . '://' . $host . '/plugins/chatwoot/avatar.php?t=' . $token;
        }

        return [
            'identifier'   => $identifier,
            'name'         => $name,
            'email'        => $email,
            'phone'        => self::normalizePhone($raw_phone),
            'avatar_url'   => $avatar_url,
            'city'         => self::normalizeCase($city),
            'country'      => $country_name,
            'country_code' => $country_code,
        ];
    }

    public function prepareInputForUpdate($input)
    {
        $glpikey = new GLPIKey();

        foreach (self::ENCRYPTED_FIELDS as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            if ($input[$field] === '') {
                $input[$field] = null;
                continue;
            }
            $input[$field] = $glpikey->encrypt((string) $input[$field]);
        }

        if (array_key_exists('enabled', $input)) {
            $input['enabled'] = (int) $input['enabled'];
        }

        return $input;
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        return $item instanceof \Config
            ? self::createTabEntry(text: self::getTypeName(), icon: 'ti ti-message-circle')
            : '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if ($item instanceof \Config) {
            self::showForConfig();
        }
        return true;
    }

    public static function showForConfig(): void
    {
        if (!Session::haveRight(self::$rightname, READ)) {
            return;
        }

        $targets = self::getTargets();
        $config  = self::getConfig();

        // Never configured (NULL, fresh install): suggest the widget's own
        // inbox. An explicit empty selection ('') is shown as such.
        $panel_inbox_ids = ($config['panel_inbox_ids'] ?? null) === null && (int) ($config['inbox_id'] ?? 0) > 0
            ? [(int) $config['inbox_id']]
            : self::panelInboxIds($config);
        $panel_inboxes = self::fetchAccountInboxes();

        TemplateRenderer::getInstance()->display('@chatwoot/config.html.twig', [
            'config'         => $config,
            'can_edit'       => Session::haveRight(self::$rightname, UPDATE),
            'targets'        => $targets,
            'profile_labels' => self::getLabelsByIds('Profile', $targets['Profile']),
            'group_labels'   => self::getLabelsByIds('Group', $targets['Group']),
            'user_labels'    => self::getLabelsByIds('User', $targets['User']),
            'entity_labels'  => self::getLabelsByIds('Entity', $targets['Entity'] ?? []),
            'panel_inboxes'  => $panel_inboxes,
            'panel_inbox_ids' => $panel_inbox_ids,
            'plugin_version' => defined('PLUGIN_CHATWOOT_VERSION') ? PLUGIN_CHATWOOT_VERSION : '',
        ]);
    }

    private static function targetsTable(): string
    {
        return 'glpi_plugin_chatwoot_targets';
    }

    /**
     * Who can see the widget, grouped by type. Empty lists in all three
     * types = no restriction (every authenticated user sees it, default behavior).
     *
     * @return array{Profile: int[], Group: int[], User: int[]}
     */
    public static function getTargets(): array
    {
        global $DB;

        $result = ['Profile' => [], 'Group' => [], 'User' => [], 'Entity' => []];
        $table  = self::targetsTable();

        if (!$DB->tableExists($table)) {
            return $result;
        }

        foreach ($DB->request(['FROM' => $table]) as $row) {
            if (isset($result[$row['itemtype']])) {
                $result[$row['itemtype']][] = (int) $row['items_id'];
            }
        }

        return $result;
    }

    /**
     * Replaces the list of profiles/groups/users authorized to see the widget.
     */
    public static function saveTargets(array $profile_ids, array $group_ids, array $user_ids, array $entity_ids = []): void
    {
        global $DB;

        $table = self::targetsTable();
        if (!$DB->tableExists($table)) {
            return;
        }

        $DB->delete($table, ['id' => ['>', 0]]);

        $rows = [];
        foreach ($profile_ids as $id) {
            $rows[] = ['itemtype' => 'Profile', 'items_id' => (int) $id];
        }
        foreach ($group_ids as $id) {
            $rows[] = ['itemtype' => 'Group', 'items_id' => (int) $id];
        }
        foreach ($user_ids as $id) {
            $rows[] = ['itemtype' => 'User', 'items_id' => (int) $id];
        }
        foreach ($entity_ids as $id) {
            $rows[] = ['itemtype' => 'Entity', 'items_id' => (int) $id];
        }

        foreach ($rows as $row) {
            $DB->insert($table, $row);
        }
    }

    /**
     * Checks whether the logged-in user can see the widget, considering
     * their active profile, their groups, and themselves directly. With no
     * targets configured at all, it's allowed for every authenticated user
     * (default behavior).
     */
    public static function canCurrentUserSeeWidget(): bool
    {
        global $DB;

        $targets = self::getTargets();
        if (empty($targets['Profile']) && empty($targets['Group']) && empty($targets['User'])) {
            return true;
        }

        $user_id = Session::getLoginUserID();
        if (!$user_id) {
            return false;
        }

        if (in_array((int) $user_id, $targets['User'], true)) {
            return true;
        }

        $active_profile = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        if ($active_profile && in_array($active_profile, $targets['Profile'], true)) {
            return true;
        }

        if (!empty($targets['Group']) && $DB->tableExists('glpi_groups_users')) {
            $user_groups = [];
            foreach ($DB->request(['SELECT' => 'groups_id', 'FROM' => 'glpi_groups_users', 'WHERE' => ['users_id' => $user_id]]) as $row) {
                $user_groups[] = (int) $row['groups_id'];
            }
            if (array_intersect($user_groups, $targets['Group'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Metadata map used by the search and by label resolution, so the list
     * of tables/fields isn't repeated in every method.
     */
    private const TARGET_MAP = [
        'Profile' => ['table' => 'glpi_profiles', 'name_fields' => ['name']],
        'Group'   => ['table' => 'glpi_groups', 'name_fields' => ['name']],
        'User'    => ['table' => 'glpi_users', 'name_fields' => ['realname', 'firstname', 'name']],
        // Not "who can see the widget" like the three above — reused by
        // allowedEntityIds() to scope the Dashboard App panel's ticket
        // queries when "Restrict to entities" is enabled.
        'Entity'  => ['table' => 'glpi_entities', 'name_fields' => ['completename', 'name']],
    ];

    private static function formatTargetLabel(string $itemtype, array $row): string
    {
        if ($itemtype === 'User') {
            $label = trim((string) ($row['firstname'] ?? '') . ' ' . (string) ($row['realname'] ?? ''));
            return $label !== '' ? $label . ' (' . $row['name'] . ')' : (string) $row['name'];
        }
        if ($itemtype === 'Entity') {
            return (string) ($row['completename'] ?? $row['name'] ?? '');
        }
        return (string) ($row['name'] ?? '');
    }

    /**
     * Looks up profiles/groups/users by name for the permission screen's
     * pickers. With no search term, returns the first $limit (avoids loading
     * the entire user base at once).
     *
     * @return array<int, array{id:int, text:string}>
     */
    public static function searchTargets(string $itemtype, string $term, int $limit = 10): array
    {
        global $DB;

        if (!isset(self::TARGET_MAP[$itemtype])) {
            return [];
        }
        $meta  = self::TARGET_MAP[$itemtype];
        $table = $meta['table'];
        if (!$DB->tableExists($table)) {
            return [];
        }

        $criteria = [
            'SELECT' => array_merge(['id'], $meta['name_fields']),
            'FROM'   => $table,
            'ORDER'  => $meta['name_fields'][0],
            'LIMIT'  => max(1, $limit),
        ];

        $where = self::activeUserWhere($itemtype);

        $term = trim($term);
        if ($term !== '') {
            $or = [];
            foreach ($meta['name_fields'] as $field) {
                $or[] = [$field => ['LIKE', '%' . $term . '%']];
            }
            $where[] = ['OR' => $or];
        }

        if (!empty($where)) {
            $criteria['WHERE'] = count($where) > 1 ? ['AND' => $where] : reset($where);
        }

        $results = [];
        foreach ($DB->request($criteria) as $row) {
            $results[] = ['id' => (int) $row['id'], 'text' => self::formatTargetLabel($itemtype, $row)];
        }

        return $results;
    }

    /**
     * Only active (and not deleted) users can be selected in the permission
     * screen — checks whether the columns exist before filtering, so it
     * doesn't break on installations with a different schema.
     *
     * @return array<int, array>
     */
    private static function activeUserWhere(string $itemtype): array
    {
        global $DB;

        if ($itemtype !== 'User') {
            return [];
        }

        $conditions = [];
        if ($DB->fieldExists('glpi_users', 'is_active')) {
            $conditions[] = ['is_active' => 1];
        }
        if ($DB->fieldExists('glpi_users', 'is_deleted')) {
            $conditions[] = ['is_deleted' => 0];
        }

        return $conditions;
    }

    /**
     * Labels only for the already-selected IDs — used to pre-populate the
     * screen on load, without needing to download the entire list of
     * profiles/groups/users.
     *
     * @return array<int, string>
     */
    public static function getLabelsByIds(string $itemtype, array $ids): array
    {
        global $DB;

        if (empty($ids) || !isset(self::TARGET_MAP[$itemtype])) {
            return [];
        }
        $meta  = self::TARGET_MAP[$itemtype];
        $table = $meta['table'];
        if (!$DB->tableExists($table)) {
            return [];
        }

        $labels = [];
        foreach ($DB->request([
            'SELECT' => array_merge(['id'], $meta['name_fields']),
            'FROM'   => $table,
            'WHERE'  => ['id' => array_map('intval', $ids)],
        ]) as $row) {
            $labels[(int) $row['id']] = self::formatTargetLabel($itemtype, $row);
        }

        return $labels;
    }

    /**
     * Description shown under Setup > Maintenance > Automatic actions.
     */
    public static function cronInfo($name): array
    {
        switch ($name) {
            case 'refreshtoken':
                return [
                    'description' => __('Chatwoot: automatically updates the Inbox Website Token and HMAC Token', 'chatwoot'),
                ];
        }
        return [];
    }

    /**
     * Automatic action: fetches the current Website Token/HMAC Token from
     * the Chatwoot API and updates the saved configuration, without needing
     * anyone to open the screen and click Save. This way, if the token gets
     * regenerated (or the Inbox recreated) on the Chatwoot side, the GLPI
     * widget doesn't stay broken waiting for a manual update.
     */
    public static function cronRefreshtoken(\CronTask $task): int
    {
        $config = self::getConfig();

        if (
            empty($config['enabled'])
            || empty($config['base_url'])
            || empty($config['api_key'])
            || empty($config['account_id'])
            || empty($config['inbox_id'])
        ) {
            $task->addVolume(0);
            $task->log(__('Incomplete or disabled configuration: nothing to update.', 'chatwoot'));
            return 0;
        }

        $result = self::fetchInboxDetails(
            $config['base_url'],
            $config['api_key'],
            $config['account_id'],
            $config['inbox_id']
        );

        if (!$result['ok']) {
            $task->log(sprintf(__('Failed to update: %s', 'chatwoot'), $result['error']));
            return -1;
        }

        $item = self::getInstance();
        $item->update([
            'id'            => 1,
            'website_token' => $result['website_token'],
            'hmac_token'    => $result['hmac_token'],
            'widget_script' => $result['widget_script'],
        ]);

        $task->addVolume(1);
        $task->log(__('Website Token/HMAC Token successfully updated.', 'chatwoot'));

        return 1;
    }
}
