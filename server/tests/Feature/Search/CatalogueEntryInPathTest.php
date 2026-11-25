<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\PublicIdGenerator;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\Route as Routes;
use Tests\ApiTestCase;
use Tests\Support\Api\People\ReadSampleStatus;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\FakeActorContext;
use Tests\Support\Search\RecordsAskedAbout;

/**
 * An entry of a fixed catalogue that a path names (docs/design.md SEC-10, ADM-13): the step that asks
 * about a path's records passes it over, and still asks about a record the same path names beside it, so
 * a record that is not the caller's is answered as not found. A search's result, which its operation reads
 * for the caller, is passed over the same way, and an operation on the caller's own records alone still
 * asks about a record its path names.
 */
final class CatalogueEntryInPathTest extends ApiTestCase
{
    public function test_a_record_named_beside_an_entry_of_a_catalogue_is_still_asked_about_and_the_entry_is_not(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $callers = new ScriptedCallerIdentifier;
        $callers->accept('member', new Caller(CredentialType::Token, $ids->next(), $ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $callers);
        $person = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            Routes::get('/people/{personId}/sampleSearch/{searchGroupKey}', ReadSampleStatus::class)->middleware([
                CheckPermission::byPath(resource: 'person'),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
            ]);
        });
        $path = '/api/v1/people/'.$person->public_id.'/sampleSearch/events';

        $refusing = new RecordsAskedAbout(false);
        $this->app->instance(PermissionAnswer::class, $refusing);
        $this->callOperation('GET', $path, headers: ['Authorization' => 'Bearer member'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $reaching = new RecordsAskedAbout(true);
        $this->app->instance(PermissionAnswer::class, $reaching);
        $this->reachFromTheDouble();
        $this->callOperation('GET', $path, headers: ['Authorization' => 'Bearer member'])->assertStatus(200);

        $this->assertSame([Person::class], $refusing->asked, 'The person is asked about, and the group is not.');
        $this->assertSame([Person::class], $reaching->asked);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/sampleSearch/nothing', headers: ['Authorization' => 'Bearer member'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_an_operation_on_own_records_alone_still_asks_about_a_record_its_path_names_and_not_about_a_search_result(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $callers = new ScriptedCallerIdentifier;
        $callers->accept('member', new Caller(CredentialType::Token, $ids->next(), $ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $callers);
        $person = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            Routes::get('/people/{personId}/sampleOwnSearch/{searchGroupKey}/{resultId}', ReadSampleStatus::class)->middleware([
                CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Own], ownRecords: true),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
            ]);
        });
        $path = '/api/v1/people/'.$person->public_id.'/sampleOwnSearch/events/'.$ids->next()->value;

        $refusing = new RecordsAskedAbout(false);
        $this->app->instance(PermissionAnswer::class, $refusing);
        $this->callOperation('GET', $path, headers: ['Authorization' => 'Bearer member'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $reaching = new RecordsAskedAbout(true);
        $this->app->instance(PermissionAnswer::class, $reaching);
        $this->reachFromTheDouble();
        $this->callOperation('GET', $path, headers: ['Authorization' => 'Bearer member'])->assertStatus(200);

        $this->assertSame([Person::class], array_values(array_unique($refusing->asked)), 'The person is asked about, and the result is not.');
        $this->assertSame([Person::class], array_values(array_unique($reaching->asked)));
    }
}
