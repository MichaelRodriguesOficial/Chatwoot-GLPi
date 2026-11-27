<?php
// Since GLPI 11 there is no inc/includes.php: the bootstrap already happens
// automatically via public/index.php before this script is called.

use GlpiPlugin\Chatwoot\Config as ChatwootConfig;

require_once __DIR__ . '/../src/autoload.php';

// Same check as GLPI's own configuration screens: the "config" right, plus
// a recent re-authentication (GLPI 12 asks for the password again before
// showing or changing the configuration). A page is redirected to the
// password prompt; an AJAX call is denied until the user re-authenticates.
(new \Config())->checkGlobal(UPDATE);

header('Content-Type: application/json; charset=UTF-8');

$itemtype = (string) ($_GET['itemtype'] ?? '');
$term     = (string) ($_GET['term'] ?? '');

if (!in_array($itemtype, ['Profile', 'Group', 'User', 'Entity'], true)) {
    echo json_encode([]);
    return;
}

echo json_encode(ChatwootConfig::searchTargets($itemtype, $term, 10));
