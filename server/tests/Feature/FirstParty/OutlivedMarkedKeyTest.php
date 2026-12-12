<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use App\Contracts\People\PersonRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Refusal;
use Database\Fixtures\PersonFixture;
use Tests\Support\FirstParty\FirstPartySampleOperations;

/**
 * A first-party frontend's key that has outlived its maker still passes the first-party step
 * (docs/design.md API-22, API-17, R276): its maker suspended, or their role ended, it has outlived them
 * and goes on signing people in, so that nobody is locked out of signing in when an admin leaves. Each
 * case calls an operation that is first-party only through the key, which the step lets through only for
 * a key that holds the mark.
 */
final class OutlivedMarkedKeyTest extends FirstPartyTestCase
{
    public function test_a_marked_key_whose_maker_is_suspended_still_passes_the_first_party_step(): void
    {
        $maker = $this->maker();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($maker, 'A test of a key outliving its maker', ActedBy::person($this->anotherSystemAdmin())));

        $this->assertOutlivedAndPasses();
    }

    public function test_a_marked_key_whose_makers_role_ended_still_passes_the_first_party_step(): void
    {
        $maker = $this->maker();
        $by = $this->anotherSystemAdmin();
        $grant = $this->app->make(RoleGrantReader::class)->current()->where('person_id', $maker->id)->firstOrFail();
        $this->assertTrue($this->app->make(RoleGrantService::class)->end($grant, ActedBy::person($by)));

        $this->assertOutlivedAndPasses();
    }

    /**
     * The frontend key's maker.
     */
    private function maker(): Person
    {
        $maker = $this->app->make(PersonRepository::class)->find($this->frontend->key->made_by_person);
        $this->assertInstanceOf(Person::class, $maker);

        return $maker;
    }

    /**
     * Another system admin, so the maker is not the last one.
     */
    private function anotherSystemAdmin(): Person
    {
        $person = $this->app->make(PersonFixture::class)->person(40);
        $this->app->make(SystemAdmins::class)->grant($person);

        return $person;
    }

    /**
     * The key has outlived its maker, holds the mark still, and a first-party operation passes through it.
     */
    private function assertOutlivedAndPasses(): void
    {
        $standing = $this->app->make(IntegrationKeyService::class)->getStatus($this->frontend->key->refresh());
        $this->assertTrue($standing->outlivesMaker);
        $this->assertContains(Permission::SystemSignInPass, $standing->granted);

        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(200);
    }
}
