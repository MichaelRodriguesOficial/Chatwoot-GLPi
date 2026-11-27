<?php
// Since GLPI 11 there is no inc/includes.php: the bootstrap already happens
// automatically via public/index.php before this script is called.
// This file lives in public/js/, so the plugin root is 2 levels up.
require_once dirname(__DIR__, 2) . '/src/autoload.php';

use GlpiPlugin\Chatwoot\Config as ChatwootConfig;

global $CFG_GLPI;

header('Content-Type: application/javascript; charset=UTF-8');
// Prevents the browser (or any proxy in between) from caching an old copy of
// this script: the content is built from the database on every request.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// This script runs with Firewall::STRATEGY_NO_CHECK (see setup.php), so the
// session check happens here. A partial session (password expired: no
// profile, no entity) or no session at all gets an empty script and is left
// untouched. Only a complete session goes through the same check the
// firewall applies to authenticated scripts.
if (
    Session::getLoginUserID() === false
    || Session::mustChangePassword()
    || !isset($_SESSION['glpiactiveprofile']['id'], $_SESSION['glpiactive_entity'])
) {
    echo "/* Chatwoot: no complete session. */\n";
    return;
}
Session::checkLoginUser();

$c = ChatwootConfig::getConfig();

if (empty($c['enabled']) || empty($c['base_url']) || empty($c['website_token'])) {
    echo "/* Chatwoot: disabled or unconfigured. */\n";
    return;
}

$user_id = (int) Session::getLoginUserID();
if (!$user_id) {
    echo "/* Chatwoot: anonymous page. */\n";
    return;
}

if (!ChatwootConfig::canCurrentUserSeeWidget()) {
    echo "/* Chatwoot: user not in the allowed list. */\n";
    return;
}

$base_url      = rtrim((string) $c['base_url'], '/');
$website_token = (string) $c['website_token'];

// --- User identification (setUser + identifier_hash) ---
// identifier_hash only exists if the Inbox has "Identity Validation" enabled
// in Chatwoot (the hmac_token comes from the same auto-fetch as the Website
// Token). Without it, Chatwoot shows "this user's identity has not been verified".
$identity = ChatwootConfig::getUserIdentity($user_id);

$hmac_token      = (string) ($c['hmac_token'] ?? '');
$identifier_hash = $hmac_token !== '' ? hash_hmac('sha256', $identity['identifier'], $hmac_token) : '';

// city/country_code also go into setUser (it's the format documented by
// Chatwoot's own SDK), even knowing it sometimes doesn't persist on its own
// (see ajax/sync_contact.php below, which works around that via the API).
$identify_payload = array_filter([
    'name'            => $identity['name'],
    'email'           => $identity['email'],
    'phone_number'    => $identity['phone'],
    'avatar_url'      => $identity['avatar_url'],
    'city'            => $identity['city'],
    'country'         => $identity['country'],
    'country_code'    => $identity['country_code'],
    'identifier_hash' => $identifier_hash,
], static fn ($value) => $value !== '');

$identifier_json = json_encode($identity['identifier'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$identify_json   = json_encode(
    $identify_payload,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
// No CSRF token: since GLPI 12 the CSRF check relies on the browser's own
// Sec-Fetch-Site/Origin headers, and this fetch() is same-origin.
// Built from root_doc so it also works when GLPI lives in a sub-folder.
$sync_url_json = json_encode(
    ($CFG_GLPI['root_doc'] ?? '') . '/plugins/chatwoot/ajax/sync_contact.php',
    JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);

// The Chatwoot Inbox API does not return the Widget Builder options
// (position, bubble type, launcher title) — only the basic loader. Those
// options are configured manually in Setup > Chatwoot and applied here, on
// top of the script auto-fetched from the API.
$settings = array_filter([
    'position'      => (string) ($c['widget_position'] ?: 'right'),
    'type'          => (string) ($c['widget_type'] ?: 'expanded_bubble'),
    'launcherTitle' => (string) ($c['widget_launcher_title'] ?? ''),
    'darkMode'      => (string) ($c['widget_dark_mode'] ?: 'auto'),
], static fn ($value) => $value !== '');

$settings_json = json_encode(
    $settings,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
?>
if (!window.__glpiChatwootLoaded) {
    window.__glpiChatwootLoaded = true;
    window.chatwootSettings = <?php echo $settings_json; ?>;

    window.addEventListener('chatwoot:ready', function () {
        if (!window.$chatwoot) return;
        window.$chatwoot.setUser(<?php echo $identifier_json; ?>, <?php echo $identify_json; ?>);

        // The SDK sometimes doesn't reliably persist city/country/country_code
        // on the contact record (known Chatwoot bug:
        // github.com/chatwoot/chatwoot/issues/7822). We call, without
        // blocking the page, an endpoint of ours that syncs this via the REST
        // API — the endpoint itself already avoids repeating the call every
        // time (it only runs again after a while).
        fetch(<?php echo $sync_url_json; ?>, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'identifier=' + encodeURIComponent(<?php echo $identifier_json; ?>)
        }).catch(function () { /* best effort; fine if it fails */ });
    });

    // Always uses the fixed, documented SDK loader — takes only the two
    // parameters it actually needs (websiteToken, baseUrl) rather than
    // executing whatever the Chatwoot API's web_widget_script field happens
    // to contain. A previous version echoed that field verbatim into every
    // authenticated GLPI page; since it's persisted and silently refreshed
    // hourly by a cron task with no review, a compromised or
    // redirect-hijacked Chatwoot instance could have used it to run
    // arbitrary JavaScript on GLPI's own origin for every logged-in user,
    // super-admins included (MEDIUM 5 of the 1.0.0 security review). This
    // loader is a plain <script src>, so it stays subject to CSP, unlike an
    // inline payload replayed from GLPI's own origin.
    (function () {
        var s = document.createElement('script');
        s.src = <?php echo json_encode($base_url, JSON_UNESCAPED_SLASHES); ?> + '/packs/js/sdk.js';
        s.async = true;
        s.onload = function () {
            if (window.chatwootSDK) {
                window.chatwootSDK.run({
                    websiteToken: <?php echo json_encode($website_token); ?>,
                    baseUrl: <?php echo json_encode($base_url, JSON_UNESCAPED_SLASHES); ?>
                });
            }
        };
        document.head.appendChild(s);
    })();
}
