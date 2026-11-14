<?php

declare(strict_types=1);

namespace Tests\Support\SignIn;

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Support\Api\OperationDeclarations;
use Illuminate\Support\Facades\Route;
use Tests\Support\SignIn\LinkOperations\EndOwnLinkSession;
use Tests\Support\SignIn\LinkOperations\ReadLinkSubject;

/**
 * Stand-ins for the operations later parts give the links' scopes, registered as a route file declares
 * them: one that a pay link's and a subscriptions link's token may call for a person in its path, through
 * a permission the relationship `scopeSubject` gives, and a public one that writes a record.
 */
final class LinkSampleOperations
{
    /**
     * Register them.
     */
    public static function register(): void
    {
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            Route::get('/linkSubjects/{personId}', ReadLinkSubject::class)->middleware([
                CheckPermission::using(Permission::MoneyInvoiceView),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckFreshProof::using(FreshProof::None),
                CheckScope::using(TokenScope::PayLink, TokenScope::SubscriptionsLink),
            ]);
            Route::delete('/linkSessions/current', EndOwnLinkSession::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::PublicWriting),
                CheckFreshProof::using(FreshProof::None),
                CheckScope::none(),
            ]);
        });
    }
}
