<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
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
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\HidingPermissionAnswer;
use Tests\Support\Api\OwnPersonPermissionAnswer;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\FakeActorContext;
use Tests\Support\Permissions\People\ReadPersonSampleCard;

/**
 * A route that declares its permission by a form that names no key goes through the step for records as one that
 * names its key (docs/design.md API-10, R129, SEC-28): with today's mark that it names its path's person, a person
 * the caller may not see is answered exactly as an id that names nobody, and another person's record is not
 * found. The form's key here is a case of the catalogue today, `members.person.view`.
 */
final class PermissionFormRecordStepTest extends ApiTestCase
{
    private Person $person;

    private HidingPermissionAnswer $permissions;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $ids = $this->app->make(PublicIdGenerator::class);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->person = $this->app->make(PersonFixture::class)->person();
        $callers = new ScriptedCallerIdentifier;
        $callers->accept('member', new Caller(CredentialType::Token, $this->person->publicId(), $ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $callers);
        $this->permissions = new HidingPermissionAnswer(new OwnPersonPermissionAnswer);
        $this->app->instance(PermissionAnswer::class, $this->permissions);
        $rest = [RateLimit::using(RateLimitClass::SignedInMember), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use ($rest): void {
            Route::get('/people/{personId}/sampleCard', ReadPersonSampleCard::class)->middleware([CheckPermission::byPath(resource: 'person', namingPerson: []), ...$rest]);
            Route::get('/people/{personId}/plainSampleCard', ReadPersonSampleCard::class)->middleware([CheckPermission::byPath(resource: 'person'), ...$rest]);
        });
    }

    public function test_a_person_the_caller_may_not_see_is_answered_as_an_id_that_names_nobody(): void
    {
        $this->card('sampleCard', $this->person->public_id)->assertStatus(204);

        $this->permissions->hide($this->person->publicId(), VisibilityClass::Name);
        $hidden = $this->card('sampleCard', $this->person->public_id);
        $nobody = $this->card('sampleCard', $this->app->make(PublicIdGenerator::class)->next()->value);

        $this->assertSame($nobody->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->getContent(), $hidden->getContent(), 'A person the caller may not see is answered as nobody.');
        $this->card('plainSampleCard', $this->person->public_id)->assertStatus(204);
    }

    public function test_another_person_s_record_is_refused(): void
    {
        $other = $this->app->make(PersonFixture::class)->person();

        $this->card('sampleCard', $other->public_id)->assertStatus(403);
        $this->card('plainSampleCard', $other->public_id)->assertStatus(403);
    }

    /**
     * Read a person's sample card as the caller.
     *
     * @param  string  $operation  The last word of the path.
     * @param  string  $personId  The person's public id.
     * @return TestResponse<Response>
     */
    private function card(string $operation, string $personId): TestResponse
    {
        return $this->callOperation('GET', "/api/v1/people/{$personId}/{$operation}", headers: ['Authorization' => 'Bearer member']);
    }
}
