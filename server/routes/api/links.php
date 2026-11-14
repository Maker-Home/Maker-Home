<?php

/*
 * The operations of the links tag (docs/design.md API-19, SEC-32): a single-purpose link's secret
 * exchanged for a token of its kind's scope. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Controllers\Api\Links\ExchangeSinglePurposeLink;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::post('/linkExchanges', [ExchangeSinglePurposeLink::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::LinkRefused),
    AnswerStatus::using(201),
]);
