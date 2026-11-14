<?php

/*
 * The browser stage's addresses: the fixture address (App\Http\Controllers\Stage\RunFixture) and the
 * stand-in for a client's return address (App\Http\Controllers\Stage\ShowClientReturn). Loaded by
 * App\Providers\StageServiceProvider in the testing environment only, so in the local and production
 * environments the routes do not exist. Outside the API's group: they are in no contract, take no
 * credential and answer only the stage's own specs.
 */

declare(strict_types=1);

use App\Http\Controllers\Stage\RunFixture;
use App\Http\Controllers\Stage\ShowClientReturn;
use Illuminate\Support\Facades\Route;

Route::post('/stage/fixtures/{fixture}/{method}', RunFixture::class)
    ->where(['fixture' => '[a-z][A-Za-z0-9]*', 'method' => '[a-z][A-Za-z0-9]*']);

Route::get('/stage/clientReturns/{name}', ShowClientReturn::class)
    ->where(['name' => '[A-Za-z0-9]+']);
