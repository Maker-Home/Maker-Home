<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use App\Support\Api\ApiRouteFiles;
use Illuminate\Support\Facades\Route;
use Tests\Support\FirstParty\FrontendSignIn\KeepAndRefuseSample;
use Tests\Support\FirstParty\FrontendSignIn\LeaveNothingSample;
use Tests\Support\FirstParty\FrontendSignIn\LockProbeSample;
use Tests\Support\FirstParty\FrontendSignIn\PassOnOwnTransactionsSample;
use Tests\Support\FirstParty\FrontendSignIn\PassOnSample;
use Tests\Support\FirstParty\FrontendSignIn\ReadOwnSample;

/**
 * The sample first-party operations, registered as a route file named `frontend…` is loaded, so each
 * stands behind the first-party step as a real one would: one that takes the key alone, one that takes
 * the key alone and keeps its own transactions, one that takes the person's token beside the key, one
 * that leaves nothing in the session, one that keeps a value and refuses, and one that tries its
 * browser's lock.
 * Each declares the refusals a first-party operation answers beyond the layer's.
 */
final class FirstPartySampleOperations
{
    /** The path of the operation that takes the key alone. */
    public const string PASS_ON = '/api/v1/frontendSamples/passOns';

    /** The path of the operation that takes the key alone and keeps its own transactions. */
    public const string OWN_TRANSACTIONS = '/api/v1/frontendSamples/ownTransactions';

    /** The path of the operation that leaves nothing in the browser's session. */
    public const string LEAVE_NOTHING = '/api/v1/frontendSamples/nothings';

    /** The path of the operation that keeps a value in the browser's session and refuses. */
    public const string KEEP_AND_REFUSE = '/api/v1/frontendSamples/keptRefusals';

    /** The path of the operation that tries the lock on its browser's session while it runs. */
    public const string LOCK_PROBE = '/api/v1/frontendSamples/lockProbes';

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
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
                DeclareRefusals::using(RefusalCode::PermissionMissing),
            ]);
            Route::post('/frontendSamples/ownTransactions', PassOnOwnTransactionsSample::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::SignIn),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
                DeclareRefusals::using(RefusalCode::PermissionMissing),
                KeepsOwnTransactions::class,
            ]);
            Route::post('/frontendSamples/nothings', LeaveNothingSample::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::SignIn),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
                DeclareRefusals::using(RefusalCode::PermissionMissing),
            ]);
            Route::post('/frontendSamples/keptRefusals', KeepAndRefuseSample::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::SignIn),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
                DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::SignInNeeded),
            ]);
            Route::post('/frontendSamples/lockProbes', LockProbeSample::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::SignIn),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
                DeclareRefusals::using(RefusalCode::PermissionMissing),
            ]);
            Route::get('/frontendSamples/own', ReadOwnSample::class)->middleware([
                CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own], ownRecords: true),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
                DeclareRefusals::using(RefusalCode::SignInNeeded),
            ]);
        });
    }
}
