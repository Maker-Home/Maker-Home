<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Agreements\ConcurrentPartSigning;
use Tests\Support\Pricing\ReleasesProcessesTogether;

/**
 * A person under 18 waiting on the agreement at a class, whose own part and whose guardian's are signed at
 * the same moment (docs/design.md AGR-6, AGR-8): each is signed in a process of its own, released together
 * from a gate, and each checks in what waited once it commits, as the listener does. Whichever commits
 * last sees both, and the check-in row is locked before it is changed, so the person is checked in once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class MinorAgreementCheckInRacesTest extends SignatureRequestsTestCase
{
    use ReleasesProcessesTogether;

    public function test_both_parts_signed_at_once_check_in_once(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $at = $this->arrivedWaiting($minor);
        $gate = 'test.gate:minorParts-'.bin2hex(random_bytes(4));
        $now = CarbonImmutable::now()->format('U.u');

        $responses = $this->runTogether($gate, [
            ConcurrentPartSigning::command($minor->public_id, null, $this->placeAgreement->public_id, $now, $gate),
            ConcurrentPartSigning::command($minor->public_id, $guardian->public_id, $this->placeAgreement->public_id, $now, $gate),
        ]);

        sort($responses);
        $this->assertSame(['0', '1'], $responses, 'Both signed, and one of the two checked them in.');
        $this->assertNotNull($this->checkInNow($at['checkInId'])->checked_in_at);
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::RegistrationCheckedIn->value)->whereRaw("ids->>'eventCheckInId' = ?", [$at['checkInId']])->count());
    }
}
