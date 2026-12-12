<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\People\PersonMerger;
use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * A merge voids a signature typed while registering by the record whose sign-in is not kept (docs/design.md
 * AGR-2, MEM-14, D214): it was typed before anyone proved the address, so the person kept is never current
 * by it, and it stays on record, shown as voided.
 */
final class SignatureVoidTest extends AgreementsTestCase
{
    public function test_a_merge_into_the_member_who_signs_in_voids_what_the_record_typed_while_registering_for_itself_and_a_child(): void
    {
        $placeAgreement = $this->agreement();
        $other = $this->agreement();
        [$member, $as] = $this->signedIn(person: $this->people->withSignIn(42));
        ['guardian' => $typist, 'minor' => $child] = $this->people->guardianAndMinor();
        $own = $this->signAt($placeAgreement, $typist, AgreementSigningPlace::Registering);
        $forChild = $this->signAt($placeAgreement, $child, AgreementSigningPlace::Registering, $typist);
        $inThePortal = $this->signAt($other, $typist, AgreementSigningPlace::Portal);
        $this->assertTrue($this->signatures->isCurrent($typist, $placeAgreement, $this->now()), 'Before the merge the typed signature counts for the record that typed it.');

        $this->merged($member, $typist, $member);

        $voided = $this->stored(AgreementSignatureVoid::class)->whereIn('agreement_signature_id', [$own->id, $forChild->id, $inThePortal->id])->orderBy('agreement_signature_id')->get();
        $this->assertSame([$own->id, $forChild->id], $voided->pluck('agreement_signature_id')->all(), 'What it typed while registering is voided, for itself and as a guardian; what it signed elsewhere is not.');
        $this->assertSame([AgreementSignatureVoidReason::MergedRecord, AgreementSignatureVoidReason::MergedRecord], $voided->pluck('reason')->all());
        $this->assertSame($member->id, $this->stored(AgreementSignature::class)->whereKey($own->id)->value('person_id'), 'The signature still moves to the person kept, as it was written.');
        $this->assertFalse($this->signatures->isCurrent($member, $placeAgreement, $this->now()), 'The member is not current by a signature a stranger could have typed.');
        $this->assertFalse($this->signatures->isCurrent($child, $placeAgreement, $this->now()), 'Nor is the child by the guardian signature typed with it.');
        $this->assertTrue($this->signatures->isCurrent($member, $other, $this->now()), 'A signature given elsewhere still counts.');

        $list = $this->callOperation('GET', "/api/v1/people/{$member->public_id}/agreements?limit=200", headers: $as)->assertStatus(200);
        $theirs = collect((array) $list->json('items'))->firstWhere('documentId', $placeAgreement->public_id);
        $this->assertIsArray($theirs);
        $this->assertFalse($theirs['current']);
        $this->assertSame([$own->public_id], array_column($theirs['signatures'], 'id'), 'The voided signature is still shown.');
        $this->assertTrue($theirs['signatures'][0]['voided']);
        $kept = collect((array) $list->json('items'))->firstWhere('documentId', $other->public_id);
        $this->assertIsArray($kept);
        $this->assertFalse($kept['signatures'][0]['voided']);
    }

    public function test_a_merge_that_keeps_the_typists_sign_in_or_where_neither_signs_in_voids_nothing(): void
    {
        $placeAgreement = $this->agreement();
        $member = $this->people->withSignIn();
        $typist = $this->people->withSignIn();
        $typed = $this->signAt($placeAgreement, $typist, AgreementSigningPlace::Registering);
        $this->merged($member, $typist, $typist);

        $loner = $this->people->person();
        $stranger = $this->people->person();
        $alsoTyped = $this->signAt($placeAgreement, $stranger, AgreementSigningPlace::Registering);
        $this->merged($loner, $stranger, null);

        $this->assertSame(0, $this->stored(AgreementSignatureVoid::class)->whereIn('agreement_signature_id', [$typed->id, $alsoTyped->id])->count(), 'A record whose sign-in is kept proved its address, and with no sign-in on either side nothing is lost.');
        $this->assertTrue($this->signatures->isCurrent($member, $placeAgreement, $this->now()));
        $this->assertTrue($this->signatures->isCurrent($loner, $placeAgreement, $this->now()));
    }

    public function test_a_void_is_never_changed_or_removed(): void
    {
        $placeAgreement = $this->agreement();
        $member = $this->people->withSignIn();
        $typist = $this->people->person();
        $this->signAt($placeAgreement, $typist, AgreementSigningPlace::Registering);
        $this->merged($member, $typist, $member);
        $void = $this->stored(AgreementSignatureVoid::class)->orderByDesc('id')->firstOrFail();

        $void->setAttribute('agreement_signature_id', $this->signAt($placeAgreement, $member, AgreementSigningPlace::Portal)->id);
        $this->assertThrows(static fn (): bool => DB::transaction(static fn (): bool => $void->save()));
        $this->assertThrows(static fn (): ?bool => DB::transaction(static fn (): ?bool => $void->refresh()->delete()));
        $this->assertSame(1, $this->stored(AgreementSignatureVoid::class)->whereKey($void->id)->count());
    }

    /**
     * Record a signature of an agreement's current version, given at a place.
     *
     * @param  Document  $agreement  The agreement.
     * @param  Person  $person  Whom it is for.
     * @param  AgreementSigningPlace  $place  Where it was given.
     * @param  ?Person  $guardian  The guardian who signs; null where the person does.
     */
    private function signAt(Document $agreement, Person $person, AgreementSigningPlace $place, ?Person $guardian = null): AgreementSignature
    {
        $signed = DB::transaction(fn (): AgreementSignature|Refusal => $this->signatures->recordSignature(new RecordSignatureRequest($this->currentOf($agreement), $person, 'Typed Name', $place, $guardian)));
        $this->assertInstanceOf(AgreementSignature::class, $signed);

        return $signed;
    }

    /**
     * Merge one record into another.
     *
     * @param  Person  $kept  The record kept.
     * @param  Person  $merged  The record merged into it.
     * @param  ?Person  $keepSignInOf  Whose sign-in is kept.
     */
    private function merged(Person $kept, Person $merged, ?Person $keepSignInOf): void
    {
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $keepSignInOf));
    }

    /**
     * The time now, as the agreements part reads it.
     */
    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now());
    }
}
