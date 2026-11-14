<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty;

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use App\Support\Api\ApiRouteFiles;
use Illuminate\Support\Facades\Route;
use Tests\Support\FirstParty\Operations\PassOnOwnTransactionsSample;
use Tests\Support\FirstParty\Operations\PassOnSample;
use Tests\Support\FirstParty\Operations\ReadOwnSample;

/**
 * The sample first-party operations, registered as a route file named `frontend…` is loaded, so each
 * stands behind the first-party step as a real one would: one that takes the key alone, one that takes
 * the key alone and keeps its own transactions, and one that takes the person's token beside the key.
 * Each declares the refusals a first-party operation answers beyond the layer's.
 */
final class FirstPartySampleOperations
{
    /** The path of the operation that takes the key alone. */
    public const string PASS_ON = '/api/v1/frontendSamples/passOns';

    /** The path of the operation that takes the key alone and keeps its own transactions. */
    public const string OWN_TRANSACTIONS = '/api/v1/frontendSamples/ownTransactions';

    /** The path of the operation that takes the person's token beside the key. */
    public const string READ_OWN = '/api/v1/frontendSamples/own';

    /**
     * Register the operations.
     */
    public static function register(): void
    {
        Route::prefix('api/v1')->middleware(ApiRouteFiles::middlewareOf('frontendSamples.php'))->group(static function (): void {
            Route::post('/frontendSamples/passOns', PassOnSample::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::SignIn),
                CheckFreshProof::using(FreshProof::None),
                CheckScope::none(),
                DeclareRefusals::using(RefusalCode::PermissionMissing),
            ]);
            Route::post('/frontendSamples/ownTransactions', PassOnOwnTransactionsSample::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::SignIn),
                CheckFreshProof::using(FreshProof::None),
                CheckScope::none(),
                DeclareRefusals::using(RefusalCode::PermissionMissing),
                KeepsOwnTransactions::class,
            ]);
            Route::get('/frontendSamples/own', ReadOwnSample::class)->middleware([
                CheckPermission::ownRecords(Permission::MembersSignInOwn),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckFreshProof::using(FreshProof::None),
                CheckScope::using(TokenScope::Everything),
                DeclareRefusals::using(RefusalCode::SignInNeeded),
            ]);
        });
    }
}
