<?php

declare(strict_types=1);

namespace Tests\Support\SignIn;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Support\Api\OperationDeclarations;
use Illuminate\Support\Facades\Route;
use Tests\Support\SignIn\Invoices\ReadLinkSubject;

/**
 * A stand-in for the operations later parts give the links' scopes, registered as a route file declares
 * them: one that a pay link's and a subscriptions link's token may call for a person in its path, through
 * a permission the relationship `scopeSubject` gives: `money.invoice.mine.view`, its controller filed under
 * the tag `invoices`.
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
                CheckPermission::byPath(resource: 'invoice', alsoFor: [Relationship::ScopeSubject]),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::PayLink, TokenScope::SubscriptionsLink),
            ]);
        });
    }
}
