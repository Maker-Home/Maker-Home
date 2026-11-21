<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\IdentityCheckColumn;
use App\Services\IdentityChecks\IdentityChecks;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationChange;
use App\Support\Certifications\CertificationFacts;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * A certification can require an ID check (docs/design.md CERT-15, CERT-1, CERT-4, MEM-18): it says so
 * when it is made and changed, starting as no, and the change is audited. One that does is granted by hand
 * only to a person whose check is on record, refused otherwise naming it, and one that does not is granted
 * as before. Setting it takes nothing from anyone who holds it, and a renewal of what a person holds asks
 * nothing, while a grant after a lapse or a revocation asks again. A proof of address alone is no ID
 * check. While the migration that adds the column is pending, a
 * certification is made, changed and granted as before.
 */
final class IdentityCheckRequiredTest extends CertificationsTestCase
{
    public function test_a_certification_says_whether_it_requires_an_id_check_starting_as_no_and_a_change_is_audited(): void
    {
        $admin = $this->keeper();
        $plain = $this->certification($admin['headers']);
        $this->callOperation('GET', '/api/v1/certifications/'.$plain, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('requiresIdCheck', false);

        $made = $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Sample orientation '.$this->ids->next()->value, 'requiresIdCheck' => true], $admin['headers'])->assertStatus(201)->assertJsonPath('requiresIdCheck', true);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$plain, ['requiresIdCheck' => true], $admin['headers'])->assertStatus(200)->assertJsonPath('requiresIdCheck', true);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$made->json('id'), ['requiresIdCheck' => false], $admin['headers'])->assertStatus(200)->assertJsonPath('requiresIdCheck', false);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$plain, ['requiresIdCheck' => 'yes'], $admin['headers'])->assertStatus(400);

        $entry = DB::table('audit_entries')->where('record_type', 'certification')->where('record_public_id', $plain)->where('action', 'updated')->sole();
        $this->assertSame([$admin['person']->public_id, 'changeCertification'], [$entry->actor_person_id, $entry->operation_id]);
        $this->assertStringContainsString('"field": "requiresIdCheck", "before": false', (string) $entry->changes);
    }

    public function test_by_hand_one_that_requires_it_is_refused_without_a_check_and_granted_with_one_and_one_that_does_not_asks_nothing(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $required = $this->certification($admin['headers'], ['requiresIdCheck' => true]);
        $plain = $this->certification($admin['headers']);

        $refused = $this->grant($admin['headers'], $person, $required)->assertStatus(422)->assertJsonPath('error.code', 'identityCheckNeeded');

        $name = $this->stored(Certification::class)->where('public_id', $required)->sole()->name;
        $this->assertSame([['id' => $required, 'name' => $name]], ApiTestCase::withoutTags($refused->json('error.certifications')));
        $this->assertStringContainsString('ID must be checked', (string) $refused->json('error.message'));
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count(), 'Nothing is granted.');
        $this->grant($admin['headers'], $person, $plain)->assertStatus(200);
        $this->checked($person, $admin['person']);
        $this->grant($admin['headers'], $person, $required)->assertStatus(200)->assertJsonPath('certification.id', $required);
    }

    public function test_setting_it_takes_nothing_from_holders_a_renewal_asks_nothing_and_a_grant_after_a_lapse_asks_again(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers'], ['validityDays' => 30, 'renewalOpensDays' => 10, 'renewableDaysAfterExpiry' => 10, 'renewalMethods' => ['grant']]);
        $first = $this->grant($admin['headers'], $person, $id)->assertStatus(200);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, ['requiresIdCheck' => true], $admin['headers'])->assertStatus(200);

        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$first->json('id'), headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'current')->assertJsonPath('revocation', null);
        $this->travel(25)->days();
        $admin = $this->keeper();
        $this->grant($admin['headers'], $person, $id)->assertStatus(200)->assertJsonPath('id', $first->json('id'))->assertJsonPath('lastGrant.periodStartsOn', $this->day(5));
        $this->travel(60)->days();
        $admin = $this->keeper();
        $this->grant($admin['headers'], $person, $id)->assertStatus(422)->assertJsonPath('error.code', 'identityCheckNeeded');
    }

    public function test_a_check_of_an_address_alone_is_no_id_check(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $required = $this->certification($admin['headers'], ['requiresIdCheck' => true]);
        $this->assertInstanceOf(IdentityCheck::class, $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::ProofOfAddress, ActedBy::person($admin['person'])));

        $this->grant($admin['headers'], $person, $required)->assertStatus(422)->assertJsonPath('error.code', 'identityCheckNeeded');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->checked($person, $admin['person']);
        $this->grant($admin['headers'], $person, $required)->assertStatus(200);
    }

    public function test_a_grant_after_a_revocation_asks_again(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers']);
        $first = $this->grant($admin['headers'], $person, $id)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, ['requiresIdCheck' => true], $admin['headers'])->assertStatus(200);

        $this->callOperationFromRead('PUT', '/api/v1/certificationHoldings/'.$first->json('id').'/revocation', ['reason' => 'Ran the saw without its guard.'], $admin['headers'])->assertStatus(200);

        $this->grant($admin['headers'], $person, $id)->assertStatus(422)->assertJsonPath('error.code', 'identityCheckNeeded');
        $this->checked($person, $admin['person']);
        $this->grant($admin['headers'], $person, $id)->assertStatus(200)->assertJsonPath('state', 'current');
    }

    public function test_while_its_column_is_pending_a_certification_is_made_changed_and_granted_as_before(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE certifications DROP COLUMN requires_id_check');
            });
            $this->app->instance(IdentityCheckColumn::class, new IdentityCheckColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(Certifications::class);
            $certifications = $this->app->make(Certifications::class);

            $made = $certifications->create(new CertificationFacts('Sample pending '.$this->ids->next()->value, '', null, null, 30, 30, [], null, null, true, true));
            $changed = $certifications->change($made, new CertificationChange(requiresIdCheck: true, description: 'Changed.'));
            $this->assertInstanceOf(Certification::class, $changed);
            $this->callOperation('GET', '/api/v1/certifications/'.$made->public_id, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('requiresIdCheck', false)->assertJsonPath('description', 'Changed.');
            $this->grant($admin['headers'], $person, $made->public_id)->assertStatus(200);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Record that a person's ID was checked, as the identity checks part records it.
     *
     * @param  Person  $person  Whose.
     * @param  Person  $by  Who checked.
     */
    private function checked(Person $person, Person $by): void
    {
        $this->assertInstanceOf(IdentityCheck::class, $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::DrivingLicense, ActedBy::person($by)));
    }
}
