<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\People\Affiliation;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\Affiliations;
use App\Services\People\AffiliationTypes;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The base of the tests of affiliations for a lower price (docs/design.md MEM-23), on the people operations'
 * base: every step of the API layer real, the real permission function, callers named by bearer token,
 * every setting at its default. A type and an affiliation made for setup are made through the part's own services.
 */
abstract class AffiliationsTestCase extends PeopleOperationsTestCase
{
    /** What an admin who records affiliations holds: seeing people, and recording, ending, reading affiliations and listing their types. */
    protected const array RECORDER = [Permission::MembersPersonView, Permission::MembersAffiliationCreate, Permission::MembersAffiliationEnd, Permission::MembersAffiliationView, Permission::MembersAffiliationTypeView];

    /** What an admin who names the types holds. */
    protected const array NAMER = [Permission::MembersAffiliationTypeView, Permission::MembersAffiliationTypeCreate, Permission::MembersAffiliationTypeEdit, Permission::MembersAffiliationTypeDelete];

    /**
     * A type made through the part's service, with a name no other test uses.
     *
     * @param  ?string  $name  Its name; null for a made-up one.
     */
    protected function affiliationType(?string $name = null): AffiliationType
    {
        $made = $this->asSomeone(fn (): mixed => $this->app->make(AffiliationTypes::class)->create($name ?? 'Type '.$this->ids->next()->value));
        $this->assertInstanceOf(AffiliationType::class, $made);

        return $made;
    }

    /**
     * An affiliation recorded through the part's service.
     *
     * @param  Person  $person  Who holds it.
     * @param  AffiliationType  $type  Its type.
     * @param  Person  $recordedBy  Who recorded it.
     * @param  int  $days  How many days from today it runs out.
     */
    protected function affiliationOf(Person $person, AffiliationType $type, Person $recordedBy, int $days = 200): Affiliation
    {
        $affiliations = $this->app->make(Affiliations::class);

        return $this->asSomeone(fn (): Affiliation => $affiliations->record($person, $type, CarbonImmutable::parse($affiliations->today())->addDays($days)->format('Y-m-d'), ActedBy::person($recordedBy)));
    }

    /**
     * The path of a person's affiliations.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    protected function affiliationsOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/affiliations';
    }

    /**
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $days  How many days; below nothing for one past.
     */
    protected function dayIn(int $days): string
    {
        return CarbonImmutable::parse($this->app->make(Affiliations::class)->today())->addDays($days)->format('Y-m-d');
    }

    /**
     * An integration key given some permissions, made by a person.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @param  ?Person  $maker  Who makes it; null for the admin.
     * @return array<string, string> The header that presents it.
     */
    protected function key(array $permissions, ?Person $maker = null): array
    {
        $maker ??= $this->admin();
        $made = $this->asSomeone(fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, $permissions, null, null, $maker->publicId())));
        $token = $this->ids->next()->value;
        $this->callers->accept($token, new Caller(CredentialType::IntegrationKey, integrationKeyId: $made->key->publicId()));

        return ['Authorization' => 'Bearer '.$token];
    }
}
