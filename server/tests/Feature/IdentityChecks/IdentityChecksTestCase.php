<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Http\Requests\IdentityChecks\RecordIdentityCheckRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\People\PeopleOperationsTestCase;

/**
 * The base of the identity checks part's tests, on the people operations' base: every step of the API
 * layer real, the real permission function, callers named by bearer token, every setting at its default.
 * A check made for setup is recorded through the part's own service. An admin of the members area
 * carries the identity check permissions by name as each starting role at that level does: recording and
 * reading at edit and above, reading at view.
 */
abstract class IdentityChecksTestCase extends PeopleOperationsTestCase
{
    /**
     * Call an operation, as the base class does, forgetting the part's form requests after it.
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
        $this->app->forgetInstance(RecordIdentityCheckRequest::class);
        $this->app->forgetInstance(PagedListRequest::class);

        return $response;
    }

    /**
     * A check recorded through the part's service.
     *
     * @param  Person  $person  Whose document it was.
     * @param  Person  $checkedBy  Who looked at it.
     * @param  IdentityDocumentType  $type  The type of document.
     */
    protected function checkOf(Person $person, Person $checkedBy, IdentityDocumentType $type = IdentityDocumentType::DrivingLicense): IdentityCheck
    {
        return $this->asSomeone(fn (): IdentityCheck => $this->app->make(IdentityChecks::class)->record($person, $type, ActedBy::person($checkedBy)));
    }

    /**
     * The path of a person's checks.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    protected function checksOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/identityChecks';
    }

    /**
     * An integration key given some permissions.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    protected function key(array $permissions): array
    {
        $maker = $this->admin();
        $made = $this->asSomeone(fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, $permissions, null, null, $maker->publicId())));
        $token = $this->ids->next()->value;
        $this->callers->accept($token, new Caller(CredentialType::IntegrationKey, integrationKeyId: $made->key->publicId()));

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * A person who holds a role with a level in the members area, the identity check permissions that
     * level's starting roles carry by name, and the permissions given apart.
     *
     * @param  Level  $members  The level in the members area.
     * @param  list<Permission>  $apart  The other permissions apart.
     */
    #[\Override]
    protected function staff(Level $members, array $apart = []): Person
    {
        $checks = match (true) {
            $members->includes(Level::Edit) => [Permission::MembersIdentityCheckRecord, Permission::MembersIdentityCheckView],
            $members->includes(Level::View) => [Permission::MembersIdentityCheckView],
            default => [],
        };

        return parent::staff($members, [...$checks, ...$apart]);
    }
}
