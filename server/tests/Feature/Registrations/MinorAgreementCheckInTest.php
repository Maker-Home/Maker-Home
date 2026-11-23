<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use Illuminate\Support\Facades\DB;

/**
 * A person under 18 who arrived at a class waiting on its agreement (docs/design.md AGR-6, AGR-8, EVT-9): the
 * first of the two signatures, theirs or a guardian's, checks in nothing, and the second checks them in,
 * once, however often its hook is delivered.
 */
final class MinorAgreementCheckInTest extends SignatureRequestsTestCase
{
    public function test_the_first_part_checks_in_nothing_and_the_second_checks_in_once(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $at = $this->arrivedWaiting($minor);

        $this->signAgreement($minor, $guardian);
        $this->deliverSignatureHooks($minor);
        $this->assertNull($this->checkInNow($at['checkInId'])->checked_in_at, 'The guardian\'s part alone checks in nothing.');

        $this->signAgreement($minor);
        $this->deliverSignatureHooks($minor);
        $this->deliverSignatureHooks($minor);

        $this->assertNotNull($this->checkInNow($at['checkInId'])->checked_in_at);
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::RegistrationCheckedIn->value)->whereRaw("ids->>'eventCheckInId' = ?", [$at['checkInId']])->count(), 'Checked in once.');
    }

    public function test_the_childs_own_part_first_and_the_guardians_second_check_in_alike(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $at = $this->arrivedWaiting($minor);

        $this->signAgreement($minor);
        $this->deliverSignatureHooks($minor);
        $this->assertNull($this->checkInNow($at['checkInId'])->checked_in_at, 'The child\'s own part alone checks in nothing.');

        $this->signAgreement($minor, $guardian);
        $this->deliverSignatureHooks($minor);
        $this->assertNotNull($this->checkInNow($at['checkInId'])->checked_in_at);
    }
}
