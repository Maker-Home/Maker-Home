<?php

/*
 * A route file whose name makes every operation in it first-party only, for the route walk's own test:
 * its routes declare the four and nothing more, and are loaded under the first-party declaration.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Support\Api\OperationDeclarations;
use Illuminate\Support\Facades\Route;
use Tests\Support\Api\DeclarationSamples\FrontendDeclared\ReadSampleSignIn;
use Tests\Support\Api\DeclarationSamples\FrontendDeclared\SignInWithSample;

Route::get('/sampleSignIns', ReadSampleSignIn::class)->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/sampleSignIns', SignInWithSample::class)->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    OperationDeclarations::KEEPS_OWN_TRANSACTIONS,
]);
