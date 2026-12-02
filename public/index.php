<?php

declare(strict_types=1);

use SecDesk\Application;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$app = new Application($root);
$app->run();
