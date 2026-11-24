<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Agreements\Agreements;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\Permission;
use App\Models\Agreements\AgreementSignature;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Models\Registrations\SignatureRequest;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\SignatureRequestNotices;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Notifications\NotificationTarget;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * A signature made at a check-in tablet (docs/design.md AGR-2, HW-11, EVT-9, SEC-17): it signs at the place
 * `checkInTablet`, keeps the type of credential the person's check-in was made by (a badge, a class pass, or
 * none for a tapped name) and the person who had pointed the tablet at the class, each copied once at
 * signing, so a release or a pointing afterwards changes nothing; a link a tablet's key emailed signs at the
 * check-in with neither; a tablet pointed by a key keeps nobody;
 * both parts of a person under 18 carry them; the instructor's own code on a scanned check-in signs at the
 * check-in with neither; nothing a caller sends sets either; the type is shown with the signature and who
 * pointed the tablet only to a caller who sees what admins record of the person; and the badge's code is
 * kept nowhere and logged nowhere.
 */
final class CheckInTabletSignatureTest extends CheckInTabletTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_a_badge_scanned_at_a_tablet_signs_there_with_the_badge_and_who_pointed_it_and_a_release_and_a_new_pointing_change_nothing(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->pointed($at['event'], $at['teacher']);
        $person = $at['people'][0];
        $phone = $this->phoneOf($person);
        $badge = $phone['key']->code($person->public_id, $phone['enrollment']->public_id, now()->getTimestamp() - 1);
        $scanned = $this->scanAtTablet($at, $badge, $tablet)->assertStatus(201)->assertJsonPath('credentialType', 'badge');
        $made = $this->press((string) $scanned->json('id'), $this->asHardware($tablet))->assertStatus(201);

        $this->sign($made)->assertStatus(200)->assertJsonPath('status', 'signed');

        $signature = $this->signatureThrough($made);
        $this->assertSame([AgreementSigningPlace::CheckInTablet, AccessCredentialType::Badge, $at['teacherPerson']->id], [$signature->place, $signature->credential_type, $signature->pointed_by_person_id]);
        $this->release($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(204);
        [$admin, $asAdmin] = $this->signedIn([Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView]);
        $this->point($at['event'], $tablet['hardware']->public_id, $asAdmin)->assertStatus(200);
        $again = $this->stored(AgreementSignature::class)->whereKey($signature->id)->sole();
        $this->assertSame([AgreementSigningPlace::CheckInTablet, AccessCredentialType::Badge, $at['teacherPerson']->id], [$again->place, $again->credential_type, $again->pointed_by_person_id], 'Kept as it was signed, whoever points the tablet later.');
        $this->assertNotSame($admin->id, $again->pointed_by_person_id);

        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertFalse(str_contains($logged, $badge), 'No log line holds the badge\'s code.');
        foreach (['agreement_signatures', 'audit_entries', 'signature_requests', 'idempotency_keys', 'event_check_ins'] as $table) {
            $this->assertFalse(TableText::anyHolds([$table], $badge), "Nothing in {$table} holds the badge's code.");
        }
    }

    public function test_a_class_pass_keeps_the_class_pass_and_a_tapped_name_keeps_no_credential(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->pointed($at['event'], $at['teacher']);
        [$tapped, $byPass] = $at['registrations'];
        $pass = $this->app->make(ClassPasses::class)->issue($byPass)->text();
        $passCheckIn = $this->scanAtTablet($at, $pass, $tablet)->assertStatus(201)->assertJsonPath('credentialType', 'classPass');
        $nameCheckIn = $this->checkIn($at['event'], $tapped, $this->meetings($at['event'])[0], $this->asHardware($tablet))->assertStatus(201)->assertJsonPath('credentialType', null);

        $byPassMade = $this->press((string) $passCheckIn->json('id'), $this->asHardware($tablet))->assertStatus(201);
        $byNameMade = $this->press((string) $nameCheckIn->json('id'), $this->asHardware($tablet))->assertStatus(201);
        $this->sign($byPassMade)->assertStatus(200);
        $this->sign($byNameMade)->assertStatus(200);

        $passSigned = $this->signatureThrough($byPassMade);
        $nameSigned = $this->signatureThrough($byNameMade);
        $this->assertSame([AgreementSigningPlace::CheckInTablet, AccessCredentialType::ClassPass, $at['teacherPerson']->id], [$passSigned->place, $passSigned->credential_type, $passSigned->pointed_by_person_id]);
        $this->assertSame([AgreementSigningPlace::CheckInTablet, null, $at['teacherPerson']->id], [$nameSigned->place, $nameSigned->credential_type, $nameSigned->pointed_by_person_id], 'A tapped name is taken as before, and says no credential was shown.');
    }

    public function test_the_instructors_own_code_on_a_check_in_scanned_at_a_tablet_signs_at_the_check_in_with_neither(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->pointed($at['event'], $at['teacher']);
        $pass = $this->app->make(ClassPasses::class)->issue($at['registrations'][1])->text();
        $scanned = $this->scanAtTablet($at, $pass, $tablet)->assertStatus(201);
        $made = $this->press((string) $scanned->json('id'), $at['teacher'])->assertStatus(201);

        $this->sign($made)->assertStatus(200);

        $signature = $this->signatureThrough($made);
        $this->assertSame([AgreementSigningPlace::CheckIn, null, null], [$signature->place, $signature->credential_type, $signature->pointed_by_person_id]);
    }

    public function test_a_link_a_tablets_key_emailed_signs_at_the_check_in_with_neither_and_its_code_signs_at_the_tablet(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->pointed($at['event'], $at['teacher']);
        [$emailed, $coded] = $at['registrations'];
        $meeting = $this->meetings($at['event'])[0];
        $emailedIn = $this->checkIn($at['event'], $emailed, $meeting, $this->asHardware($tablet))->assertStatus(201);
        $pass = $this->app->make(ClassPasses::class)->issue($coded)->text();
        $codedIn = $this->scanAtTablet($at, $pass, $tablet)->assertStatus(201);
        $byLink = $this->email((string) $emailedIn->json('id'), $this->asHardware($tablet))->assertStatus(201);
        $byCode = $this->press((string) $codedIn->json('id'), $this->asHardware($tablet))->assertStatus(201);

        $token = $this->exchanged($this->secretOf($this->mailTo($at['people'][0]->id)));
        $version = $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id];
        $this->callOperationFromRead('POST', '/api/v1/signatureRequests/'.$byLink->json('id').'/agreementSignatures', ['documentId' => $this->placeAgreement->public_id, 'versionNumber' => $version->number, 'nameAsSigned' => 'Sample Signer'], [...$token, 'Idempotency-Key' => 'sign-'.$this->unknownId()->value])->assertStatus(200);
        $this->sign($byCode)->assertStatus(200);

        $linked = $this->signatureThrough($byLink);
        $this->assertSame([AgreementSigningPlace::CheckIn, null, null], [$linked->place, $linked->credential_type, $linked->pointed_by_person_id], 'A link is signed on the person\'s own phone, wherever they are.');
        $coded = $this->signatureThrough($byCode);
        $this->assertSame([AgreementSigningPlace::CheckInTablet, AccessCredentialType::ClassPass, $at['teacherPerson']->id], [$coded->place, $coded->credential_type, $coded->pointed_by_person_id]);
    }

    public function test_a_tablet_pointed_by_a_key_keeps_nobody_as_who_pointed_it(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $key = KeysAlone::make($this->app, $this->people, [Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView]);
        $this->point($at['event'], $tablet['hardware']->public_id, KeysAlone::headers($key))->assertStatus(200);
        $arrived = $this->checkIn($at['event'], $at['registrations'][0], $this->meetings($at['event'])[0], $this->asHardware($tablet))->assertStatus(201);
        $made = $this->press((string) $arrived->json('id'), $this->asHardware($tablet))->assertStatus(201);

        $this->sign($made)->assertStatus(200);

        $signature = $this->signatureThrough($made);
        $this->assertSame([AgreementSigningPlace::CheckInTablet, null, null], [$signature->place, $signature->credential_type, $signature->pointed_by_person_id]);
    }

    public function test_both_parts_of_a_person_under_18_carry_the_credential_and_who_pointed_the_tablet(): void
    {
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $at = $this->classAtItsStart([$minor]);
        $tablet = $this->pointed($at['event'], $at['teacher']);
        $pass = $this->app->make(ClassPasses::class)->issue($at['registrations'][2])->text();
        $scanned = $this->scanAtTablet($at, $pass, $tablet)->assertStatus(201)->assertJsonPath('eventRegistrationId', $at['registrations'][2]->public_id);
        $made = $this->press((string) $scanned->json('id'), $this->asHardware($tablet))->assertStatus(201);

        $this->sign($made, ['nameAsSigned' => $minor->display_name, 'signer' => 'person'])->assertStatus(200)->assertJsonPath('status', 'open');
        $this->sign($made, ['nameAsSigned' => 'Any Parent Typed', 'signer' => 'guardian'])->assertStatus(200)->assertJsonPath('status', 'signed');

        $parts = $this->stored(AgreementSignature::class)->where('signature_request_id', $this->requestOf($made)->id)->orderBy('id')->get();
        $this->assertSame(
            [[AgreementSigningPlace::CheckInTablet, AccessCredentialType::ClassPass, $at['teacherPerson']->id, false], [AgreementSigningPlace::CheckInTablet, AccessCredentialType::ClassPass, $at['teacherPerson']->id, true]],
            $parts->map(static fn (AgreementSignature $part): array => [$part->place, $part->credential_type, $part->pointed_by_person_id, $part->signed_by_guardian_not_on_record])->all(),
        );
    }

    public function test_a_credential_type_or_who_pointed_the_tablet_sent_with_a_signature_is_refused_and_nothing_is_recorded(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->pointed($at['event'], $at['teacher']);
        $arrived = $this->checkIn($at['event'], $at['registrations'][0], $this->meetings($at['event'])[0], $this->asHardware($tablet))->assertStatus(201);
        $made = $this->press((string) $arrived->json('id'), $this->asHardware($tablet))->assertStatus(201);

        $this->sign($made, ['credentialType' => 'badge'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->sign($made, ['pointedBy' => $at['teacherPerson']->public_id])->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('signature_request_id', $this->requestOf($made)->id)->count());
    }

    public function test_the_credential_is_shown_with_the_signature_and_who_pointed_the_tablet_only_to_a_caller_who_sees_what_admins_record(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->pointed($at['event'], $at['teacher']);
        [, $byPass] = $at['registrations'];
        $person = $at['people'][1];
        $pass = $this->app->make(ClassPasses::class)->issue($byPass)->text();
        $scanned = $this->scanAtTablet($at, $pass, $tablet)->assertStatus(201);
        $made = $this->press((string) $scanned->json('id'), $this->asHardware($tablet))->assertStatus(201);
        $this->sign($made)->assertStatus(200);
        $signatureId = $this->signatureThrough($made)->public_id;
        [, $asAdmin] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $asOwn] = $this->signedIn(person: $person);

        $seen = $this->signatureOf($person, $asAdmin, $signatureId);
        $this->assertSame(['checkInTablet', 'classPass', ['id' => $at['teacherPerson']->public_id, 'name' => $at['teacherPerson']->display_name]], [$seen['place'], $seen['credentialType'], self::named(is_array($seen['pointedBy'] ?? null) ? $seen['pointedBy'] : null)]);
        $this->assertArrayNotHasKey('pointedByPersonId', $seen);
        $own = $this->signatureOf($person, $asOwn, $signatureId);
        $this->assertSame(['checkInTablet', 'classPass'], [$own['place'], $own['credentialType']]);
        $this->assertArrayNotHasKey('pointedBy', $own, 'Who pointed the tablet is what admins record, not shown to the person who signed.');
    }

    public function test_who_pointed_the_tablet_is_named_for_each_signature_in_statements_that_do_not_grow_with_the_signatures(): void
    {
        $this->newAgreement();
        $person = $this->people->withSignIn();
        [$instructor, $other] = [$this->people->withSignIn(), $this->people->withSignIn()];
        [, $asAdmin] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $read = '/api/v1/people/'.$person->public_id.'?include=agreements';
        $this->signedAtTablet($person, $instructor);
        $this->callOperation('GET', $read, headers: $asAdmin)->assertStatus(200);

        $one = $this->statementsOf($read, $asAdmin);
        $this->signedAtTablet($person, $instructor);
        $this->signedAtTablet($person, $instructor);
        $three = $this->statementsOf($read, $asAdmin);
        $this->assertSame($one, $three, 'Who pointed each tablet is read with the others, never once a signature.');

        $this->signedAtTablet($person, $other);
        // Every page of the person's agreements is read: the tests of one run share one database, so the
        // agreement need not stand on the first page.
        $named = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/agreements?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $asAdmin)->assertStatus(200);
            foreach ((array) $page->json('items') as $agreement) {
                foreach ((array) ($agreement['signatures'] ?? []) as $signature) {
                    $named[] = self::named(is_array($signature['pointedBy'] ?? null) ? $signature['pointedBy'] : null);
                }
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $byName = static fn (Person $pointer): array => ['id' => $pointer->public_id, 'name' => $pointer->display_name];
        $this->assertEqualsCanonicalizing([$byName($other), $byName($instructor), $byName($instructor), $byName($instructor)], $named);
    }

    /**
     * A tablet added, set up and pointed at a class by a caller.
     *
     * @param  Event  $event  The class.
     * @param  array<string, string>  $as  Who points it.
     * @return array{hardware: Hardware, key: string}
     */
    private function pointed(Event $event, array $as): array
    {
        $tablet = $this->hardwareOf();
        $this->point($event, $tablet['hardware']->public_id, $as)->assertStatus(200)->assertJsonPath('pointedHere', true);

        return $tablet;
    }

    /**
     * Scan a credential at a tablet to check a person in at a class's meeting.
     *
     * @param  array{event: Event, meetingId: string}  $at  The class.
     * @param  string  $credential  The code scanned.
     * @param  array{hardware: Hardware, key: string}  $tablet  The tablet.
     * @return TestResponse<Response>
     */
    private function scanAtTablet(array $at, string $credential, array $tablet): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/events/'.$at['event']->public_id.'/checkIns', ['credential' => $credential, 'meetingId' => $at['meetingId']], $this->asHardware($tablet));
    }

    /**
     * The request a press made, as stored.
     *
     * @param  TestResponse<Response>  $made  The press's answer.
     */
    private function requestOf(TestResponse $made): SignatureRequest
    {
        return $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
    }

    /**
     * The one signature given through a request, as stored.
     *
     * @param  TestResponse<Response>  $made  The press's answer.
     */
    private function signatureThrough(TestResponse $made): AgreementSignature
    {
        return $this->stored(AgreementSignature::class)->where('signature_request_id', $this->requestOf($made)->id)->sole();
    }

    /**
     * Record the agreement signed by a person at a check-in tablet, with a badge shown, as one person had
     * pointed it.
     *
     * @param  Person  $person  Who signs.
     * @param  Person  $pointer  Who had pointed the tablet.
     */
    private function signedAtTablet(Person $person, Person $pointer): void
    {
        $version = $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id];
        $signed = DB::transaction(fn (): object => $this->app->make(Agreements::class)->record(new SignatureToRecord($version, $person, $person->display_name, AgreementSigningPlace::CheckInTablet, credentialType: AccessCredentialType::Badge, pointedByPersonKey: $pointer->id)));
        $this->assertNotInstanceOf(Refusal::class, $signed);
    }

    /**
     * A person's summary as an answer gives it, without its tag.
     *
     * @param  ?array<string, mixed>  $summary  The answer's field: the summary's fields, or null.
     * @return ?array{id: mixed, name: mixed} Null where the field is null.
     */
    private static function named(?array $summary): ?array
    {
        return $summary === null ? null : ['id' => $summary['id'] ?? null, 'name' => $summary['name'] ?? null];
    }

    /**
     * The number of statements one read of a path takes.
     *
     * @param  string  $uri  The path, with its query.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function statementsOf(string $uri, array $as): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', $uri, headers: $as)->assertStatus(200);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * One signature of a person, out of their agreements read by a caller, page after page, by its id.
     *
     * @param  Person  $person  Whose.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $signatureId  The signature's id.
     * @return array<string, mixed>
     */
    private function signatureOf(Person $person, array $as, string $signatureId): array
    {
        $cursor = null;
        do {
            $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/agreements?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $read->json('items') as $agreement) {
                foreach ((array) ($agreement['signatures'] ?? []) as $signature) {
                    if (($signature['id'] ?? null) === $signatureId) {
                        return $signature;
                    }
                }
            }
            $cursor = $read->json('nextCursor');
        } while (is_string($cursor));
        $this->fail('The signature is in the person\'s agreements.');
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
