<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Agreements\AgreementSignature;
use App\Models\Registrations\SignatureRequest;
use App\Services\Agreements\AgreementBook;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentSignatureRequestSigning;

/**
 * Two phones signing through one signature request at once, a code's or an emailed link's (docs/design.md
 * AGR-6, SEC-32): each signs in a process of its own, released together from a gate, so they truly meet.
 * Signing locks the request and asks that it is open before it records, so one signature is recorded and
 * the other is refused.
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
        $number = $this->app->make(AgreementBook::class)->currentVersions([$this->waiver])[$this->waiver->id]->number;
        $gate = 'test.gate:signatureRequest-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->waiver->key, $number, $gate),
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->waiver->key, $number, $gate),
        ]);

        sort($answers);
        $this->assertSame(['signatureRequestRefused', 'signed'], $answers);
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('signature_request_id', $request->id)->count());
    }

    public function test_two_signings_through_one_emailed_link_at_once_record_one_signature(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $request = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $number = $this->app->make(AgreementBook::class)->currentVersions([$this->waiver])[$this->waiver->id]->number;
        $gate = 'test.gate:signatureRequestLink-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->waiver->key, $number, $gate),
            ConcurrentSignatureRequestSigning::command($request->public_id, $this->waiver->key, $number, $gate),
        ]);

        sort($answers);
        $this->assertSame(['signatureRequestRefused', 'signed'], $answers);
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('signature_request_id', $request->id)->count());
    }
}
