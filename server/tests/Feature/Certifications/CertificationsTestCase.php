<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Certifications\ChangeCertificationRequest;
use App\Http\Requests\Certifications\CreateCertificationRequest;
use App\Http\Requests\Certifications\GrantCertificationRequest;
use App\Http\Requests\Certifications\ListCertificationHoldingsRequest;
use App\Http\Requests\Certifications\ListCertificationsRequest;
use App\Http\Requests\Certifications\RevokeCertificationHoldingRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Permissions\GrantLimit;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\ProgramFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Areas\AreasTestCase;

/**
 * The base of the certifications part's operation tests, on the tools and areas part's base, every step
 * real and the hooks recorded as that base records them: an admin who defines, grants and revokes certifications everywhere, an
 * area's steward and an instructor for one program whose roles are limited, and helpers that make
 * certifications and grant them through the operations.
 */
abstract class CertificationsTestCase extends AreasTestCase
{
    protected PersonFixture $people;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->people = $this->app->make(PersonFixture::class);
    }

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
        foreach ([PagedListRequest::class, ListCertificationsRequest::class, CreateCertificationRequest::class, ChangeCertificationRequest::class, ListCertificationHoldingsRequest::class, GrantCertificationRequest::class, RevokeCertificationHoldingRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in who keeps certifications everywhere: every permission of access and certifications,
     * and seeing people. Each call gives the person a role of its own, so a person signed in again after the
     * clock moved keeps what they held.
     *
     * @param  ?Person  $person  Who signs in; a new person when null.
     * @return array{person: Person, headers: array<string, string>}
     */
    protected function keeper(?Person $person = null): array
    {
        $signedIn = $this->callers->admin($person);
        $this->grantPermissions($signedIn['person'], [...self::everyPermissionOf([Area::Access, Area::Certifications]), Permission::MembersPersonView, Permission::MembersPersonListView]);

        return ['person' => $signedIn['person'], 'headers' => $signedIn['headers']];
    }

    /**
     * A person signed in whose role, holding the permissions given (by default every permission of
     * certifications), is limited to one record, and who holds a second role, seeing people, with no limit: a
     * limited holding gives no permission over people, so it is the second that shows them the names of the
     * people they grant to (PRM-5, R129).
     *
     * @param  HoldingLimitType  $type  The type of record.
     * @param  string  $recordId  The record's id.
     * @param  ?list<Permission>  $permissions  The limited role's permissions; null for every one of certifications.
     * @param  bool  $seesPeople  Whether the second role is given.
     * @return array{person: Person, headers: array<string, string>}
     */
    protected function limited(HoldingLimitType $type, string $recordId, ?array $permissions = null, bool $seesPeople = true): array
    {
        $signedIn = $this->callers->admin();
        $this->grantPermissions($signedIn['person'], $permissions ?? self::everyPermissionOf([Area::Certifications]), new GrantLimit($type, $recordId));
        if ($seesPeople) {
            $this->grantPermissions($signedIn['person'], [Permission::MembersPersonView, Permission::MembersPersonListView]);
        }

        return ['person' => $signedIn['person'], 'headers' => $signedIn['headers']];
    }

    /**
     * Define a certification through the operation.
     *
     * @param  array<string, string>  $as  The headers of who defines it.
     * @param  array<string, mixed>  $fields  Its fields beside a name of its own.
     * @return string Its id.
     */
    protected function certification(array $as, array $fields = []): string
    {
        return (string) $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Certification '.$this->ids->next()->value, ...$fields], $as)->assertStatus(201)->json('id');
    }

    /**
     * Grant a person a certification through the operation.
     *
     * @param  array<string, string>  $as  The headers of who grants it.
     * @param  Person|string  $person  The person, or an id in their place.
     * @param  string  $certificationId  The certification.
     * @return TestResponse<Response>
     */
    protected function grant(array $as, Person|string $person, string $certificationId): TestResponse
    {
        return $this->callOperation('POST', $this->holdingsOf($person), ['certificationId' => $certificationId, 'note' => 'Checked one to one at the machine.'], $as);
    }

    /**
     * The path of a person's holdings.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    protected function holdingsOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/certificationHoldings';
    }

    /**
     * A program made through the programs part's own fixture.
     *
     * @return string Its id.
     */
    protected function program(): string
    {
        return $this->app->make(ProgramFixture::class)->forMembers()->public_id;
    }

    /**
     * Today as the organization counts it, `Y-m-d`, some days on.
     *
     * @param  int  $offset  How many days on; negative for before.
     */
    protected function day(int $offset = 0): string
    {
        return $this->app->make(MembershipDays::class)->dayOf(now()->addDays($offset));
    }
}
