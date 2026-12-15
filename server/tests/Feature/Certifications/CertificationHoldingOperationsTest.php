<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\HookName;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use Illuminate\Support\Facades\DB;

/**
 * Granting by hand, renewing and revoking a certification (docs/design.md CERT-4, CERT-6, CERT-7, CERT-9,
 * CERT-13, SEC-59): a grant behind a recent reauthentication starts a holding whose period starts today,
 * with the note, who granted it, a hook and a line in the trail; a second grant while it is current is
 * refused, and once it is due or expired renews it from the day after the old period ends; after a lapse
 * it starts again that day. A certification a program grants is granted by hand too; one not renewed by a new grant and one
 * deleted are refused. A revocation records who, when and why, is answered as it is when repeated, and the
 * next grant starts a new holding. A repeat with the same idempotency key grants once, and a field not
 * declared or a blank note is refused.
 */
final class CertificationHoldingOperationsTest extends CertificationsTestCase
{
    public function test_a_grant_behind_a_recent_reauthentication_starts_a_holding_from_today_with_its_note(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers'], ['validityDays' => 365, 'renewalOpensDays' => 30, 'renewableDaysAfterExpiry' => 60]);
        $this->reauthentications->given = false;
        $this->grant($admin['headers'], $person, $id)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->reauthentications->given = true;

        $granted = $this->grant($admin['headers'], $person, $id);

        $granted->assertStatus(200)->assertJsonPath('person.id', $person->public_id)->assertJsonPath('certification.id', $id)->assertJsonPath('state', 'current')
            ->assertJsonPath('validFrom', $this->day())->assertJsonPath('validUntil', $this->day(364))->assertJsonPath('renewableFrom', $this->day(335))->assertJsonPath('renewableUntil', $this->day(424))
            ->assertJsonPath('lastGrant.method', 'hand')->assertJsonPath('lastGrant.grantedBy.id', $admin['person']->public_id)->assertJsonPath('lastGrant.note', 'Checked one to one at the machine.')
            ->assertJsonPath('lastGrant.periodStartsOn', $this->day())->assertJsonPath('revocation', null);
        $this->assertSame('no-store', $granted->headers->get('Cache-Control'));
        $holdingId = (string) $granted->json('id');
        $this->assertSame([[
            'personId' => $person->public_id,
            'certificationId' => $id,
            'certificationHoldingId' => $holdingId,
            'certificationGrantId' => $granted->json('lastGrant.id'),
            'method' => 'hand',
            'renewal' => false,
            'periodStartsOn' => $this->day(),
        ]], $this->announced(HookName::CertificationGranted));
        $entry = DB::table('audit_entries')->where('record_type', 'certificationGrant')->where('record_public_id', $granted->json('lastGrant.id'))->sole();
        $this->assertSame([$admin['person']->public_id, 'grantCertification', 'created'], [$entry->actor_person_id, $entry->operation_id, $entry->action]);
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holdingId, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'current');
    }

    public function test_a_holder_still_current_is_refused_and_one_due_renews_from_the_day_after_the_old_period_ends(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers'], ['validityDays' => 30, 'renewalOpensDays' => 10, 'renewableDaysAfterExpiry' => 10, 'renewalMethods' => ['grant']]);
        $first = $this->grant($admin['headers'], $person, $id)->assertStatus(200);
        $this->grant($admin['headers'], $person, $id)->assertStatus(409)->assertJsonPath('error.code', 'certificationHeld')
            ->assertJsonPath('error.message', 'This person holds this certification already. It can be granted again once its renewal opens.');
        $this->travel(25)->days();
        $admin = $this->keeper();

        $renewed = $this->grant($admin['headers'], $person, $id);

        $renewed->assertStatus(200)->assertJsonPath('id', $first->json('id'))->assertJsonPath('state', 'current')->assertJsonPath('validFrom', $this->day(5))->assertJsonPath('validUntil', $this->day(34))
            ->assertJsonPath('lastGrant.periodStartsOn', $this->day(5));
        $this->assertSame(true, $this->announced(HookName::CertificationGranted)[1]['renewal']);
        $grants = $this->callOperation('GET', '/api/v1/certificationHoldings/'.$first->json('id').'/grants', headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([$renewed->json('lastGrant.id'), $first->json('lastGrant.id')], $this->ids($grants), 'The grants are listed newest first.');
        $this->assertSame(2, $this->stored(CertificationGrant::class)->whereIn('certification_holding_id', $this->stored(CertificationHolding::class)->where('person_id', $person->id)->pluck('id'))->count());
    }

    public function test_an_expired_holding_renews_from_the_day_after_it_ended_and_a_lapsed_one_starts_again_today(): void
    {
        $admin = $this->keeper();
        $late = $this->people->person();
        $lapsed = $this->people->person();
        $id = $this->certification($admin['headers'], ['validityDays' => 30, 'renewalOpensDays' => 10, 'renewableDaysAfterExpiry' => 10, 'renewalMethods' => ['grant']]);
        $this->grant($admin['headers'], $late, $id)->assertStatus(200);
        $this->grant($admin['headers'], $lapsed, $id)->assertStatus(200);
        $this->travel(35)->days();
        $admin = $this->keeper();
        $this->callOperation('GET', $this->holdingsOf($late), headers: $admin['headers'])->assertStatus(200)->assertJsonPath('items.0.state', 'expired');
        $this->grant($admin['headers'], $late, $id)->assertStatus(200)->assertJsonPath('validFrom', $this->day(-5))->assertJsonPath('state', 'current');
        $this->travel(6)->days();
        $admin = $this->keeper();
        $this->callOperation('GET', $this->holdingsOf($lapsed), headers: $admin['headers'])->assertStatus(200)->assertJsonPath('items.0.state', 'lapsed');

        $this->grant($admin['headers'], $lapsed, $id)->assertStatus(200)->assertJsonPath('validFrom', $this->day())->assertJsonPath('validUntil', $this->day(29));

        $this->assertSame(false, $this->announced(HookName::CertificationGranted)[3]['renewal'], 'A grant after a lapse is no renewal.');
    }

    public function test_a_certification_granted_by_a_program_is_granted_by_hand_too_and_one_not_renewed_so_and_one_deleted_are_refused(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $byClass = $this->certification($admin['headers'], ['programId' => $this->program()]);
        $byProgram = $this->certification($admin['headers'], ['validityDays' => 20, 'renewalOpensDays' => 5, 'renewalMethods' => ['program']]);
        $forever = $this->certification($admin['headers']);
        $deleted = $this->certification($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$deleted, headers: $admin['headers'])->assertStatus(200);

        $this->grant($admin['headers'], $person, $byClass)->assertStatus(200);
        $this->grant($admin['headers'], $person, $deleted)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->grant($admin['headers'], $person, $forever)->assertStatus(200)->assertJsonPath('validUntil', null)->assertJsonPath('renewableUntil', null);
        $this->grant($admin['headers'], $person, $forever)->assertStatus(409)->assertJsonPath('error.message', 'This person holds this certification already, and it does not expire.');
        $this->grant($admin['headers'], $person, $byProgram)->assertStatus(200);
        $this->travel(17)->days();
        $admin = $this->keeper();
        $this->grant($admin['headers'], $person, $byProgram)->assertStatus(422)->assertJsonPath('error.code', 'renewalMethodNotAllowed');

        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $this->stored(Certification::class)->where('public_id', $byClass)->value('id'))->count());
    }

    public function test_a_revocation_records_who_when_and_why_and_the_next_grant_starts_a_new_holding(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers'], ['validityDays' => 365]);
        $holdingId = (string) $this->grant($admin['headers'], $person, $id)->assertStatus(200)->json('id');
        $path = '/api/v1/certificationHoldings/'.$holdingId.'/revoke';

        $revoked = $this->callOperationFromRead('POST', $path, ['reason' => 'Ran the saw without its guard.'], $admin['headers']);

        $revoked->assertStatus(200)->assertJsonPath('state', 'revoked')->assertJsonPath('revocation.reason', 'Ran the saw without its guard.')->assertJsonPath('revocation.revokedBy.id', $admin['person']->public_id);
        $this->assertSame([['personId' => $person->public_id, 'certificationId' => $id, 'certificationHoldingId' => $holdingId]], $this->announced(HookName::CertificationRevoked));
        $again = $this->callOperationFromRead('POST', $path, ['reason' => 'A second reason.'], $admin['headers'])->assertStatus(200);
        $this->assertSame([$revoked->json('revocation')], [$again->json('revocation')], 'A holding revoked already is answered as it is.');
        $this->assertCount(1, $this->announced(HookName::CertificationRevoked));
        $next = $this->grant($admin['headers'], $person, $id)->assertStatus(200)->assertJsonPath('state', 'current');
        $this->assertNotSame($holdingId, $next->json('id'));
        $listed = $this->callOperation('GET', $this->holdingsOf($person), headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([$next->json('id'), $holdingId], $this->ids($listed), 'The newest holding of a certification comes first.');
        $this->callOperationFromRead('POST', $path, [], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
    }

    public function test_a_repeat_grants_once_and_an_undeclared_field_or_a_blank_note_is_refused(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers']);
        $headers = [...$admin['headers'], 'Idempotency-Key' => 'sample-grant-'.$this->ids->next()->value];
        $body = ['certificationId' => $id, 'note' => 'Checked.'];

        $this->callOperation('POST', $this->holdingsOf($person), [...$body, 'method' => 'import'], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['method']]]);
        $this->callOperation('POST', $this->holdingsOf($person), ['certificationId' => $id, 'note' => ''], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['note']]]);
        $this->callOperation('GET', $this->holdingsOf($person).'?state=current', headers: $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $first = $this->callOperation('POST', $this->holdingsOf($person), $body, $headers);
        $second = $this->callOperation('POST', $this->holdingsOf($person), $body, $headers);

        $this->assertSame([200, $first->getContent()], [$second->getStatusCode(), $second->getContent()]);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->assertCount(1, $this->announced(HookName::CertificationGranted));
    }
}
