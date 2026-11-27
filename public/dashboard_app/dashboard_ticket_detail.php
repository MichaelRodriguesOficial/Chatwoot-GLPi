<?php
// Since GLPI 11 there is no inc/includes.php: the bootstrap already happens
// automatically via public/index.php before this script is called.
//
// This file is INTENTIONALLY public (no login required) — same explanation
// as dashboard_tickets.php. Only returns the ticket if it really belongs to
// the user bound to the capability as requester.

// This file lives in public/dashboard_app/, so the plugin root is 2 levels up.
require_once dirname(__DIR__, 2) . '/src/autoload.php';

use GlpiPlugin\Chatwoot\Config as ChatwootConfig;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// Headers only — never accepted from the query string, so neither secret
// can end up in an access log, a proxy log or browser history.
$token      = (string) ($_SERVER['HTTP_X_CHATWOOT_PANEL_TOKEN'] ?? '');
$capability = (string) ($_SERVER['HTTP_X_CHATWOOT_CAPABILITY'] ?? '');
$ticket_id  = (int) ($_GET['ticket_id'] ?? 0);
$lang       = trim((string) ($_GET['lang'] ?? ''));

if (!ChatwootConfig::isValidDashboardAppToken($token)) {
    http_response_code(403);
    echo json_encode(['error' => 'invalid_token']);
    return;
}

// Matches the ticket status/priority/solution labels to the language the
// panel already resolved from the Chatwoot account — see
// Config::applyRequestLanguage() for why this is safe (no real session touched).
if ($lang !== '') {
    ChatwootConfig::applyRequestLanguage($lang);
}

$user = ChatwootConfig::verifyCapability($capability);
if (!$user) {
    http_response_code(401);
    echo json_encode(['found' => false, 'error' => 'invalid_or_expired_capability']);
    return;
}

try {
    $ticket = ChatwootConfig::getTicketDetailForUser((int) $user['id'], $ticket_id);
} catch (\Throwable $e) {
    ChatwootConfig::logError('Ticket detail endpoint failed', $e);
    http_response_code(500);
    echo json_encode(['found' => false, 'error' => 'internal_error']);
    return;
}

if ($ticket === null) {
    http_response_code(404);
    echo json_encode(['found' => false]);
    return;
}

echo json_encode(['found' => true, 'ticket' => $ticket]);
