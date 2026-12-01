<?php
defined('APP_ROOT') || exit;
require_once APP_ROOT . '/modules/projects/shows/_operation_sessions.php';
redirect('operations/' . projects_operation_default_steps()[0]);
