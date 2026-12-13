<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Access\AccessRegistrations;
use App\Contracts\ActorContext;
use App\Contracts\People\PersonRepository;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Events\RegistrationState;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Agreements\AgreementSignature;
use App\Models\Areas\Area;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Documents\Document;
use App\Models\Hardware\Hardware;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\People\Person;
use App\Models\Registrations\ClassPass;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Models\Tools\Tool;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Documents\DocumentRepository;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Ledger\Ledger;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\RegistrationReader;
use App\Services\Tools\Tools;
use App\Support\ActedBy;
use App\Support\Documents\DocumentChange;
use App\Support\Hardware\Screen;
use App\Support\Memberships\Money;
use App\Support\People\NewPerson;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCardFixture;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\FakeActorContext;
use Tests\Support\Hardware\DeviceKeys;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * A signature request a check-in tablet makes from a badge or a class pass scanned at it (docs/design.md
 * HW-11, HW-12, AGR-6, ACC-30), the clock stopped: it asks the first agreement the tablet's place requires
 * that the person is not current in, nearest area first, and answers what the place still asks; a tablet
 * located nowhere asks what the areas at the top list. A text that is nobody's, an access card, a type the
 * tablet's record does not read, and a pass of a registration not confirmed or of a class over name nobody;
 * a badge's own refusals give their reason; a person with nothing left is answered `alreadySigned`, leaving
 * the code unused. Every refusal counts against the key in the check-in class. Only a key tied to hardware
 * that holds the permission makes one, whatever its type: a wall display's while its screen is Sign an
 * agreement, at its area or at its tool's area. Signed, it is at the place `checkInTablet` with the type shown and nobody who pointed; it
 * stands open while its key holds the permission, and the newest code for a person and agreement ends the
 * one before it, an admin's from onboarding included.
 */
final class HardwareSignatureRequestTest extends CheckInTabletTestCase
{
    /** The operation's path. */
    private const string PATH = '/api/v1/hardware/current/signatureRequests';

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
        $this->newAgreement();
    }

    public function test_a_badge_opens_the_first_agreement_left_nearest_area_first_and_the_key_is_its_maker(): void
    {
        $area = $this->ground->area();
        $near = $this->agreement('Shop rules');
        $this->app->make(SignedAgreementFixture::class)->requireOn($this->areaOf($area->key), $near);
        $tablet = $this->tabletAt($area->key);
        $person = $this->people->person();
        $badge = $this->badgeOf($person);

        $made = $this->scan($tablet, $badge)->assertStatus(201)
            ->assertJsonPath('forName', $person->display_name)
            ->assertJsonPath('status', 'open')
            ->assertJsonPath('agreement.documentId', $near->public_id)
            ->assertJsonPath('event', null)
            ->assertJsonPath('place.toSign.0.documentId', $near->public_id)
            ->assertJsonPath('place.toSign.1.documentId', $this->placeAgreement->public_id)
            ->assertJsonCount(2, 'place.toSign')
            ->assertHeader('Cache-Control', 'no-store');
        $this->assertNotSame('', (string) $made->json('secret'));
        $this->assertSame(['id', 'etag', 'status', 'expiresAt', 'agreement', 'forName', 'stillToSign', 'signers', 'event', 'place', 'secret', 'createdByIntegrationKey'], array_keys((array) $made->json()), 'The tablet is given nothing of the person but the name it greets them by.');

        $stored = $this->requestOf($made);
        $key = $this->keyOf($tablet);
        $this->assertSame([AccessCredentialType::Badge, $key->id, null, null, $person->id, $near->id], [$stored->credential_type, $stored->made_by_integration_key_id, $stored->made_by_person_id, $stored->event_check_in_id, $stored->person_id, $stored->document_id]);
        $entry = DB::table('audit_entries')->where('record_public_id', $stored->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['integrationKey', $key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id]);
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertFalse(str_contains($logged, $badge), 'No log line holds the badge\'s code.');
        $this->assertFalse(str_contains($logged, (string) $made->json('secret')), 'No log line holds the secret.');
        foreach (['signature_requests', 'audit_entries', 'idempotency_keys'] as $table) {
            $this->assertFalse(TableText::anyHolds([$table], $badge), "Nothing in {$table} holds the badge's code.");
        }
    }

    public function test_a_badge_opens_what_is_required_for_entering_first_and_nothing_required_for_events_alone(): void
    {
        $area = $this->ground->area();
        $forDoors = $this->agreement('Rules for doors');
        $forEvents = $this->agreement('Rules for events');
        $tablet = $this->tabletAt($area->key);
        $badge = $this->badgeOf($this->people->person());

        $this->app->make(TestAgreements::class)->whileRequired([[$forDoors, [AgreementRequiredFor::Access]], [$forEvents, [AgreementRequiredFor::Events]]], function () use ($tablet, $badge, $forDoors): void {
            $this->scan($tablet, $badge)->assertStatus(201)
                ->assertJsonPath('agreement.documentId', $forDoors->public_id)
                ->assertJsonPath('place.toSign.0.documentId', $forDoors->public_id)
                ->assertJsonPath('place.toSign.1.documentId', $this->placeAgreement->public_id)
                ->assertJsonCount(2, 'place.toSign');
        });
    }

    public function test_a_class_pass_of_a_confirmed_registration_makes_one_and_a_pointed_tablet_makes_one_too(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->tabletAt($this->ground->area()->key);
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $pass = $this->app->make(ClassPasses::class)->issue($at['registrations'][1])->text();

        $made = $this->scan($tablet, $pass)->assertStatus(201)->assertJsonPath('forName', $at['people'][1]->display_name)->assertJsonPath('agreement.documentId', $this->placeAgreement->public_id);

        $this->assertSame([AccessCredentialType::ClassPass, $at['people'][1]->id], [$this->requestOf($made)->credential_type, $this->requestOf($made)->person_id]);
        $this->signAs($made, $this->placeAgreement)->assertStatus(200)->assertJsonPath('status', 'signed');
        $signature = $this->stored(AgreementSignature::class)->where('signature_request_id', $this->requestOf($made)->id)->sole();
        $this->assertSame([AgreementSigningPlace::CheckInTablet, AccessCredentialType::ClassPass, null], [$signature->place, $signature->credential_type, $signature->pointed_by_person_id], 'Signed at the tablet, with the pass shown, even where the tablet is pointed.');
    }

    public function test_what_is_nobodys_not_taken_or_not_confirmed_is_not_known_and_names_nobody(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        [$member, $guest] = [$this->member(null), $this->people->person()];
        $this->registered($event, $member);
        $canceled = $this->registered($event, $guest);
        $canceledPass = $this->app->make(ClassPasses::class)->issue($canceled)->text();
        $this->registrations->canceled($canceled, $this->people->person());
        $this->travelTo($this->meetings($event)[0]->starts_at);
        $tablet = $this->tabletAt($this->ground->area()->key);
        $cards = $this->app->make(AccessCardFixture::class);
        $number = $cards->newNumber();
        $cards->assign($member, $number);
        $this->setTypes($tablet, [AccessCredentialType::Badge, AccessCredentialType::ClassPass, AccessCredentialType::AccessCard]);

        foreach (['A text that is nobody\'s' => 'nobody '.bin2hex(random_bytes(6)), 'A canceled registration\'s pass' => $canceledPass, 'An access card\'s number' => $number] as $what => $text) {
            $this->assertUnknown($this->scan($tablet, $text), $what, [$member, $guest]);
        }

        $passesAlone = $this->tabletAt($this->ground->area()->key);
        $this->setTypes($passesAlone, [AccessCredentialType::ClassPass]);
        $badge = $this->badgeOf($guest);
        $this->assertUnknown($this->scan($passesAlone, $badge), 'A badge where the tablet reads passes alone', [$guest]);
        $this->scan($tablet, $badge)->assertStatus(201);
        $this->assertSame(0, $this->stored(SignatureRequest::class)->where('made_by_integration_key_id', $this->keyOf($passesAlone)->id)->count());
    }

    public function test_a_pass_of_a_class_that_is_over_is_not_known(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->tabletAt($this->ground->area()->key);
        $pass = $this->app->make(ClassPasses::class)->issue($at['registrations'][1])->text();
        $this->scan($tablet, $pass, 'over-before')->assertStatus(201);

        $this->travelTo(CarbonImmutable::instance($this->meetings($at['event'])[0]->ends_at)->addMinute());

        $this->assertUnknown($this->scan($tablet, $pass), 'A pass of a class that is over', [$at['people'][1]]);
    }

    public function test_a_refunded_registrations_pass_and_a_canceled_classs_pass_are_not_known_as_at_a_reader(): void
    {
        $tablet = $this->tabletAt($this->ground->area()->key);
        $refundedPerson = $this->people->person();
        $this->assertInstanceOf(Credit::class, $this->app->make(Ledger::class)->giveCredit($refundedPerson, new Money(100000, $this->money(1)->currency), 'A sample credit.'));
        $refunded = $this->app->make(RegistrationFixture::class)->byAdmin($this->twoPriceClass(), $refundedPerson, $this->people->person(), withoutCharge: false);
        $invoice = $this->stored(Invoice::class)->whereKey($refunded->invoice_id)->sole();
        $this->assertInstanceOf(Invoice::class, $invoice);
        if ($this->stored(Registration::class)->whereKey($refunded->id)->value('confirmed_at') === null) {
            DB::transaction(fn (): int|Refusal => $this->app->make(Ledger::class)->spendCredit($invoice));
        }
        $refundedPass = $this->app->make(ClassPasses::class)->issue($this->stored(Registration::class)->whereKey($refunded->id)->sole())->text();
        $passKey = (int) $this->stored(ClassPass::class)->where('event_registration_id', $refunded->id)->value('id');
        foreach ($this->app->make(RegistrationReader::class)->linesOf($refunded) as $line) {
            $void = DB::transaction(fn (): InvoiceAdjustment|Refusal => $this->app->make(Ledger::class)->adjust($invoice, $line, LedgerAdjustmentType::Void, $line->amount, 'Voided.', ActedBy::person($this->people->person())));
            $this->assertInstanceOf(InvoiceAdjustment::class, $void);
        }
        $read = $this->app->make(AccessRegistrations::class)->findByClassPass($passKey);
        $this->assertNotNull($read);
        $this->assertSame([RegistrationState::Confirmed, true], [$read->state, $read->refunded], 'Refunded, and still confirmed until an admin cancels it.');

        $canceledClass = $this->eventWithAgeLines([], $this->at(3));
        $guest = $this->people->person();
        $standing = $this->registered($canceledClass, $guest);
        $canceledPass = $this->app->make(ClassPasses::class)->issue($standing)->text();
        $this->scan($tablet, $canceledPass)->assertStatus(201);
        $this->cancelClass($canceledClass);
        $this->assertSame(RegistrationState::Confirmed, $this->stored(Registration::class)->whereKey($standing->id)->sole()->state(), 'Its registration still stands.');

        $this->assertUnknown($this->scan($tablet, $refundedPass), 'A refunded registration\'s pass', [$refundedPerson]);
        $this->assertUnknown($this->scan($tablet, $canceledPass), 'A canceled class\'s pass', [$guest]);
    }

    public function test_a_badges_own_refusals_give_their_reason_and_words(): void
    {
        $tablet = $this->tabletAt($this->ground->area()->key);
        $person = $this->people->person();
        $phone = $this->phoneOf($person);
        $expired = $phone['key']->code($person->public_id, $phone['enrollment']->public_id, now()->getTimestamp() - 16);
        $used = $phone['key']->code($person->public_id, $phone['enrollment']->public_id, now()->getTimestamp() - 1);
        $this->scan($tablet, $used)->assertStatus(201);
        $revoked = $this->people->person();
        $old = $this->phoneOf($revoked);
        $this->app->make(BadgeEnrollments::class)->revoke($old['enrollment']);
        $ofRevoked = $old['key']->code($revoked->public_id, $old['enrollment']->public_id, now()->getTimestamp() - 1);

        $expected = [
            'badgeExpired' => [$expired, 'This badge code has run out. Open your badge again and show the new code.'],
            'badgeReplayed' => [$used, 'This badge code was used already. Show the new code on your badge.'],
            'enrollmentRevoked' => [$ofRevoked, 'This badge is from a phone that is no longer set up. Set up your badge again, then scan it.'],
        ];
        foreach ($expected as $reason => [$code, $words]) {
            $refused = $this->scan($tablet, $code)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', $reason);
            $this->assertSame($words, $refused->json('error.message'), $reason);
            $this->assertNamesNobody($refused, [$person, $revoked]);
        }
        $warnings = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && $entry['message'] === 'Scan refused at a check-in tablet'));
        $this->assertSame(['badgeExpired', 'badgeReplayed', 'enrollmentRevoked'], array_map(static fn (array $entry): mixed => $entry['context']['reason'] ?? null, $warnings));
        foreach ([$expired, $used, $ofRevoked] as $code) {
            $this->assertFalse(str_contains(json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $code));
        }
    }

    public function test_nothing_left_is_already_signed_and_leaves_the_code_unused_for_a_new_agreement(): void
    {
        $tablet = $this->tabletAt($this->ground->area()->key);
        $person = $this->people->person();
        $this->app->make(SignedAgreementFixture::class)->sign($this->placeAgreement, $person);
        $badge = $this->badgeOf($person);

        $refused = $this->scan($tablet, $badge)->assertStatus(409)->assertJsonPath('error.code', 'alreadySigned');
        $this->assertSame('You have nothing to sign here.', $refused->json('error.message'));
        $this->assertNamesNobody($refused, [$person]);
        $this->assertSame(0, $this->stored(SignatureRequest::class)->where('person_id', $person->id)->count());

        $this->newAgreement();
        $this->scan($tablet, $badge)->assertStatus(201)->assertJsonPath('agreement.documentId', $this->placeAgreement->public_id);
    }

    public function test_an_agreement_for_a_set_the_person_is_not_in_leaves_them_nothing_to_sign(): void
    {
        $area = $this->ground->area();
        $tablet = $this->tabletAt($area->key);
        $membersOnly = $this->agreement('Members agreement');
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($membersOnly, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::GoodStanding)), null));
        $this->app->make(SignedAgreementFixture::class)->requireOn($this->areaOf($area->key), $this->placeAgreement, $membersOnly);
        $person = $this->people->person();
        $this->app->make(SignedAgreementFixture::class)->sign($this->placeAgreement, $person);

        $this->scan($tablet, $this->badgeOf($person))->assertStatus(409)->assertJsonPath('error.code', 'alreadySigned');
        $this->assertSame(0, $this->stored(SignatureRequest::class)->where('person_id', $person->id)->count(), 'Nothing left: the members\' agreement is not asked of a nonmember.');
        // Made for everyone again, so no later test at these areas meets an agreement for a set.
        $this->app->make(DocumentRepository::class)->change($membersOnly, new DocumentChange(true, null), null);
    }

    public function test_each_refusal_counts_against_the_key_and_past_the_number_every_call_of_the_key_is_over_the_limit(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->tabletAt($this->ground->area()->key);
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $signed = $this->people->person();
        $this->app->make(SignedAgreementFixture::class)->sign($this->placeAgreement, $signed);
        $number = $this->settings->integer(RateLimitSettings::failuresPerMinute(RateLimitClass::CheckIn));

        $this->scan($tablet, $this->badgeOf($signed))->assertStatus(409);
        for ($guess = 2; $guess <= $number; $guess++) {
            $this->scan($tablet, 'guess '.$guess)->assertStatus(422);
        }

        $pass = $this->app->make(ClassPasses::class)->issue($at['registrations'][1])->text();
        $this->scan($tablet, $pass)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->callOperation('POST', '/api/v1/events/'.$at['event']->public_id.'/checkIns', ['credential' => $pass, 'meetingId' => $at['meetingId']], $this->asHardware($tablet))->assertStatus(429);
        $this->scan($this->tabletAt($this->ground->area()->key), $pass)->assertStatus(201);
    }

    public function test_only_a_key_tied_to_hardware_not_retired_that_holds_the_permission_makes_one_whatever_its_type(): void
    {
        $person = $this->people->person();
        $badge = $this->badgeOf($person);
        [, $asPerson] = $this->signedIn([Permission::EventsSignatureRequestCreate]);
        $this->callOperation('POST', self::PATH, ['credential' => $badge], [...$asPerson, 'Idempotency-Key' => 'person-'.bin2hex(random_bytes(6))])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $bare = KeysAlone::make($this->app, $this->people, [Permission::EventsSignatureRequestCreate]);
        $this->callOperation('POST', self::PATH, ['credential' => $badge], KeysAlone::headers($bare))->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $retired = $this->tabletAt($this->ground->area()->key);
        // Retiring revokes the key too; the piece is marked retired by hand, its key left standing, to hold the
        // operation's own guard.
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($retired): void {
            DB::transaction(static function () use ($retired): void {
                $retired['hardware']->forceFill(['retired_at' => CarbonImmutable::now()])->save();
            });
        });
        $this->scan($retired, $badge)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->scan($this->hardwareOf(HardwareType::Reader), $badge)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(SignatureRequest::class)->where('person_id', $person->id)->count(), 'Nobody made one, and the badge\'s code is unused.');

        // The operation asks the permission and never the type: a reader's key given it makes one at its place.
        $reader = $this->givenTheMaking(HardwareType::Reader);
        $located = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(HardwareService::class)->setLocation($reader['hardware'], $this->areaOf($this->ground->area()->key)));
        $this->assertInstanceOf(Hardware::class, $located);
        $this->scan(['hardware' => $located, 'key' => $reader['key']], $badge)->assertStatus(201);
    }

    public function test_a_wall_display_makes_one_at_its_place_only_while_its_screen_is_sign_an_agreement(): void
    {
        $area = $this->ground->area();
        $display = $this->displayAt($area->key);
        $person = $this->people->person();

        foreach (['whosHere' => null, 'upcomingEvents' => null, 'web page' => 'https://example.org/news', '' => null] as $layout => $url) {
            $this->showOn($display, $url === null ? $layout : '', $url);
            $this->scan($display, $this->badgeOf($person))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertSame(0, $this->stored(SignatureRequest::class)->where('person_id', $person->id)->count(), 'No screen but Sign an agreement made one.');

        $this->showOn($display, 'signAgreement', null);
        $made = $this->scan($display, $this->badgeOf($person))->assertStatus(201)->assertJsonPath('agreement.documentId', $this->placeAgreement->public_id);
        $this->assertSame($this->keyOf($display)->id, $this->requestOf($made)->made_by_integration_key_id);

        // A display located at a tool asks what the tool's area and the areas above it require.
        $atTool = $this->hardwareOf(HardwareType::WallDisplay);
        $tool = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Tool => $this->app->make(Tools::class)->create('Laser '.bin2hex(random_bytes(3)), $this->areaOf($area->key)));
        $located = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(HardwareService::class)->setLocation($atTool['hardware'], $tool));
        $this->assertInstanceOf(Hardware::class, $located);
        $atTool = ['hardware' => $located, 'key' => $atTool['key']];
        $this->showOn($atTool, 'signAgreement', null);
        $this->scan($atTool, $this->badgeOf($this->people->person()))->assertStatus(201)->assertJsonPath('agreement.documentId', $this->placeAgreement->public_id);
    }

    public function test_a_tablet_located_nowhere_asks_what_the_areas_at_the_top_list(): void
    {
        $top = $this->app->make(AreaFixture::class)->area('Top');
        $topRules = $this->agreement('Site rules');
        $this->app->make(SignedAgreementFixture::class)->requireOn($this->areaOf($top->key), $topRules);
        try {
            $made = $this->scan($this->hardwareOf(), $this->badgeOf($this->people->person()))->assertStatus(201);
            $asked = array_map(static fn (array $one): mixed => $one['documentId'], (array) $made->json('place.toSign'));
            $this->assertContains($topRules->public_id, $asked);
            $this->assertNotContains($this->placeAgreement->public_id, $asked, 'Nothing of the test\'s building, which is not at the top.');
        } finally {
            $this->app->make(AreaFixture::class)->retire($top);
        }
    }

    public function test_the_same_idempotency_key_makes_one_request_with_one_secret(): void
    {
        $tablet = $this->tabletAt($this->ground->area()->key);
        $person = $this->people->person();
        $badge = $this->badgeOf($person);

        $first = $this->scan($tablet, $badge, 'same-press')->assertStatus(201);
        $again = $this->scan($tablet, $badge, 'same-press')->assertStatus(201);

        $this->assertSame([$first->json('id'), $first->json('secret')], [$again->json('id'), $again->json('secret')]);
        $this->assertSame(1, $this->stored(SignatureRequest::class)->where('person_id', $person->id)->count());
    }

    public function test_an_adult_signs_at_the_tablet_with_the_type_shown_and_the_place_moves_on(): void
    {
        $area = $this->ground->area();
        $near = $this->agreement('Shop rules');
        $this->app->make(SignedAgreementFixture::class)->requireOn($this->areaOf($area->key), $near);
        $tablet = $this->tabletAt($area->key);
        $person = $this->people->person();
        $made = $this->scan($tablet, $this->badgeOf($person))->assertStatus(201);

        $this->signAs($made, $near)->assertStatus(200)->assertJsonPath('status', 'signed')
            ->assertJsonCount(1, 'place.toSign')->assertJsonPath('place.toSign.0.documentId', $this->placeAgreement->public_id);
        $signature = $this->stored(AgreementSignature::class)->where('signature_request_id', $this->requestOf($made)->id)->sole();
        $this->assertSame([AgreementSigningPlace::CheckInTablet, AccessCredentialType::Badge, null], [$signature->place, $signature->credential_type, $signature->pointed_by_person_id]);

        $next = $this->scan($tablet, $this->badgeOf($person))->assertStatus(201)->assertJsonPath('agreement.documentId', $this->placeAgreement->public_id);
        $this->signAs($next, $this->placeAgreement)->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('place.toSign', []);
    }

    public function test_a_person_under_18_signs_both_parts_through_the_one_request_and_one_with_no_age_signs_as_an_adult(): void
    {
        $tablet = $this->tabletAt($this->ground->area()->key);
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $made = $this->scan($tablet, $this->badgeOf($minor))->assertStatus(201)->assertJsonPath('stillToSign', ['person', 'guardian']);

        $this->signAs($made, $this->placeAgreement)->assertStatus(422)->assertJsonPath('error.code', 'signerNeeded');
        $this->signAs($made, $this->placeAgreement, ['signer' => 'person'])->assertStatus(200)->assertJsonPath('status', 'open');
        $this->signAs($made, $this->placeAgreement, ['signer' => 'guardian', 'nameAsSigned' => 'Any Parent Typed'])->assertStatus(200)->assertJsonPath('status', 'signed');
        $parts = $this->stored(AgreementSignature::class)->where('signature_request_id', $this->requestOf($made)->id)->orderBy('id')->get();
        $this->assertSame([[AgreementSigningPlace::CheckInTablet, false], [AgreementSigningPlace::CheckInTablet, true]], $parts->map(static fn (AgreementSignature $part): array => [$part->place, $part->signed_by_guardian_not_on_record])->all());

        $tail = bin2hex(random_bytes(4));
        $unknown = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: "Sample Person {$tail}", email: "person-{$tail}@example.org"));
        $forUnknown = $this->scan($tablet, $this->badgeOf($unknown))->assertStatus(201)->assertJsonPath('stillToSign', ['person']);
        $this->signAs($forUnknown, $this->placeAgreement)->assertStatus(200)->assertJsonPath('status', 'signed');
    }

    public function test_it_stands_open_while_its_key_holds_the_permission_and_ends_once_revoked_or_retired(): void
    {
        $revokedTablet = $this->tabletAt($this->ground->area()->key);
        $retiredTablet = $this->tabletAt($this->ground->area()->key);
        $first = $this->scan($revokedTablet, $this->badgeOf($this->people->person()))->assertStatus(201);
        $second = $this->scan($retiredTablet, $this->badgeOf($this->people->person()))->assertStatus(201);
        $this->assertSame(['open', 'open'], [$this->statusOf($first), $this->statusOf($second)]);

        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), function () use ($revokedTablet, $retiredTablet): void {
            $this->app->make(IntegrationKeyService::class)->revoke($this->keyOf($revokedTablet));
            $this->app->make(HardwareService::class)->retire($retiredTablet['hardware']);
        });

        $this->assertSame(['ended', 'ended'], [$this->statusOf($first), $this->statusOf($second)]);
        $this->signAs($first, $this->placeAgreement)->assertStatus(422)->assertJsonPath('error.code', 'signatureRequestRefused');
    }

    public function test_a_newer_tablet_code_ends_an_onboarding_code_and_the_reverse_and_it_shows_in_the_persons_list(): void
    {
        $tablet = $this->tabletAt($this->ground->area()->key);
        $person = $this->people->person();
        [, $asAdmin] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        $onboarding = $this->pressForPerson($person, $asAdmin)->assertStatus(201);
        $atTablet = $this->scan($tablet, $this->badgeOf($person))->assertStatus(201);
        $this->assertSame(['ended', 'open'], [$this->statusOf($onboarding), $this->statusOf($atTablet)]);
        $again = $this->pressForPerson($person, $asAdmin)->assertStatus(201);
        $this->assertSame(['ended', 'open'], [$this->statusOf($atTablet), $this->statusOf($again)]);

        $listed = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/signatureRequests', headers: $asAdmin)->assertStatus(200);
        $mine = array_values(array_filter((array) $listed->json('items'), static fn (array $item): bool => $item['id'] === $atTablet->json('id')));
        $this->assertCount(1, $mine);
        $this->assertSame('ended', $mine[0]['status']);
        $this->assertIsArray($mine[0]['place']);
    }

    /**
     * Scan a credential at a tablet, as its key.
     *
     * @param  array{hardware: Hardware, key: string}  $tablet  The tablet.
     * @param  string  $credential  What was scanned.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @return TestResponse<Response>
     */
    private function scan(array $tablet, string $credential, ?string $key = null): TestResponse
    {
        $headers = $this->asHardware($tablet);
        if ($key !== null) {
            $headers['Idempotency-Key'] = $key.'-'.$tablet['hardware']->public_id;
        }

        return $this->callOperation('POST', self::PATH, ['credential' => $credential], $headers);
    }

    /**
     * A piece of hardware of another type than a tablet, its key given the permission to make a signature
     * request beside nothing else.
     *
     * @param  HardwareType  $type  Its type.
     * @return array{hardware: Hardware, key: string}
     */
    private function givenTheMaking(HardwareType $type): array
    {
        $adder = $this->people->person();
        $hardware = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(HardwareService::class)->add(ucfirst($type->value).' '.bin2hex(random_bytes(3)), $type, ActedBy::person($adder)));
        $this->assertInstanceOf(Hardware::class, $hardware);

        return ['hardware' => $hardware, 'key' => DeviceKeys::make($this->app, $hardware, $adder->publicId(), [Permission::EventsSignatureRequestCreate])->text->text()];
    }

    /**
     * A check-in tablet added and set up, located at an area.
     *
     * @param  int  $areaKey  The area's row key.
     * @return array{hardware: Hardware, key: string}
     */
    private function tabletAt(int $areaKey): array
    {
        $tablet = $this->hardwareOf();
        $located = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(HardwareService::class)->setLocation($tablet['hardware'], $this->areaOf($areaKey)));
        $this->assertInstanceOf(Hardware::class, $located);

        return ['hardware' => $located, 'key' => $tablet['key']];
    }

    /**
     * A wall display added and set up, located at an area, with no screen set.
     *
     * @param  int  $areaKey  The area's row key.
     * @return array{hardware: Hardware, key: string}
     */
    private function displayAt(int $areaKey): array
    {
        $display = $this->hardwareOf(HardwareType::WallDisplay);
        $located = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(HardwareService::class)->setLocation($display['hardware'], $this->areaOf($areaKey)));
        $this->assertInstanceOf(Hardware::class, $located);

        return ['hardware' => $located, 'key' => $display['key']];
    }

    /**
     * Set what a piece shows.
     *
     * @param  array{hardware: Hardware, key: string}  $piece  The piece.
     * @param  string  $layout  The layout; empty for none.
     * @param  ?string  $url  The web page; null for none.
     */
    private function showOn(array $piece, string $layout, ?string $url): void
    {
        $set = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(HardwareService::class)->setScreen($piece['hardware'], new Screen($layout, [], $url)));
        $this->assertInstanceOf(Hardware::class, $set);
    }

    /**
     * Set the types of credential a tablet's record reads.
     *
     * @param  array{hardware: Hardware, key: string}  $tablet  The tablet.
     * @param  list<AccessCredentialType>  $types  The types.
     */
    private function setTypes(array $tablet, array $types): void
    {
        $set = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(HardwareService::class)->setCredentialTypes($tablet['hardware'], $types));
        $this->assertInstanceOf(Hardware::class, $set);
    }

    /**
     * An area's record by its row key.
     *
     * @param  int  $areaKey  The row key.
     */
    private function areaOf(int $areaKey): Area
    {
        return $this->stored(Area::class)->whereKey($areaKey)->firstOrFail();
    }

    /**
     * A new agreement that must be signed, listed nowhere yet.
     *
     * @param  string  $title  The start of its title.
     */
    private function agreement(string $title): Document
    {
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create($title.' '.bin2hex(random_bytes(3)), 'Read this first.', [], null));
        $this->assertInstanceOf(Document::class, $made);

        return $made;
    }

    /**
     * The request a scan made, as stored.
     *
     * @param  TestResponse<Response>  $made  The scan's answer.
     */
    private function requestOf(TestResponse $made): SignatureRequest
    {
        return $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
    }

    /**
     * Sign an agreement through a request at its current version, as anyone with its secret.
     *
     * @param  TestResponse<Response>  $made  The answer that made it.
     * @param  Document  $agreement  The agreement it asks.
     * @param  array<string, mixed>  $more  More of the body, or fields in place of the usual ones.
     * @return TestResponse<Response>
     */
    private function signAs(TestResponse $made, Document $agreement, array $more = []): TestResponse
    {
        $version = $this->app->make(TestAgreements::class)->currentVersions([$agreement])[$agreement->id];
        $body = ['secret' => (string) $made->json('secret'), 'documentId' => $agreement->public_id, 'versionNumber' => $version->number, 'nameAsSigned' => 'Sample Signer', ...$more];

        return $this->callOperation('POST', '/api/v1/signatureRequests/'.$made->json('id').'/agreementSignatures', $body, ['Idempotency-Key' => 'sign-'.$this->unknownId()->value]);
    }

    /**
     * Press Show code for a person at onboarding.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The admin's headers.
     * @return TestResponse<Response>
     */
    private function pressForPerson(Person $person, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/signatureRequests', ['documentId' => $this->placeAgreement->public_id, 'delivery' => 'code'], [...$as, 'Idempotency-Key' => 'person-sign-'.$this->unknownId()->value]);
    }

    /**
     * That a scan was answered as a code not known, in the tablet's words, naming nobody.
     *
     * @param  TestResponse<Response>  $refused  The answer.
     * @param  string  $what  What was scanned.
     * @param  list<Person>  $people  Whom it must not name.
     */
    private function assertUnknown(TestResponse $refused, string $what, array $people): void
    {
        $refused->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'credentialUnknown');
        $this->assertSame('This code is not known. Show your badge or your pass again.', $refused->json('error.message'), $what);
        $this->assertNamesNobody($refused, $people);
    }

    /**
     * That an answer names none of some people.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  list<Person>  $people  The people.
     */
    private function assertNamesNobody(TestResponse $response, array $people): void
    {
        foreach ($people as $person) {
            foreach ([$person->display_name, $person->public_id] as $word) {
                $this->assertFalse(str_contains((string) $response->getContent(), $word), 'The answer names nobody.');
            }
        }
    }

    /**
     * A badge's code a phone enrolled for a person made a second ago.
     *
     * @param  Person  $person  Whose it is.
     */
    private function badgeOf(Person $person): string
    {
        $phone = $this->phoneOf($person);

        return $phone['key']->code($person->public_id, $phone['enrollment']->public_id, now()->getTimestamp() - 1);
    }

    /**
     * A phone with a badge enrolled for a person, at the real time, the clock then put back where the test
     * had it, as the scan tests enroll one.
     *
     * @param  Person  $person  Whose it is.
     * @return array{key: PhoneKey, enrollment: BadgeEnrollment}
     */
    private function phoneOf(Person $person): array
    {
        $key = PhoneKey::make();
        $moved = CarbonImmutable::now();
        $ahead = $moved > new \DateTimeImmutable;
        if ($ahead) {
            $this->travelBack();
        }
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $key->publicKey(), 'Sample phone');
        if ($ahead) {
            $this->travelTo($moved);
        }
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);

        return ['key' => $key, 'enrollment' => $enrollment];
    }
}
