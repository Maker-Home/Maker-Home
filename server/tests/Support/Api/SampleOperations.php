<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Tests\Support\Api\Operations\ChangeSample;
use Tests\Support\Api\Operations\ReadSample;
use Tests\Support\Api\Operations\ReadSampleStatus;
use Tests\Support\Api\Operations\RemoveSample;

/**
 * The sample operations, registered as a part registers its own: routes declared as a route file
 * declares them, under `/api/v1` in the `api` group, and the resolver of `sampleId`.
 */
final class SampleOperations
{
    /**
     * Register the operations and the sample book on an application.
     *
     * @param  Application  $app  The test's application.
     */
    public static function register(Application $app): SampleBook
    {
        $book = new SampleBook;
        $app->instance(SampleBook::class, $book);
        $app->make(PathRecords::class)->register('sampleId', static fn (): SamplePathResolver => new SamplePathResolver($book));

        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            Route::get('/samples/{sampleId}', ReadSample::class)->middleware([
                CheckPermission::using(Permission::MembersPersonView),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink),
            ]);
            Route::post('/samples/{sampleId}/changes', ChangeSample::class)->middleware([
                CheckPermission::using(Permission::MembersPersonUpdate),
                RateLimit::using(RateLimitClass::Admin),
                CheckReauthentication::using(Reauthentication::Recent),
                CheckScope::using(TokenScope::Everything),
                KeepIdempotency::class,
                DeclareRefusals::using(RefusalCode::InChargeElsewhere),
                AnswerStatus::using(201),
            ]);
            Route::delete('/samples/{sampleId}', RemoveSample::class)->middleware([
                CheckPermission::using(Permission::MembersPersonUpdate),
                RateLimit::using(RateLimitClass::Admin),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
                ChangesCredentials::using(CredentialChange::Password),
            ]);
            Route::get('/sampleStatus', ReadSampleStatus::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::PublicReading),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
            ]);
        });

        return $book;
    }
}
