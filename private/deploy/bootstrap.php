<?php
declare(strict_types=1);

// A deployed site can keep its existing backend and data outside this checkout.
$backend = $_SERVER['PRIVATE_AI_PROJECT_ROOT'] ?? dirname(__DIR__);
require $backend . '/app/Bootstrap.php';
