<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\Registrations\CreatePersonSignatureRequestRequest;
use App\Models\Agreements\Agreement;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\SignatureRequest;
use App\Services\Agreements\AgreementBook;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Agreements\NewAgreement;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of a signature request made for a person at onboarding (docs/design.md MEM-22,
 * AGR-6): an agreement nobody has signed yet, an adult who has not signed it, and an admin who holds a
 * starting role that records paper signatures, with the calls the tests press, read and sign by.
 */
abstract class PersonSignatureRequestsTestCase extends SignatureRequestsTestCase
{
    /** The agreement the requests ask, which nobody has signed yet. */
    protected Agreement $agreement;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $made = DB::transaction(fn (): Agreement|Refusal => $this->app->make(AgreementBook::class)->create(new NewAgreement('agreement'.bin2hex(random_bytes(5)), 'Membership agreement', 'The agreement text.', false, null)));
        $this->assertInstanceOf(Agreement::class, $made);
        $this->agreement = $made;
    }

    /**
     * Call an operation, as the base class does, forgetting the form request of making one for a person.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(CreatePersonSignatureRequestRequest::class);

        return $response;
    }

    /**
     * A person signed in with a second factor proven, who holds one starting role, made under a name of
     * the test's own.
     *
     * @param  string  $name  The starting role's name.
     * @return array{0: Person, 1: array<string, string>} The person, and the headers that name them.
     */
    protected function holding(string $name): array
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);
        $starting = array_values(array_filter(StartingRoles::all(), static fn (RoleDefinition $role): bool => $role->name === $name))[0];
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition($name.' '.$this->ids->next()->value, $starting->levels, $starting->permissionsApart));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($made['person'], $role, null, ActedBy::system()));

        return [$made['person'], $made['headers']];
    }

    /**
     * An admin of the starting role Membership, and an adult with an address who has not signed the
     * agreement.
     *
     * @return array{admin: Person, as: array<string, string>, person: Person}
     */
    protected function onboarding(): array
    {
        [$admin, $as] = $this->holding(StartingRoles::MEMBERSHIP);

        return ['admin' => $admin, 'as' => $as, 'person' => $this->people->withSignIn()];
    }

    /**
     * Press Show code, or Email the link, for a person at onboarding.
     *
     * @param  Person|string  $person  The person, or an id.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $body  The body, the agreement's key added where it names none.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @return TestResponse<Response>
     */
    protected function pressFor(Person|string $person, array $as, array $body = ['delivery' => 'code'], ?string $key = null): TestResponse
    {
        $id = $person instanceof Person ? $person->public_id : $person;

        return $this->callOperation('POST', '/api/v1/people/'.$id.'/signatureRequests', ['agreementKey' => $this->agreement->key, ...$body], [...$as, 'Idempotency-Key' => $key ?? 'person-sign-'.$this->unknownId()->value]);
    }

    /**
     * Press Email the link for a person at onboarding.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $typed  An address typed in place of the one on record; null for none.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @return TestResponse<Response>
     */
    protected function emailFor(Person $person, array $as, ?string $typed = null, ?string $key = null): TestResponse
    {
        return $this->pressFor($person, $as, ['delivery' => 'email', ...($typed === null ? [] : ['email' => $typed])], $key);
    }

    /**
     * Sign the agreement through a request made for a person, as anyone, with its current version.
     *
     * @param  TestResponse<Response>  $made  The answer of the press that made it.
     * @param  array<string, mixed>  $more  More of the body, or fields in place of the usual ones.
     * @param  array<string, string>  $as  The caller's headers; none for anyone.
     * @return TestResponse<Response>
     */
    protected function signFor(TestResponse $made, array $more = [], array $as = []): TestResponse
    {
        $version = $this->app->make(AgreementBook::class)->currentVersions([$this->agreement])[$this->agreement->id];
        $body = ['secret' => (string) $made->json('secret'), 'agreementKey' => $this->agreement->key, 'versionNumber' => $version->number, 'nameAsSigned' => 'Sample Signer', ...$more];

        return $this->callOperation('POST', '/api/v1/signatureRequests/'.$made->json('id').'/agreementSignatures', $body, [...$as, 'Idempotency-Key' => 'sign-'.$this->unknownId()->value]);
    }

    /**
     * A request as it is stored, by the answer of the press that made it.
     *
     * @param  TestResponse<Response>  $made  The answer.
     */
    protected function storedRequest(TestResponse $made): SignatureRequest
    {
        return $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
    }
}
