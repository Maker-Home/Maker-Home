<?php

/*
 * The browser stage's fixture address (App\Http\Controllers\Stage\RunFixture). Loaded by
 * App\Providers\StageServiceProvider in the testing environment only, so in the local and production
 * environments the route does not exist. Outside the API's group: it is in no contract, takes no
 * credential and answers only the stage's own specs.
 */

declare(strict_types=1);

use App\Http\Controllers\Stage\RunFixture;
use Illuminate\Support\Facades\Route;

Route::post('/stage/fixtures/{fixture}/{method}', RunFixture::class)
    ->where(['fixture' => '[a-z][A-Za-z0-9]*', 'method' => '[a-z][A-Za-z0-9]*']);
