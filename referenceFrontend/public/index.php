<?php

/*
 * The frontend's one web entry point: the public pages, the portal and the admin screens
 * (docs/design.md D138). nginx hands every request for the frontend's host name to this file, and
 * serves public/assets/ itself.
 */

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

require __DIR__.'/../vendor/autoload.php';

/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
