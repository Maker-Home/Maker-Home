<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\People\PersonAges;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Agreements\AgreementSignature;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Services\Documents\DocumentRepository;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\RegistrationChecks;
use App\Support\Documents\DocumentChange;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\System\SystemSettings;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Testing\TestResponse;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Registrations\ProgramAgreementsAsked;

/**
 * What a class asks to be signed, in a purchase of seats (docs/design.md CNT-7, PAY-24, AGR-8, EVT-12), in an
 * organization whose time zone is not UTC: the purchase asks what the session's place requires and the program's agreement of each
 * attendee, none of them required; the buyer signs each for themselves and for their child as the guardian, and
 * each signature kept with the purchase is recorded when it completes. The child still signs their own part of
 * each at the door.
 */
final class ProgramAgreementPurchaseTest extends SessionPurchasesTestCase
{
    use ProgramAgreementsAsked;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, 'America/New_York');
    }

    public function test_a_buyer_and_a_child_are_each_asked_both_and_the_signatures_kept_are_recorded(): void
    {
        $session = $this->twoPriceClass(0, 0, 0);
        $rules = $this->askProgramAgreement($session, $this->stored(Program::class)->whereKey($session->program_id)->firstOrFail());
        $born = $this->app->make(PersonAges::class)->today();
        $body = $this->nonmember(['dateOfBirth' => $born->modify('-40 years')->format('Y-m-d'), 'children' => [['name' => 'Sample Child', 'dateOfBirth' => $born->modify('-10 years')->format('Y-m-d')]]]);
        $started = $this->buy($session, $body)->assertStatus(201);
        $asked = array_map(static fn (mixed $one): array => is_array($one) ? [$one['attendee'], $one['documentId'], $one['required']] : [], (array) $started->json('purchase.agreements'));
        $this->assertSame([[0, $this->placeAgreement->public_id, false], [0, $rules->public_id, false], [1, $this->placeAgreement->public_id, false], [1, $rules->public_id, false]], $asked, 'Each attendee is asked both, none of them required.');
        $id = (string) $started->json('purchase.id');
        $secret = (string) $started->json('secret');
        foreach ((array) $started->json('purchase.agreements') as $one) {
            $this->assertIsArray($one);
            $this->callOperation('POST', '/api/v1/purchases/'.$id.'/agreementSignatures', ['secret' => $secret, 'documentId' => $one['documentId'], 'versionNumber' => $one['versionNumber'], 'nameAsSigned' => $body['name'], 'attendee' => $one['attendee']], ['Idempotency-Key' => 'sign-'.$this->unknownId()->value])->assertStatus(200);
        }

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/complete', ['secret' => $secret], ['Idempotency-Key' => 'complete-'.$this->unknownId()->value])->assertStatus(200)->assertJsonPath('state', 'completed');

        $purchase = $this->purchase($id);
        $parent = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $child = $this->stored(Person::class)->whereKey($this->stored(Registration::class)->where('purchase_id', $purchase->id)->where('person_id', '!=', $parent->id)->sole()->person_id)->sole();
        $now = $this->app->make(MembershipDays::class)->now();
        $agreements = $this->app->make(AgreementRepository::class);
        $this->assertTrue($agreements->isCurrent($parent, $rules, $now) && $agreements->isCurrent($parent, $this->placeAgreement, $now), 'The buyer is current in both.');
        $this->assertSame([min($this->placeAgreement->id, $rules->id), max($this->placeAgreement->id, $rules->id)], $this->documentsSigned($child, $parent), 'The buyer signed both for the child as the guardian.');
        $this->assertSame([[$this->placeAgreement->public_id, 1], [$rules->public_id, 1]], array_map(static fn (array $one): array => [$one['documentId'], $one['versionNumber']], $this->app->make(RegistrationChecks::class)->toSign($session, $child)), 'The child still signs their own part of each.');
    }

    public function test_a_visitor_buying_a_seat_in_a_shop_is_asked_the_shop_s_agreement_then_the_building_s_then_the_program_s(): void
    {
        $session = $this->twoPriceClass(0, 0, 0);
        $rules = $this->askProgramAgreement($session, $this->stored(Program::class)->whereKey($session->program_id)->firstOrFail());
        $shopRules = $this->app->make(TestAgreements::class)->create('Shop rules '.bin2hex(random_bytes(3)), 'Sweep up after yourself.', [], null);
        $this->app->make(SignedAgreementFixture::class)->requireOn($this->stored(Area::class)->whereKey($this->firstAreaKey($session))->firstOrFail(), $shopRules, $this->placeAgreement);

        $started = $this->buy($session, $this->nonmember())->assertStatus(201);

        $asked = array_map(static fn (mixed $one): array => is_array($one) ? [$one['attendee'], $one['documentId'], $one['required']] : [], (array) $started->json('purchase.agreements'));
        $this->assertSame([[0, $shopRules->public_id, false], [0, $this->placeAgreement->public_id, false], [0, $rules->public_id, false]], $asked, 'Each once, in the place\'s order then the program\'s, none required.');
    }

    public function test_a_members_only_agreement_is_asked_of_a_member_buying_and_of_no_visitor_and_one_narrowed_after_it_was_signed_is_dropped(): void
    {
        $session = $this->twoPriceClass(0, 0, 0);
        $shopRules = $this->app->make(TestAgreements::class)->create('Shop rules '.bin2hex(random_bytes(3)), 'Sweep up after yourself.', [], null);
        $this->app->make(SignedAgreementFixture::class)->requireOn($this->stored(Area::class)->whereKey($this->firstAreaKey($session))->firstOrFail(), $shopRules, $this->placeAgreement);
        $keptBody = $this->nonmember();
        $kept = $this->buy($session, $keptBody)->assertStatus(201);
        $keptId = (string) $kept->json('purchase.id');
        $keptSecret = (string) $kept->json('secret');
        foreach ((array) $kept->json('purchase.agreements') as $one) {
            $this->assertIsArray($one);
            $this->callOperation('POST', '/api/v1/purchases/'.$keptId.'/agreementSignatures', ['secret' => $keptSecret, 'documentId' => $one['documentId'], 'versionNumber' => $one['versionNumber'], 'nameAsSigned' => $keptBody['name'], 'attendee' => $one['attendee']], ['Idempotency-Key' => 'sign-'.$this->unknownId()->value])->assertStatus(200);
        }
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($shopRules, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::GoodStanding)), null));
        $documentsOf = static fn (TestResponse $started): array => array_column((array) $started->json('purchase.agreements'), 'documentId');

        $this->assertSame([$this->placeAgreement->public_id], $documentsOf($this->buy($session, $this->nonmember())->assertStatus(201)), 'A visitor is not asked the members\' agreement.');
        $member = $this->member(null);
        $this->assertSame([$shopRules->public_id], $documentsOf($this->buy($session, [], $this->signedIn(person: $member)[1])->assertStatus(201)), 'A member buying is asked it.');

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$keptId.'/complete', ['secret' => $keptSecret], ['Idempotency-Key' => 'complete-'.$this->unknownId()->value])->assertStatus(200)->assertJsonPath('state', 'completed');
        $buyer = $this->stored(Person::class)->whereKey($this->purchase($keptId)->buyer_person_id)->sole();
        $this->assertSame([$this->placeAgreement->id], $this->stored(DocumentVersion::class)->whereKey($this->stored(AgreementSignature::class)->where('person_id', $buyer->id)->pluck('document_version_id')->all())->pluck('document_id')->map(intval(...))->all(), 'The signature kept of the narrowed agreement is not recorded, and the purchase completes.');
        // Made for everyone again, so no later test at these areas meets an agreement for a set.
        $this->app->make(DocumentRepository::class)->change($shopRules, new DocumentChange(true, null), null);
    }

    /**
     * The row keys of the documents a person's signatures given by a guardian are of, in order.
     *
     * @param  Person  $person  Whom they are for.
     * @param  Person  $guardian  Who gave them.
     * @return list<int>
     */
    private function documentsSigned(Person $person, Person $guardian): array
    {
        $versions = $this->stored(AgreementSignature::class)->where('person_id', $person->id)->where('guardian_person_id', $guardian->id)->pluck('document_version_id')->all();
        $documents = array_map(intval(...), $this->stored(DocumentVersion::class)->whereKey($versions)->pluck('document_id')->all());
        sort($documents);

        return $documents;
    }
}
