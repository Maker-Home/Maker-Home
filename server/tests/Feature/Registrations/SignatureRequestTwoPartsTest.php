<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Agreements\AgreementRepository;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\HookName;
use App\Models\Agreements\AgreementSignature;
use App\Models\Registrations\SignatureRequest;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;

/**
 * The two parts of a person under 18 signed through one signature request at the door (docs/design.md
 * AGR-6, AGR-8): the full set, since it decides who is checked in. The request says who still signs; each
 * call says whose part it is. The request stays open after the first part and reads signed once the
 * person is current, in either order, and the person is checked in once. A part left unsaid for a person
 * under 18 is refused, a guardian's part of an adult is refused, and a part that counts already is
 * refused as the agreements part refuses it. A child whose guardian signed at the purchase signs only their
 * own. An adult's request is as it was.
 */
final class SignatureRequestTwoPartsTest extends SignatureRequestsTestCase
{
    public function test_the_persons_part_then_the_guardians_leaves_it_open_then_signs_it_and_checks_in_once(): void
    {
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $at = $this->arrivedWaiting($minor);
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201)->assertJsonPath('stillToSign', ['person', 'guardian']);

        $first = $this->sign($made, ['nameAsSigned' => $minor->display_name, 'signer' => 'person'])->assertStatus(200);
        $first->assertJsonPath('status', 'open')->assertJsonPath('stillToSign', ['guardian']);
        $this->read((string) $made->json('id'), null, $at['as'])->assertStatus(200)->assertJsonPath('signedAt', null);
        $this->assertSame('open', $this->statusOf($made));
        $this->deliverSignatureHooks($minor);
        $this->assertNull($this->checkInNow($at['checkInId'])->checked_in_at, 'Not checked in on their own part alone.');

        $this->sign($made, ['nameAsSigned' => 'Any Parent Typed', 'signer' => 'guardian'])->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('stillToSign', []);
        $this->deliverSignatureHooks($minor);
        $this->deliverSignatureHooks($minor);
        $this->assertNotNull($this->checkInNow($at['checkInId'])->checked_in_at);
        $this->assertSame(1, $this->checkedInHooks($at['checkInId']), 'Checked in once.');

        $parts = $this->stored(AgreementSignature::class)->where('signature_request_id', $this->storedRequest($made)->id)->orderBy('id')->get();
        $this->assertSame([[$minor->display_name, false, null], ['Any Parent Typed', true, null]], $parts->map(static fn (AgreementSignature $part): array => [$part->name_as_signed, $part->signed_by_guardian_not_on_record, $part->guardian_person_id])->all());
        $this->assertSame([AgreementSigningPlace::CheckIn, AgreementSigningPlace::CheckIn], $parts->map(static fn (AgreementSignature $part): AgreementSigningPlace => $part->place)->all());
        $this->sign($made, ['signer' => 'person'])->assertStatus(422)->assertJsonPath('error.code', 'signatureRequestRefused');
    }

    public function test_the_guardians_part_then_the_persons_signs_it_and_checks_in_once(): void
    {
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(16)->toDateTimeImmutable());
        $at = $this->arrivedWaiting($minor);
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);

        $this->sign($made, ['nameAsSigned' => 'Any Parent Typed', 'signer' => 'guardian'])->assertStatus(200)->assertJsonPath('status', 'open')->assertJsonPath('stillToSign', ['person']);
        $this->deliverSignatureHooks($minor);
        $this->assertNull($this->checkInNow($at['checkInId'])->checked_in_at);
        $this->sign($made, ['nameAsSigned' => $minor->display_name, 'signer' => 'person'])->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('stillToSign', []);
        $last = $this->stored(AgreementSignature::class)->where('signature_request_id', $this->storedRequest($made)->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame($last->signed_at->format(DATE_RFC3339_EXTENDED), CarbonImmutable::parse((string) $this->read((string) $made->json('id'), null, $at['as'])->assertStatus(200)->json('signedAt'))->format(DATE_RFC3339_EXTENDED), 'Signed when the second part was.');
        $this->deliverSignatureHooks($minor);
        $this->assertSame(1, $this->checkedInHooks($at['checkInId']));
    }

    public function test_a_part_left_unsaid_for_a_person_under_18_is_refused_with_the_words(): void
    {
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $at = $this->arrivedWaiting($minor);
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);

        $refused = $this->sign($made)->assertStatus(422)->assertJsonPath('error.code', 'signerNeeded')->assertJsonPath('error.fields.signer', 'Say who is signing.');
        $this->assertSame("Say who is signing: {$minor->display_name} or a parent or guardian.", $refused->json('error.message'));
        $this->sign($made, ['signer' => 'someoneElse'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(0, $this->signedThrough($made));
    }

    public function test_a_guardians_part_of_an_adult_is_refused_and_an_adult_signs_their_own_as_before(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201)->assertJsonPath('stillToSign', ['person']);

        $this->sign($made, ['signer' => 'guardian'])->assertStatus(422)->assertJsonPath('error.code', 'notUnder18')->assertJsonPath('error.fields.signer', 'An adult signs only their own part.');
        $this->assertSame(0, $this->signedThrough($made));
        $this->sign($made)->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('stillToSign', []);
        $this->deliverSignatureHooks($at['person']);
        $this->assertSame(1, $this->checkedInHooks($at['checkInId']));

        $second = $this->arrivedWaiting();
        $named = $this->press($second['checkInId'], $second['as'])->assertStatus(201);
        $this->sign($named, ['signer' => 'person'])->assertStatus(200)->assertJsonPath('status', 'signed');
    }

    public function test_each_part_signed_a_second_time_is_refused(): void
    {
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $at = $this->arrivedWaiting($minor);
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);

        $this->sign($made, ['nameAsSigned' => $minor->display_name, 'signer' => 'person'])->assertStatus(200);
        $again = $this->sign($made, ['nameAsSigned' => $minor->display_name, 'signer' => 'person'])->assertStatus(409)->assertJsonPath('error.code', 'alreadySigned');
        $this->assertSame("{$minor->display_name} has signed this already.", $again->json('error.message'));
        $this->assertSame(1, $this->signedThrough($made));

        $other = $this->bornOn(CarbonImmutable::now()->subYears(14)->toDateTimeImmutable());
        $there = $this->arrivedWaiting($other);
        $request = $this->press($there['checkInId'], $there['as'])->assertStatus(201);
        $this->sign($request, ['nameAsSigned' => 'Any Parent Typed', 'signer' => 'guardian'])->assertStatus(200);
        $this->sign($request, ['nameAsSigned' => 'Another Parent Typed', 'signer' => 'guardian'])->assertStatus(409)->assertJsonPath('error.code', 'alreadySigned')
            ->assertJsonPath('error.message', 'A parent or guardian has signed this already.');
        $this->assertSame(1, $this->signedThrough($request));
        $this->assertSame('open', $this->statusOf($request), 'Still open for the person\'s own part.');
    }

    public function test_a_child_whose_guardian_signed_at_the_purchase_signs_only_their_own_at_the_door_and_is_checked_in(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(13);
        $at = $this->arrivedWaiting($minor);
        $version = $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id];
        $bought = DB::transaction(fn (): object => $this->app->make(AgreementRepository::class)->recordSignature(new RecordSignatureRequest($version, $minor, $guardian->display_name, AgreementSigningPlace::Registering, $guardian)));
        $this->assertNotInstanceOf(Refusal::class, $bought);

        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201)->assertJsonPath('stillToSign', ['person']);
        $this->sign($made, ['nameAsSigned' => 'Any Parent Typed', 'signer' => 'guardian'])->assertStatus(409)->assertJsonPath('error.code', 'alreadySigned');
        $this->sign($made, ['nameAsSigned' => $minor->display_name, 'signer' => 'person'])->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('stillToSign', []);
        $this->deliverSignatureHooks($minor);
        $this->assertNotNull($this->checkInNow($at['checkInId'])->checked_in_at);
        $this->assertSame(1, $this->signedThrough($made), 'Only their own part was signed at the door.');
    }

    /**
     * How many signatures name a request.
     *
     * @param  TestResponse<Response>  $made  The answer of the press that made it.
     */
    private function signedThrough(TestResponse $made): int
    {
        return $this->stored(AgreementSignature::class)->where('signature_request_id', $this->storedRequest($made)->id)->count();
    }

    /**
     * A request as it is stored, by the answer of the press that made it.
     *
     * @param  TestResponse<Response>  $made  The answer.
     */
    private function storedRequest(TestResponse $made): SignatureRequest
    {
        return $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
    }

    /**
     * How many times a check-in was announced as checked in.
     *
     * @param  string  $checkInId  The check-in's id.
     */
    private function checkedInHooks(string $checkInId): int
    {
        return DB::table('hook_outbox')->where('name', HookName::RegistrationCheckedIn->value)->whereRaw("ids->>'eventCheckInId' = ?", [$checkInId])->count();
    }
}
