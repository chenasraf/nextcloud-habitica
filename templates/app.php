<?php

use OCA\Habitica\AppInfo\Application;
use OCP\Util;

/* @var array $_ */
$script = $_['script'];
Util::addScript(Application::APP_ID, Application::JS_DIR . "/habitica-$script");
Util::addStyle(Application::APP_ID, Application::CSS_DIR . '/habitica-style');
?>
<div id="habitica-app"></div>
