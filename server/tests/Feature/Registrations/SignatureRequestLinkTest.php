<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\CallerIdentifier;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\TokenScope;
use App\Models\Agreements\AgreementSignature;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Registrations\SignatureRequestNotices;
use App\Support\Notifications\NotificationTarget;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\RateLimits\GuessesCountedOnce;

/**
 * The emailed link to sign the agreement (docs/design.md AGR-6, API-19, API-24, SEC-32): the full set, as for
 * a credential that signs a legal agreement. Its token reads and signs its own request with no secret, and
 * is given none of the fields the roster's readers are; the signature names the request at the check-in,
 * and the person is checked in. It reaches no other request and no other operation. Once signed, or once the
 * request ends, the link no longer exchanges and its token stops. A token of another type, a waiting list's
 * link's or a hand-over's, and a signed-in person who does not read the roster, neither read nor sign.
 */
final class SignatureRequestLinkTest extends SignatureRequestsTestCase
{
    use GuessesCountedOnce;

    public function test_the_token_reads_and_signs_its_own_request_and_the_person_is_checked_in(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $token = $this->exchanged($secret = $this->secretOf($this->mailTo($at['person']->id)));

        $read = $this->read((string) $made->json('id'), null, $token)->assertStatus(200)->assertJsonPath('status', 'open')->assertJsonPath('forName', $at['person']->display_name);
        $this->assertStringContainsString('no-store', (string) $read->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'status', 'expiresAt', 'agreement', 'forName', 'stillToSign', 'signers', 'event', 'place'], array_keys((array) $read->json()), 'None of the roster\'s fields.');

        $signed = $this->signByToken((string) $made->json('id'), $token)->assertStatus(200)->assertJsonPath('status', 'signed');
        $signed->assertJsonMissingPath('addressHint')->assertJsonMissingPath('createdAt');
        $request = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $signature = $this->stored(AgreementSignature::class)->where('signature_request_id', $request->id)->sole();
        $this->assertSame([$at['person']->id, AgreementSigningPlace::CheckIn, null, null], [$signature->person_id, $signature->place, $signature->credential_type, $signature->pointed_by_person_id], 'A link says no credential and no tablet.');
        $this->deliverSignatureHooks($at['person']);
        $this->assertNotNull($this->checkInNow($at['checkInId'])->checked_in_at);

        $this->assertNotSame(200, $this->read((string) $made->json('id'), null, $token)->getStatusCode(), 'The token stops once signed.');
        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
    }

    public function test_the_token_reaches_no_other_request_and_no_other_operation(): void
    {
        $second = $this->member(null);
        $at = $this->arrivedWaiting(others: [$second]);
        $secondRegistration = $this->stored(Registration::class)->where('event_id', $at['event']->id)->where('person_id', $second->id)->sole();
        $secondCheckIn = (string) $this->checkIn($at['event'], $secondRegistration, $at['meeting'], $at['as'])->assertStatus(201)->json('id');
        $mine = $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $theirs = $this->email($secondCheckIn, $at['as'])->assertStatus(201);
        $code = $this->press($secondCheckIn, $at['as'])->assertStatus(201);
        $token = $this->exchanged($this->secretOf($this->mailTo($at['person']->id)));
        $address = '203.0.113.'.random_int(1, 254);
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $written = $this->badCredentialsOf($address);

        foreach ([$theirs, $code] as $made) {
            $this->answered($this->read((string) $made->json('id'), null, $token), 404, 'another request read')->assertJsonPath('error.code', 'notFound');
            $this->answered($this->signByToken((string) $made->json('id'), $token), 404, 'another request signed')->assertJsonPath('error.code', 'notFound');
        }
        $this->assertSame($written, $this->badCredentialsOf($address), 'A link\'s token for another request is no wrong secret, and is not written as one.');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->whereIn('signature_request_id', $this->stored(SignatureRequest::class)->whereIn('public_id', [$theirs->json('id'), $code->json('id')])->pluck('id'))->count());

        $this->answered($this->callOperation('GET', '/api/v1/people/'.$at['person']->public_id, headers: $token), 403, 'readPerson')->assertJsonPath('error.code', 'scopeExcludes');
        $this->answered($this->callOperation('GET', '/api/v1/events/'.$at['event']->public_id.'/signatureRequests', headers: $token), 403, 'listEventSignatureRequests')->assertJsonPath('error.code', 'scopeExcludes');
        $this->answered($this->callOperation('GET', '/api/v1/events/'.$at['event']->public_id.'/registrations', headers: $token), 403, 'the roster')->assertJsonPath('error.code', 'scopeExcludes');
        $this->read((string) $mine->json('id'), null, $token)->assertStatus(200);
    }

    public function test_a_request_that_ended_stops_its_link_and_its_token(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $secret = $this->secretOf($this->mailTo($at['person']->id));
        $token = $this->exchanged($secret);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$at['event']->public_id.'/submitAttendance', headers: $at['as'])->assertStatus(200);

        $this->assertSame('ended', $this->read((string) $made->json('id'), null, $at['as'])->assertStatus(200)->json('status'));
        $this->assertNotSame(200, $this->read((string) $made->json('id'), null, $token)->getStatusCode(), 'The token stops.');
        $this->assertNotSame(200, $this->signByToken((string) $made->json('id'), $token)->getStatusCode());
        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $at['person']->id)->where('place', AgreementSigningPlace::CheckIn->value)->count());
    }

    public function test_undoing_a_check_in_that_waits_ends_its_request_and_stops_its_link(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $secret = $this->secretOf($this->mailTo($at['person']->id));
        $token = $this->exchanged($secret);
        $before = $at['registration']->fresh()?->getAttributes();
        $mails = count($this->notifier->sent);

        $this->callOperationFromRead('DELETE', '/api/v1/eventCheckIns/'.$at['checkInId'], headers: $at['as'])->assertStatus(204)->assertNoContent();

        $this->assertSame(0, $this->stored(EventCheckIn::class)->where('public_id', $at['checkInId'])->count(), 'The check-in is undone.');
        $request = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertNull($request->event_check_in_id, 'The request is kept and names no check-in.');
        $this->assertLessThanOrEqual(CarbonImmutable::now()->getTimestamp(), $request->expires_at->getTimestamp(), 'It has run out.');
        $this->assertNotSame(200, $this->read((string) $made->json('id'), null, $token)->getStatusCode(), 'The token stops.');
        $this->assertNotSame(200, $this->signByToken((string) $made->json('id'), $token)->getStatusCode());
        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $at['person']->id)->where('place', AgreementSigningPlace::CheckIn->value)->count());
        $this->assertSame($before, $at['registration']->fresh()?->getAttributes(), 'The registration stands as it was.');
        $this->assertSame(0, $this->sendLinks());
        $this->assertCount($mails, $this->notifier->sent, 'Nobody is told.');
    }

    public function test_a_guardians_link_goes_to_the_guardian_and_signs_for_the_person_under_18(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $at = $this->arrivedWaiting($minor);
        $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $guardians = $this->stored(SignatureRequest::class)->where('sent_to_person_id', $guardian->id)->sole();
        $token = $this->exchanged($this->secretOf($this->mailTo($guardian->id)));

        $this->read($guardians->public_id, null, $token)->assertStatus(200)->assertJsonPath('stillToSign', ['person', 'guardian']);
        $this->signByToken($guardians->public_id, $token, 'Any Parent Typed', 'guardian')->assertStatus(200)->assertJsonPath('status', 'open')->assertJsonPath('stillToSign', ['person']);
        $this->assertTrue($this->stored(AgreementSignature::class)->where('signature_request_id', $guardians->id)->sole()->signed_by_guardian_not_on_record);
        $this->signByToken($guardians->public_id, $token, $minor->display_name, 'person')->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('stillToSign', []);
    }

    public function test_a_token_of_another_type_neither_reads_nor_signs_with_no_secret(): void
    {
        $at = $this->arrivedWaiting();
        $link = $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $code = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $signedBefore = $this->stored(AgreementSignature::class)->where('person_id', $at['person']->id)->count();
        $identified = new ScriptedCallerIdentifier;
        $tokens = [
            'waitlistLink' => $this->callers->caller($at['person'], TokenScope::WaitlistEntryLink),
            'handOver' => $this->callers->caller($at['person'], TokenScope::HandOver),
            'signedInWithoutTheRoster' => $this->callers->caller($at['person']),
        ];
        foreach ($tokens as $token => $caller) {
            $identified->accept($token, $caller);
        }
        $this->swap(CallerIdentifier::class, $identified);

        foreach (array_keys($tokens) as $token) {
            foreach ([$link, $code] as $made) {
                $this->answered($this->read((string) $made->json('id'), null, ['Authorization' => 'Bearer '.$token]), 404, $token.' reads')->assertJsonPath('error.code', 'notFound');
                $this->answered($this->signByToken((string) $made->json('id'), ['Authorization' => 'Bearer '.$token]), 404, $token.' signs')->assertJsonPath('error.code', 'notFound');
            }
        }
        $this->assertSame($signedBefore, $this->stored(AgreementSignature::class)->where('person_id', $at['person']->id)->count());
    }

    /**
     * Sign the agreement through a request with a link's token and no secret.
     *
     * @param  string  $id  The request's id.
     * @param  array<string, string>  $token  The token's headers.
     * @param  string  $name  The name typed.
     * @param  ?string  $signer  Whose part is signed; none sent when null.
     * @return TestResponse<Response>
     */
    private function signByToken(string $id, array $token, string $name = 'Sample Signer', ?string $signer = null): TestResponse
    {
        $version = $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id];
        $body = ['documentId' => $this->placeAgreement->public_id, 'versionNumber' => $version->number, 'nameAsSigned' => $name, ...($signer === null ? [] : ['signer' => $signer])];

        return $this->callOperationFromRead('POST', '/api/v1/signatureRequests/'.$id.'/agreementSignatures', $body, [...$token, 'Idempotency-Key' => 'sign-'.$this->unknownId()->value]);
    }

    /**
     * The one mail of a request's link sent to a person, once the worker sent what is waiting.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function mailTo(int $personKey): NotificationTarget
    {
        $this->sendLinks();
        $found = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === SignatureRequestNotices::REQUESTED && $sent['target']->recipient->person?->id === $personKey) {
                $found[] = $sent['target'];
            }
        }
        $this->assertCount(1, $found);

        return $found[0];
    }
}
