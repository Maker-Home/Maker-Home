<?php

/*
 * The operations of the frontendProof tag (docs/design.md SEC-59, API-13, D200): a fresh proof begun,
 * given, sent as a link, its link opened and pressed, in one dialog on a first-party frontend, by the
 * browser signed in to the session the person's token names. Loaded under /api/v1 in the api group and,
 * by its name, behind the first-party step. Those that check a secret keep their own transactions, so a
 * guess counted stays counted when the call is refused; so does sending a link, which is sent outside
 * any transaction.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\FrontendProof\BeginFreshProof;
use App\Http\Controllers\Api\FrontendProof\GiveFreshProof;
use App\Http\Controllers\Api\FrontendProof\GiveFreshProofByLink;
use App\Http\Controllers\Api\FrontendProof\OpenFreshProofLink;
use App\Http\Controllers\Api\FrontendProof\SendFreshProofLink;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

// Each acts on a proof of the caller's own sign-in session: one asked by the call, or one its path names.
$own = static fn (bool $pathNamesProof): array => [
    $pathNamesProof ? CheckPermission::using(Permission::MembersSignInOwn) : CheckPermission::ownRecords(Permission::MembersSignInOwn),
    RateLimit::using(RateLimitClass::SignIn),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
];

Route::post('/frontendProofs', [BeginFreshProof::class, '__invoke'])->middleware([
    ...$own(false),
    DeclareRefusals::using(RefusalCode::NoProofAsked),
]);
Route::post('/frontendProofs/openedLinks', [OpenFreshProofLink::class, '__invoke'])->middleware([
    ...$own(false),
    DeclareRefusals::using(RefusalCode::LinkNotWorking),
]);
Route::post('/frontendProofs/linkPresses', [GiveFreshProofByLink::class, '__invoke'])->middleware([
    ...$own(false),
    DeclareRefusals::using(RefusalCode::LinkNotWorking),
    KeepsOwnTransactions::class,
]);
Route::post('/frontendProofs/{freshProofId}/answers', [GiveFreshProof::class, '__invoke'])->middleware([
    ...$own(true),
    DeclareRefusals::using(RefusalCode::PasswordTooShort),
    KeepsOwnTransactions::class,
]);
Route::post('/frontendProofs/{freshProofId}/links', [SendFreshProofLink::class, '__invoke'])->middleware([
    ...$own(true),
    DeclareRefusals::using(RefusalCode::LinkNotWorking),
    KeepsOwnTransactions::class,
    AnswerStatus::using(202),
]);
