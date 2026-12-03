<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\People\Person;
use App\Models\People\Proof;
use App\Models\People\ProofType;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\Proofs;
use App\Services\People\ProofTypes;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The base of the tests of proofs for a lower price (docs/design.md MEM-23), on the people operations'
 * base: every step of the API layer real, the real permission function, callers named by bearer token,
 * every setting at its default. A type and a proof made for setup are made through the part's own services.
 */
abstract class ProofsTestCase extends PeopleOperationsTestCase
{
    /** What an admin who records proofs holds: seeing people, and recording, ending, reading proofs and listing their types. */
    protected const array RECORDER = [Permission::MembersPersonView, Permission::MembersProofCreate, Permission::MembersProofEnd, Permission::MembersProofView, Permission::MembersProofTypeView];

    /** What an admin who names the types holds. */
    protected const array NAMER = [Permission::MembersProofTypeView, Permission::MembersProofTypeCreate, Permission::MembersProofTypeEdit, Permission::MembersProofTypeDelete];

    /**
     * A type made through the part's service, with a name no other test uses.
     *
     * @param  ?string  $name  Its name; null for a made-up one.
     */
    protected function proofType(?string $name = null): ProofType
    {
        $made = $this->asSomeone(fn (): mixed => $this->app->make(ProofTypes::class)->create($name ?? 'Type '.$this->ids->next()->value));
        $this->assertInstanceOf(ProofType::class, $made);

        return $made;
    }

    /**
     * A proof recorded through the part's service.
     *
     * @param  Person  $person  Who showed it.
     * @param  ProofType  $type  Its type.
     * @param  Person  $recordedBy  Who recorded it.
     * @param  int  $days  How many days from today it runs out.
     */
    protected function proofOf(Person $person, ProofType $type, Person $recordedBy, int $days = 200): Proof
    {
        $proofs = $this->app->make(Proofs::class);

        return $this->asSomeone(fn (): Proof => $proofs->record($person, $type, CarbonImmutable::parse($proofs->today())->addDays($days)->format('Y-m-d'), ActedBy::person($recordedBy)));
    }

    /**
     * The path of a person's proofs.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    protected function proofsOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/proofs';
    }

    /**
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $days  How many days; below nothing for one past.
     */
    protected function dayIn(int $days): string
    {
        return CarbonImmutable::parse($this->app->make(Proofs::class)->today())->addDays($days)->format('Y-m-d');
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
