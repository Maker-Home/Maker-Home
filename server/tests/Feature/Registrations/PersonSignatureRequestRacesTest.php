<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Agreements\AgreementSignature;
use App\Models\Registrations\SignatureRequest;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentPersonSignatureRequestEmail;
use Tests\Support\Registrations\ConcurrentSignatureRequestSigning;

/**
 * Two phones signing through one signature request made for a person at once, and two presses of Email
 * the link by one admin at once at the last place of their number in an hour (docs/design.md MEM-22,
 * AGR-6, SEC-14): each runs in a process of its own, released together from a gate, so they truly meet.
 * One signature is recorded and the other refused; one link is sent and the other refused, since the
 * maker's row is held for update while the count is taken.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PersonSignatureRequestRacesTest extends PersonSignatureRequestsTestCase
{
    use ReleasesProcessesTogether;

    public function test_two_signings_of_one_request_made_for_a_person_at_once_record_one_signature(): void
    {
        ['as' => $as, 'person' => $person] = $this->onboarding();
        $request = $this->storedRequest($this->pressFor($person, $as)->assertStatus(201));
        $number = $this->app->make(TestAgreements::class)->currentVersions([$this->agreement])[$this->agreement->id]->number;
        $gate = 'test.gate:personSignatureRequest-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->agreement->public_id, $number, CarbonImmutable::now()->format('U.u'), $gate),
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->agreement->public_id, $number, CarbonImmutable::now()->format('U.u'), $gate),
        ]);

        sort($responses);
        $this->assertSame(['signatureRequestRefused', 'signed'], $responses);
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('signature_request_id', $request->id)->count());
    }

    public function test_two_presses_by_one_admin_for_two_people_at_their_last_place_send_one(): void
    {
        ['admin' => $admin, 'person' => $first] = $this->onboarding();
        $second = $this->people->withSignIn();
        $gate = 'test.gate:personSignatureRequestEmail-'.bin2hex(random_bytes(4));
        $now = CarbonImmutable::now()->format('U.u');

        $responses = $this->runTogether($gate, [
            ConcurrentPersonSignatureRequestEmail::command($first->public_id, $admin->public_id, $this->agreement->public_id, 1, $now, $gate),
            ConcurrentPersonSignatureRequestEmail::command($second->public_id, $admin->public_id, $this->agreement->public_id, 1, $now, $gate),
        ]);

        sort($responses);
        $this->assertSame(['overLimit', 'sent'], $responses);
        $this->assertSame(1, $this->stored(SignatureRequest::class)->whereIn('person_id', [$first->id, $second->id])->count());
    }
}
