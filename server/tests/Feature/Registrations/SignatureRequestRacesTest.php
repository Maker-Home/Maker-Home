<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\HookName;
use App\Models\Agreements\AgreementSignature;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentSignatureRequestEmail;
use Tests\Support\Registrations\ConcurrentSignatureRequestSigning;

/**
 * Two phones signing through one signature request at once, a code's or an emailed link's (docs/design.md
 * AGR-6, SEC-32): each signs in a process of its own, released together from a gate, so they truly meet.
 * Signing locks the request and asks that it is open before it records, so one signature is recorded and
 * the other is refused. A person under 18 whose own part and a parent's or guardian's are sent through one
 * request at once has both recorded, one after the other, and is checked in once. Two presses of Email the link for two people of one class at once, at the last
 * place of the class's number in an hour, send one: the class's count is taken one press after the other.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class SignatureRequestRacesTest extends SignatureRequestsTestCase
{
    use ReleasesProcessesTogether;

    public function test_two_signings_of_one_request_at_once_record_one_signature(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $request = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $number = $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id]->number;
        $gate = 'test.gate:signatureRequest-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->placeAgreement->public_id, $number, CarbonImmutable::now()->format('U.u'), $gate),
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->placeAgreement->public_id, $number, CarbonImmutable::now()->format('U.u'), $gate),
        ]);

        sort($responses);
        $this->assertSame(['signatureRequestRefused', 'signed'], $responses);
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('signature_request_id', $request->id)->count());
    }

    public function test_two_signings_through_one_emailed_link_at_once_record_one_signature(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $request = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $number = $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id]->number;
        $gate = 'test.gate:signatureRequestLink-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->placeAgreement->public_id, $number, CarbonImmutable::now()->format('U.u'), $gate),
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->placeAgreement->public_id, $number, CarbonImmutable::now()->format('U.u'), $gate),
        ]);

        sort($responses);
        $this->assertSame(['signatureRequestRefused', 'signed'], $responses);
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('signature_request_id', $request->id)->count());
    }

    public function test_a_minors_two_parts_sent_through_one_request_at_once_are_both_recorded_and_check_in_once(): void
    {
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $at = $this->arrivedWaiting($minor);
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $request = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $number = $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id]->number;
        $gate = 'test.gate:minorRequestParts-'.bin2hex(random_bytes(4));
        $now = CarbonImmutable::now()->format('U.u');

        $responses = $this->runTogether($gate, [
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->placeAgreement->public_id, $number, $now, $gate, AgreementSigner::Person),
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->placeAgreement->public_id, $number, $now, $gate, AgreementSigner::Guardian),
        ]);

        $this->assertSame(['signed', 'signed'], $responses);
        $this->assertSame(2, $this->stored(AgreementSignature::class)->where('signature_request_id', $request->id)->count());
        $this->assertSame('signed', $this->statusOf($made));
        $this->assertNotNull($this->checkInNow($at['checkInId'])->checked_in_at);
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::RegistrationCheckedIn->value)->whereRaw("ids->>'eventCheckInId' = ?", [$at['checkInId']])->count());
    }

    public function test_two_presses_for_two_people_of_one_class_at_its_last_place_send_one(): void
    {
        $second = $this->member(null);
        $at = $this->arrivedWaiting(others: [$second]);
        $secondRegistration = $this->stored(Registration::class)->where('event_id', $at['event']->id)->where('person_id', $second->id)->sole();
        $secondCheckIn = (string) $this->checkIn($at['event'], $secondRegistration, $at['meeting'], $at['as'])->assertStatus(201)->json('id');
        $before = $this->stored(SignatureRequest::class)->whereIn('event_check_in_id', [$this->checkInNow($at['checkInId'])->id, $this->checkInNow($secondCheckIn)->id])->count();
        $gate = 'test.gate:signatureRequestEmail-'.bin2hex(random_bytes(4));
        $now = CarbonImmutable::now()->format('U.u');

        $responses = $this->runTogether($gate, [
            ConcurrentSignatureRequestEmail::command($at['checkInId'], $at['teacher']->public_id, 1, $now, $gate),
            ConcurrentSignatureRequestEmail::command($secondCheckIn, $at['teacher']->public_id, 1, $now, $gate),
        ]);

        sort($responses);
        $this->assertSame(['overLimit', 'sent'], $responses);
        $this->assertSame($before + 1, $this->stored(SignatureRequest::class)->whereIn('event_check_in_id', [$this->checkInNow($at['checkInId'])->id, $this->checkInNow($secondCheckIn)->id])->count());
    }
}
