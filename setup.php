<?php

use Glpi\Http\Firewall;
use Glpi\Http\SessionManager;
use Glpi\Plugin\Hooks;
use GlpiPlugin\Chatwoot\Config as ChatwootConfig;

define('PLUGIN_CHATWOOT_VERSION', '2.0.0');
define('PLUGIN_CHATWOOT_MIN_GLPI_VERSION', '12.0.0');
define('PLUGIN_CHATWOOT_MAX_GLPI_VERSION', '12.9.99');
define('PLUGIN_CHATWOOT_MIN_PHP_VERSION', '8.3');

function plugin_init_chatwoot(): void
{
    global $PLUGIN_HOOKS;

    require_once __DIR__ . '/src/autoload.php';

    if (!Plugin::isPluginActive('chatwoot')) {
        return;
    }

    // Not on the "password expired" page: there GLPI runs a partial session
    // (no profile, no entity) and any request checked by the firewall would
    // end it, so the new password could no longer be submitted.
    // ($_SESSION doesn't exist in CLI runs such as cron or bin/console.)
    if (!(isset($_SESSION) && Session::mustChangePassword())) {
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['chatwoot'][] = 'js/chatwoot.js.php';
    }
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['chatwoot'][] = 'css/chatwoot.css';

    // The Chatwoot dashboard (contact photo + the "GLPI" Dashboard App panel)
    // runs on their server, without the GLPI session/cookie — so these files
    // need to be reachable without login. Each PHP endpoint is protected by
    // its own token (a signed one for the photo, an integration one for the
    // ticket panel), not by session authentication; the static css/js assets
    // of the panel don't carry any sensitive data on their own.
    // avatar.php is unrelated to the Dashboard App panel — it serves the
    // contact photo used by Chatwoot's own native "Contacts" card (filled by
    // the widget's setUser(), in chatwoot.js.php), so it's matched separately.
    // Being stateless, these paths are also outside GLPI's CSRF check, which
    // only applies to session-bound requests.
    $public_no_auth_paths = '#^/avatar\.php$'
        . '|^/dashboard_app/(dashboard_app\.php|css/dashboard_app\.css|js/dashboard_app\.js'
        . '|dashboard_identify\.php|dashboard_tickets\.php|dashboard_ticket_detail\.php|dashboard_document\.php)$#';
    Firewall::addPluginStrategyForLegacyScripts('chatwoot', $public_no_auth_paths, Firewall::STRATEGY_NO_CHECK);
    SessionManager::registerPluginStatelessPath('chatwoot', $public_no_auth_paths);

    // The widget loader is added to every page GLPI renders, including the
    // "password expired" page, the only page a user with an expired password
    // can reach. That page runs on a partial session (no profile, no entity),
    // which the default firewall check treats as expired: it destroyed the
    // session, and the password form could then no longer be submitted. The
    // script therefore does its own session check (see
    // public/js/chatwoot.js.php). It is NOT stateless: it needs the user's
    // session.
    Firewall::addPluginStrategyForLegacyScripts('chatwoot', '#^/js/chatwoot\.js\.php$#', Firewall::STRATEGY_NO_CHECK);

    // Lets GLPI automatically re-encrypt the secrets whenever the
    // administrator runs "php bin/console security:change_key".
    $PLUGIN_HOOKS[Hooks::SECURED_FIELDS]['chatwoot'] = [
        'glpi_plugin_chatwoot_configs.api_key',
        'glpi_plugin_chatwoot_configs.hmac_token',
        'glpi_plugin_chatwoot_configs.dashboard_app_token',
    ];

    Plugin::registerClass(ChatwootConfig::class, ['addtabon' => [\Config::class]]);

    if (Session::haveRight('config', READ)) {
        $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['chatwoot'] = 'front/config.php';
    }
}

function plugin_version_chatwoot(): array
{
    return [
        'name'         => 'Chatwoot',
        'version'      => PLUGIN_CHATWOOT_VERSION,
        'author'       => 'Michael Rodrigues',
        'license'      => 'AGPLv3+',
        'homepage'     => 'https://github.com/MichaelRodriguesOficial/Chatwoot-GLPi',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_CHATWOOT_MIN_GLPI_VERSION,
                'max' => PLUGIN_CHATWOOT_MAX_GLPI_VERSION,
            ],
            'php'  => ['min' => PLUGIN_CHATWOOT_MIN_PHP_VERSION],
        ],
    ];
}

function plugin_chatwoot_check_prerequisites(): bool
{
    return version_compare(PHP_VERSION, PLUGIN_CHATWOOT_MIN_PHP_VERSION, '>=')
        && version_compare(GLPI_VERSION, PLUGIN_CHATWOOT_MIN_GLPI_VERSION, '>=');
}

function plugin_chatwoot_check_config(bool $verbose = false): bool
{
    return true;
}
