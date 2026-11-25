<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Audit\MigrationWindow;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\SentToPersonColumn;
use App\Services\Registrations\SignatureRequestEmails;
use App\Services\Registrations\SignatureRequestNotices;
use App\Services\Registrations\SignatureRequestReferenceHolder;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\People\NewPerson;
use App\Support\People\PersonMerge;
use App\Support\PublicId;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * Email the link (docs/design.md AGR-6, AGR-8, EVT-11, MEM-21, SEC-14, SEC-32): the full set, as for a
 * credential that signs a legal agreement. An instructor of the class and an admin who takes any class's
 * attendance send it; an instructor of another class, the attendee, a personal token and a key are
 * refused. It goes to the address on record, or to one typed for that one message, which changes nothing
 * on the record; for a person under 18 to each guardian on record first. With no address it is refused
 * naming the field. Each person and each guardian on record, for one check-in, and each class are sent at
 * most a set number, the class's with Retry-After, and a typed address is counted under the count every
 * typed address shares. Until the migration that keeps whom a link went to, the way is not offered.
 * One key twice sends one; an ended request sends nothing; each mail names nobody and carries nothing
 * typed. No address or secret reaches a log line or a job.
 */
final class SignatureRequestEmailTest extends SignatureRequestsTestCase
{
    public function test_the_link_goes_to_the_address_on_record_and_names_nobody(): void
    {
        $at = $this->arrivedWaiting();
        $address = $this->addressOf($at['person']);

        $made = $this->email($at['checkInId'], $at['as'])->assertStatus(201)->assertJsonPath('status', 'open')->assertJsonPath('delivery', 'email')
            ->assertJsonPath('addressTyped', false)->assertJsonPath('addressHint', mb_substr($address, 0, 1).'•••@e•••.org')->assertJsonMissingPath('secret');
        $this->assertNotNull($made->json('createdAt'));
        $stored = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertSame([$address, false, $at['person']->id, null], [$stored->sent_to_address, $stored->address_typed, $stored->sent_to_person_id, $stored->secret_fingerprint]);
        $this->assertEqualsWithDelta(86_400, $stored->created_at->diffInSeconds($stored->expires_at), 1, 'The link type\'s lifetime.');

        $this->sendLinks();
        $mails = $this->notifier->to(SignatureRequestNotices::REQUESTED, $address);
        $this->assertCount(1, $mails);
        $this->assertSame($at['person']->id, $mails[0]->recipient->person?->id);
        $words = implode(' ', $mails[0]->values());
        $this->assertStringContainsString('Liability release', $words);
        $this->assertStringNotContainsString($at['person']->display_name, $words, 'The mail names nobody.');
        $this->assertNotSame('', $this->secretOf($mails[0]));
    }

    public function test_a_typed_address_is_used_for_that_one_message_and_changes_nothing_on_record(): void
    {
        $at = $this->arrivedWaiting();
        $own = $this->addressOf($at['person']);
        $typed = 'typed-'.bin2hex(random_bytes(3)).'@sample.example.net';

        $made = $this->email($at['checkInId'], $at['as'], $typed)->assertStatus(201)->assertJsonPath('addressTyped', true)->assertJsonPath('addressHint', 't•••@s•••.net');
        $stored = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertSame([$typed, true, null], [$stored->sent_to_address, $stored->address_typed, $stored->sent_to_person_id]);
        $this->assertSame($own, $this->addressOf($at['person']), 'The record keeps its own address.');

        $this->sendLinks();
        $mails = $this->notifier->to(SignatureRequestNotices::REQUESTED, $typed);
        $this->assertCount(1, $mails);
        $this->assertTrue($mails[0]->recipient->isAddressAlone(), 'A typed address is nobody\'s on record.');
        $this->assertStringNotContainsString($at['person']->display_name, implode(' ', $mails[0]->values()));
        $this->assertSame([], $this->notifier->to(SignatureRequestNotices::REQUESTED, $own), 'Nothing goes to the address on record.');
    }

    public function test_a_person_under_18_is_sent_to_each_guardian_on_record_and_then_their_own_or_the_typed_address(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $at = $this->arrivedWaiting($minor);
        $made = $this->email($at['checkInId'], $at['as'])->assertStatus(201)->assertJsonPath('stillToSign', ['person', 'guardian']);
        $rows = $this->stored(SignatureRequest::class)->where('event_check_in_id', $this->checkInNow($at['checkInId'])->id)->orderBy('id')->get();
        $this->assertSame([$guardian->id, $minor->id], $rows->pluck('sent_to_person_id')->all(), 'The guardian first, then the person.');
        $this->assertSame($rows->last()?->public_id, $made->json('id'), 'The answer is the last request made.');

        $typed = 'typed-'.bin2hex(random_bytes(3)).'@example.net';
        $this->email($at['checkInId'], $at['as'], $typed)->assertStatus(201);
        $this->sendLinks();
        $this->assertCount(2, $this->notifier->to(SignatureRequestNotices::REQUESTED, $this->addressOf($guardian)), 'The guardian is sent each press\'s.');
        $this->assertCount(1, $this->notifier->to(SignatureRequestNotices::REQUESTED, $this->addressOf($minor)));
        $this->assertCount(1, $this->notifier->to(SignatureRequestNotices::REQUESTED, $typed));

        $alone = $this->arrivedWaiting($this->bornOn(CarbonImmutable::now()->subYears(14)));
        $this->email($alone['checkInId'], $alone['as'])->assertStatus(201);
        $this->assertSame([$alone['person']->id], $this->stored(SignatureRequest::class)->where('event_check_in_id', $this->checkInNow($alone['checkInId'])->id)->pluck('sent_to_person_id')->all(), 'With no guardian on record, their own alone.');
    }

    public function test_with_no_address_to_send_to_it_is_refused_naming_the_field(): void
    {
        $records = $this->app->make(PersonRecords::class);
        $adult = $records->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(3)), dateOfBirth: CarbonImmutable::now()->subYears(30)->toDateTimeImmutable()));
        $minor = $records->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(3)), dateOfBirth: CarbonImmutable::now()->subYears(12)->toDateTimeImmutable()));
        foreach ([$adult, $minor] as $who) {
            $waiting = $this->arrivedWaiting($who);
            $refused = $this->answered($this->email($waiting['checkInId'], $waiting['as']), 422, 'no address')->assertJsonPath('error.code', 'emailNeeded');
            $this->assertSame("You can't send {$who->display_name} the link without an email address. Type one.", $refused->json('error.message'));
            $this->assertNotNull($refused->json('error.fields.email'));
            $this->assertSame(0, $this->stored(SignatureRequest::class)->where('event_check_in_id', $this->checkInNow($waiting['checkInId'])->id)->count());
            $this->email($waiting['checkInId'], $waiting['as'], 'someone@example.org')->assertStatus(201);
        }
    }

    public function test_an_admin_who_takes_every_classes_attendance_sends_it_and_others_are_refused(): void
    {
        $at = $this->arrivedWaiting();
        [$admin, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $made = $this->email($at['checkInId'], $as)->assertStatus(201);
        $this->assertSame($admin->id, $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole()->made_by_person_id);

        $other = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $otherTeacher = $this->people->withSignIn();
        $this->teach($other, [$otherTeacher]);
        $before = $this->stored(SignatureRequest::class)->count();
        $this->answered($this->email($at['checkInId'], $this->signedIn(person: $otherTeacher)[1]), 403, 'an instructor of another class')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->email($at['checkInId'], $this->signedIn(person: $at['person'])[1]), 403, 'the attendee')->assertJsonPath('error.code', 'permissionMissing');
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(PermissionAnswer::class)->forRecord($key, [Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInSignatureRequestMineCreate], $this->checkInNow($at['checkInId'])), 'A key alone reaches no check-in.');
        $this->answered($this->press($at['checkInId'], $at['as'], body: ['delivery' => 'code', 'email' => 'someone@example.org']), 400, 'an address with a code')->assertJsonPath('error.code', 'malformed');
        $this->answered($this->email($at['checkInId'], $at['as'], 'not an address'), 400, 'a malformed address')->assertJsonPath('error.code', 'malformed');
        $this->assertSame($before, $this->stored(SignatureRequest::class)->count(), 'Nothing refused is stored.');
    }

    public function test_one_key_sent_twice_makes_one_request_and_sends_one_mail(): void
    {
        $at = $this->arrivedWaiting();
        $key = 'one-press-'.$this->unknownId()->value;
        $first = $this->email($at['checkInId'], $at['as'], key: $key)->assertStatus(201);
        $this->email($at['checkInId'], $at['as'], key: $key)->assertStatus(201)->assertJsonPath('id', $first->json('id'));

        $this->assertSame(1, $this->stored(SignatureRequest::class)->where('event_check_in_id', $this->checkInNow($at['checkInId'])->id)->count());
        $this->sendLinks();
        $this->assertCount(1, $this->notifier->to(SignatureRequestNotices::REQUESTED, $this->addressOf($at['person'])));
    }

    public function test_a_request_that_ended_before_its_mail_went_sends_none(): void
    {
        $at = $this->arrivedWaiting();
        $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $this->signAgreement($at['person']);

        $this->sendLinks();
        $this->assertSame([], $this->notifier->to(SignatureRequestNotices::REQUESTED, $this->addressOf($at['person'])), 'The person signed another way, so the request ended.');
    }

    public function test_a_person_is_sent_at_most_their_number_not_counting_guardians(): void
    {
        $at = $this->arrivedWaiting();
        foreach ([null, 'one@example.org', null] as $typed) {
            $this->email($at['checkInId'], $at['as'], $typed)->assertStatus(201);
        }
        $refused = $this->answered($this->email($at['checkInId'], $at['as'], 'two@example.org'), 429, 'past the person\'s number')->assertJsonPath('error.code', 'overLimit');
        $this->assertSame("You can't send {$at['person']->display_name} the link again. Show them the code instead.", $refused->json('error.message'));
        $this->assertSame(3, $this->stored(SignatureRequest::class)->where('event_check_in_id', $this->checkInNow($at['checkInId'])->id)->count());
        $this->press($at['checkInId'], $at['as'])->assertStatus(201);

        ['minor' => $minor] = $this->people->guardianAndMinor(15);
        $young = $this->arrivedWaiting($minor);
        $this->settings->set(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_PERSON, 1);
        $this->email($young['checkInId'], $young['as'])->assertStatus(201);
        $this->assertSame(2, $this->stored(SignatureRequest::class)->where('event_check_in_id', $this->checkInNow($young['checkInId'])->id)->count(), 'The guardian\'s and the person\'s, the guardian\'s not counted.');
        $this->answered($this->email($young['checkInId'], $young['as']), 429, 'the person\'s second');
    }

    public function test_a_class_is_sent_at_most_its_number_in_an_hour_with_retry_after(): void
    {
        $at = $this->arrivedWaiting();
        $this->settings->set(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR, 2);
        $this->settings->set(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_PERSON, 10);
        $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $this->travel(10)->minutes();
        $this->email($at['checkInId'], $at['as'])->assertStatus(201);

        $refused = $this->answered($this->email($at['checkInId'], $at['as']), 429, 'past the class\'s number')->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(50 * 60, (int) $refused->headers->get('Retry-After'), 'Until the first of the hour ages out.');
        $this->assertStringStartsWith("You can't send more links for this class until ", (string) $refused->json('error.message'));
        $this->assertStringEndsWith('. Show them the code instead.', (string) $refused->json('error.message'));

        $this->travel(51)->minutes();
        $this->email($at['checkInId'], $at['as'])->assertStatus(201);
    }

    public function test_the_settings_start_at_three_and_thirty_and_never_go_under_one(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        foreach ([RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_PERSON => 3, RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR => 30] as $name => $default) {
            $this->assertNotNull($checks->problem($name, 0));
            $this->assertNull($checks->problem($name, 1));
            $this->assertSame($default, $this->app->make(SettingDeclarations::class)->all()[$name]->default);
        }
    }

    public function test_no_address_or_secret_is_in_a_log_line_or_a_job(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $at = $this->arrivedWaiting();
        $typed = 'typed-'.bin2hex(random_bytes(4)).'@example.net';
        $this->email($at['checkInId'], $at['as'], $typed)->assertStatus(201);
        $this->assertTrue(TableText::anyHolds(['signature_requests'], $typed), 'The request keeps where it went.');
        $this->assertFalse(TableText::anyHolds(['jobs', 'hook_outbox'], $typed), 'No job and no hook holds the address.');

        $this->sendLinks();
        $secret = $this->secretOf($this->notifier->to(SignatureRequestNotices::REQUESTED, $typed)[0]);
        $logged = json_encode($log->entries(), JSON_THROW_ON_ERROR);
        $this->assertTrue($log->has('info', 'A signature request was sent by email'));
        $this->assertStringNotContainsString($typed, $logged, 'No log line holds the address.');
        $this->assertStringNotContainsString(substr($secret, 4), $logged, 'No log line holds the secret.');
        $this->assertFalse(TableText::anyHolds(['jobs', 'signature_requests', 'single_purpose_links', 'audit_entries'], substr($secret, 4)), 'No table holds the secret.');
    }

    public function test_the_roster_gives_where_the_link_would_go_to_whoever_reads_it(): void
    {
        ['minor' => $minor] = $this->people->guardianAndMinor(15);
        $signs = $this->member(null);
        $at = $this->arrivedWaiting(others: [$minor, $signs]);
        $young = $this->stored(Registration::class)->where('event_id', $at['event']->id)->where('person_id', $minor->id)->sole();
        $current = $this->stored(Registration::class)->where('event_id', $at['event']->id)->where('person_id', $signs->id)->sole();
        $this->signAgreement($signs);

        $rows = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/events/'.$at['event']->public_id.'/registrations', headers: $at['as'])->assertStatus(200)->json('items') as $row) {
            $rows[$row['id']] = $row;
        }
        $address = $this->addressOf($at['person']);
        $this->assertSame([mb_substr($address, 0, 1).'•••@e•••.org', false], [$rows[$at['registration']->public_id]['emailHint'], $rows[$at['registration']->public_id]['guardianOnRecord']]);
        $this->assertTrue($rows[$young->public_id]['guardianOnRecord']);
        $this->assertNotNull($rows[$young->public_id]['emailHint']);
        $this->assertSame([null, false], [$rows[$current->public_id]['emailHint'], $rows[$current->public_id]['guardianOnRecord']], 'Current in the agreement.');

        $registrant = $this->app->make(RegistrationAnswers::class)->registrants($at['event'], [$at['registration']])[0];
        $writer = $this->app->make(AnswerWriter::class);
        $attendee = new Caller(CredentialType::Token, $at['person']->publicId(), PublicId::fromBits(random_bytes(16)), [TokenScope::Everything]);
        $this->assertSame([false, false], [array_key_exists('emailHint', $writer->fields($registrant, $attendee)), array_key_exists('guardianOnRecord', $writer->fields($registrant, $attendee))], 'Absent for a caller who does not read the roster.');
    }

    public function test_a_merge_moves_the_person_a_link_went_to_and_before_the_column_the_maker_alone(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        $kept = $this->people->person();
        DB::transaction(function () use ($at, $kept): void {
            $this->app->make(SignatureRequestReferenceHolder::class)->moveReferences(new PersonMerge($at['person'], $kept, null));
        });
        $this->assertSame($kept->id, $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole()->sent_to_person_id);

        $teacherKept = $this->people->person();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE signature_requests DROP COLUMN sent_to_person_id');
            });
            $holder = new SignatureRequestReferenceHolder(new SentToPersonColumn($this->app->make(ConnectionResolverInterface::class)));
            $holder->moveReferences(new PersonMerge($at['teacher'], $teacherKept, null));
            $this->assertSame($teacherKept->id, (int) DB::table('signature_requests')->where('public_id', (string) $made->json('id'))->value('made_by_person_id'), 'The maker moves as before.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_each_guardian_on_record_is_sent_at_most_the_persons_number_for_one_check_in(): void
    {
        $guardian = $this->people->person(42);
        $minor = $this->app->make(PersonRecords::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(3)), dateOfBirth: CarbonImmutable::now()->subYears(12)->toDateTimeImmutable()));
        $this->assertTrue($this->app->make(Guardianships::class)->add($guardian, $minor));
        $at = $this->arrivedWaiting($minor);
        $checkInKey = $this->checkInNow($at['checkInId'])->id;
        for ($press = 0; $press < 3; $press++) {
            $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        }
        $typed = 'typed-'.bin2hex(random_bytes(3)).'@example.net';
        $this->email($at['checkInId'], $at['as'], $typed)->assertStatus(201);
        $this->assertSame([$guardian->id, $guardian->id, $guardian->id, null], $this->stored(SignatureRequest::class)->where('event_check_in_id', $checkInKey)->orderBy('id')->pluck('sent_to_person_id')->all(), 'The fourth press goes to the typed address, and to no guardian again.');

        $this->answered($this->email($at['checkInId'], $at['as']), 429, 'nobody left to send to')->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(4, $this->stored(SignatureRequest::class)->where('event_check_in_id', $checkInKey)->count());
        $this->sendLinks();
        $this->assertCount(3, $this->notifier->to(SignatureRequestNotices::REQUESTED, $this->addressOf($guardian)));
    }

    public function test_a_typed_address_is_counted_under_the_count_every_typed_address_shares(): void
    {
        $second = $this->member(null);
        $at = $this->arrivedWaiting(others: [$second]);
        $secondRegistration = $this->stored(Registration::class)->where('event_id', $at['event']->id)->where('person_id', $second->id)->sole();
        $secondCheckIn = (string) $this->checkIn($at['event'], $secondRegistration, $at['meeting'], $at['as'])->assertStatus(201)->json('id');
        $this->settings->set(RateLimitSettings::TYPED_ADDRESS_PER_TARGET, 1);
        $typed = 'typed-'.bin2hex(random_bytes(4)).'@example.net';

        $this->email($at['checkInId'], $at['as'], $typed)->assertStatus(201);
        $this->answered($this->email($secondCheckIn, $at['as'], strtoupper($typed)), 429, 'the same address typed again for another person')->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(0, $this->stored(SignatureRequest::class)->where('event_check_in_id', $this->checkInNow($secondCheckIn)->id)->count());
    }

    public function test_before_the_migration_of_whom_a_link_went_to_the_email_way_is_not_offered(): void
    {
        $at = $this->arrivedWaiting();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE signature_requests DROP COLUMN sent_to_person_id');
            });
            $this->app->instance(SentToPersonColumn::class, new SentToPersonColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(SignatureRequestEmails::class);

            $this->answered($this->email($at['checkInId'], $at['as']), 503, 'the email way before the migration')->assertJsonPath('error.code', 'unavailable');
            $this->assertSame(0, DB::table('signature_requests')->where('event_check_in_id', $this->checkInNow($at['checkInId'])->id)->count(), 'Nothing is made.');
            $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        } finally {
            DB::rollBack();
        }
    }
}
