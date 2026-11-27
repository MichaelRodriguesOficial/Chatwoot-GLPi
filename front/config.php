<?php
// Since GLPI 11 there is no inc/includes.php: the bootstrap already happens
// automatically via public/index.php before this script is called.

use GlpiPlugin\Chatwoot\Config as ChatwootConfig;

require_once __DIR__ . '/../src/autoload.php';

// Same check as GLPI's own configuration screens: the "config" right, plus
// a recent re-authentication (GLPI 12 asks for the password again before
// showing or changing the configuration). A page is redirected to the
// password prompt; an AJAX call is denied until the user re-authenticates.
(new \Config())->checkGlobal(READ);
Html::header(ChatwootConfig::getTypeName(), $_SERVER['PHP_SELF'], 'config', 'plugins', 'chatwoot');
// GLPI 12 opens the tab saved in the session (the "forcetab" display option
// is no longer read), so select the Chatwoot tab before displaying.
Session::setActiveTab(\Config::class, ChatwootConfig::class . '$1');
$config = new \Config();
$config->display(['id' => \Config::getConfigIDForContext('core')]);
Html::footer();
