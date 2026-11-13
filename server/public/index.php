<?php

/*
 * The server's one web entry point: the API under /api/v1 and the sign-in pages (docs/design.md API-13).
 * nginx hands every request for the server's host name to this file.
 */

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

require __DIR__.'/../vendor/autoload.php';

/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
