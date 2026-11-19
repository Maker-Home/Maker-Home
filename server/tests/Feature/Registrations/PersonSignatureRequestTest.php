<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Agreements\Agreements;
use App\Contracts\People\PersonRecords;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Agreements\AgreementSignature;
use App\Models\People\Person;
use App\Models\Registrations\SignatureRequest;
use App\Services\Agreements\AgreementBook;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Registrations\SignatureRequestNotices;
use App\Support\Agreements\SignatureToRecord;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\People\NewPerson;
use App\Support\Permissions\StartingRoles;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * A signature request made for a person at onboarding (docs/design.md MEM-22, AGR-6, AGR-8, SEC-14,
 * SEC-32): the full set, as for a credential that signs an agreement. Membership, Employee and the System
 * admin make one, by a role; a member, an instructor, a key and a personal token cannot, and a person not
 * given is not found. A code is shown once; a link goes to the address on record or to one typed, and
 * names nobody. A person under 18, a person current in it and an agreement not on file are refused. The
 * person's links for an agreement in a day and the maker's in an hour are limited, and a typed address is
 * counted as every typed address is. One key twice makes one. It is read with its secret, by its link's
 * token and by the staff, with no class; the staff fields go to those who read a roster or record paper,
 * on both types of request. It is signed at the place `onboarding`, and listed for the person and in
 * their read. No secret or address reaches a log line or a job.
 */
final class PersonSignatureRequestTest extends PersonSignatureRequestsTestCase
{
    public function test_membership_employee_and_the_system_admin_make_a_code_shown_once(): void
    {
        foreach ([StartingRoles::MEMBERSHIP, 'Employee', StartingRoles::SYSTEM_ADMIN] as $name) {
            [$admin, $as] = $this->holding($name);
            $person = $this->people->withSignIn();

            $made = $this->pressFor($person, $as)->assertStatus(201)->assertJsonPath('status', 'open')->assertJsonPath('forName', $person->display_name)
                ->assertJsonPath('signer', 'person')->assertJsonPath('event', null)->assertJsonPath('eventCheckInId', null)->assertJsonPath('delivery', 'code')
                ->assertJsonPath('agreement.key', $this->agreement->key)->assertJsonPath('agreement.name', 'Membership agreement')->assertJsonPath('createdBy.id', $admin->public_id);
            $this->assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'), $name);
            $secret = (string) $made->json('secret');
            $this->assertGreaterThanOrEqual(43, strlen($secret), '256 random bits.');
            $stored = $this->storedRequest($made);
            $this->assertSame([null, $person->id, $this->agreement->id, $admin->id, 'code'], [$stored->event_check_in_id, $stored->person_id, $stored->agreement_id, $stored->made_by_person_id, $stored->delivery->value], $name);
            $this->assertNotSame($secret, $stored->secret_fingerprint);
            $this->assertEqualsWithDelta(600, $stored->created_at->diffInSeconds($stored->expires_at), 1, 'Ten minutes.');
        }
    }

    public function test_a_member_an_instructor_a_key_a_personal_token_and_a_person_not_given_are_refused(): void
    {
        ['person' => $person, 'admin' => $admin] = $this->onboarding();
        $before = $this->stored(SignatureRequest::class)->count();

        [, $member] = $this->signedIn(person: $this->member(null));
        $this->answered($this->pressFor($person, $member), 403, 'a member')->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.agreement.recordPaper');
        $at = $this->arrivedWaiting();
        $this->answered($this->pressFor($person, $at['as']), 403, 'an instructor')->assertJsonPath('error.code', 'permissionMissing');
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $admin);
        $this->answered($this->pressFor($person, $personal), 403, 'a personal token')->assertJsonPath('error.code', 'scopeExcludes');
        $keyMaker = $this->people->person();
        $this->give($keyMaker, [Permission::SystemIntegrationKeyManage, Permission::MembersAgreementRecordPaper, Permission::MembersPersonView]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Paper key '.$this->unknownId()->value, [Permission::MembersAgreementRecordPaper, Permission::MembersPersonView], null, null, $keyMaker->publicId()));
        $this->answered($this->pressFor($person, ['MH-Integration-Key' => $made->text->text()]), 401, 'a key, which is no person who pressed')->assertJsonPath('error.code', 'noCredential');
        [, $as] = $this->holding(StartingRoles::MEMBERSHIP);
        $this->answered($this->pressFor($this->unknownId()->value, $as), 404, 'a person not given')->assertJsonPath('error.code', 'notFound');

        $this->assertSame($before, $this->stored(SignatureRequest::class)->count(), 'Nothing refused is stored.');
    }

    public function test_a_person_under_18_a_person_current_in_it_and_an_agreement_not_on_file_are_refused(): void
    {
        ['as' => $as] = $this->onboarding();
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $this->assertSame(
            "{$minor->display_name} is under 18, so a guardian signs for them. Record the guardian's signature on paper.",
            $this->answered($this->pressFor($minor, $as), 422, 'under 18')->assertJsonPath('error.code', 'guardianNeeded')->json('error.message'),
        );
        $this->answered($this->emailFor($minor, $as), 422, 'under 18 by email')->assertJsonPath('error.code', 'guardianNeeded');

        $signed = $this->people->withSignIn();
        $this->signedOnPaper($signed);
        $this->assertSame("{$signed->display_name} has signed this already.", $this->answered($this->pressFor($signed, $as), 409, 'current')->assertJsonPath('error.code', 'alreadySigned')->json('error.message'));

        $person = $this->people->withSignIn();
        $this->answered($this->pressFor($person, $as, ['agreementKey' => 'noSuchAgreement', 'delivery' => 'code']), 422, 'no such agreement')->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields.agreementKey', 'No agreement has this key.');
        $this->answered($this->pressFor($person, $as, ['delivery' => 'code', 'email' => 'someone@example.org']), 400, 'an address with a code')->assertJsonPath('error.code', 'malformed');
        $this->answered($this->pressFor($person, $as, ['delivery' => 'code', 'address' => 'someone@example.org']), 400, 'a field not declared');
        $this->answered($this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/signatureRequests', ['delivery' => 'code'], [...$as, 'Idempotency-Key' => 'k-'.$this->unknownId()->value]), 400, 'no agreement');

        $this->assertSame(0, $this->stored(SignatureRequest::class)->whereIn('person_id', [$minor->id, $signed->id, $person->id])->count(), 'Nothing refused is stored.');
    }

    public function test_a_person_whose_age_is_not_known_signs_for_themselves_as_the_portal_takes_them(): void
    {
        ['as' => $as] = $this->onboarding();
        $unknown = $this->app->make(PersonRecords::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(3))));
        $this->assertNull($unknown->date_of_birth, 'No date of birth on record.');

        $made = $this->pressFor($unknown, $as)->assertStatus(201)->assertJsonPath('status', 'open')->assertJsonPath('signer', 'person');
        $this->assertSame('open', $this->statusOf($made), 'Read as open.');
        $this->signFor($made)->assertStatus(200)->assertJsonPath('status', 'signed');
        $signature = $this->stored(AgreementSignature::class)->where('signature_request_id', $this->storedRequest($made)->id)->sole();
        $this->assertSame([$unknown->id, null, false], [$signature->person_id, $signature->guardian_person_id, $signature->signed_by_guardian_not_on_record]);
    }

    public function test_the_link_goes_to_the_address_on_record_or_one_typed_and_names_nobody(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        ['as' => $as, 'person' => $person] = $this->onboarding();
        $address = $this->addressOf($person);

        $made = $this->emailFor($person, $as)->assertStatus(201)->assertJsonPath('status', 'open')->assertJsonPath('delivery', 'email')->assertJsonPath('event', null)
            ->assertJsonPath('addressTyped', false)->assertJsonPath('addressHint', mb_substr($address, 0, 1).'•••@e•••.org')->assertJsonMissingPath('secret');
        $stored = $this->storedRequest($made);
        $this->assertSame([$address, false, $person->id, null, null], [$stored->sent_to_address, $stored->address_typed, $stored->sent_to_person_id, $stored->secret_fingerprint, $stored->event_check_in_id]);
        $this->assertEqualsWithDelta(86_400, $stored->created_at->diffInSeconds($stored->expires_at), 1, 'The link type\'s lifetime.');
        $this->assertFalse(TableText::anyHolds(['jobs', 'hook_outbox'], $address), 'No job and no hook holds the address.');

        $typed = 'typed-'.bin2hex(random_bytes(3)).'@sample.example.net';
        $other = $this->people->withSignIn();
        $own = $this->addressOf($other);
        $this->emailFor($other, $as, $typed)->assertStatus(201)->assertJsonPath('addressTyped', true)->assertJsonPath('addressHint', 't•••@s•••.net');
        $this->assertSame($own, $this->addressOf($other), 'The record keeps its own address.');

        $this->sendLinks();
        $mails = $this->notifier->to(SignatureRequestNotices::PERSON_REQUESTED, $address);
        $this->assertCount(1, $mails);
        $this->assertSame($person->id, $mails[0]->recipient->person?->id);
        $words = implode(' ', $mails[0]->values());
        $this->assertStringContainsString('Membership agreement', $words);
        $this->assertStringNotContainsString($person->display_name, $words, 'The mail names nobody.');
        $this->assertNotSame('', $this->secretOf($mails[0]));
        $typedMails = $this->notifier->to(SignatureRequestNotices::PERSON_REQUESTED, $typed);
        $this->assertCount(1, $typedMails);
        $this->assertTrue($typedMails[0]->recipient->isAddressAlone(), 'A typed address is nobody\'s on record.');
        $this->assertStringNotContainsString($other->display_name, implode(' ', $typedMails[0]->values()));
        $this->assertSame([], $this->notifier->to(SignatureRequestNotices::PERSON_REQUESTED, $own), 'Nothing goes to the address on record.');
        $this->assertSame([], $this->notifier->to(SignatureRequestNotices::REQUESTED, $address), 'Not the class\'s notice.');

        $logged = json_encode($log->entries(), JSON_THROW_ON_ERROR);
        $this->assertTrue($log->has('info', 'A signature request was sent by email for a person'));
        foreach ([$address, $typed, substr($this->secretOf($mails[0]), 4)] as $secret) {
            $this->assertStringNotContainsString($secret, $logged, 'No address or secret reaches a log line.');
        }
        $this->assertFalse(TableText::anyHolds(['jobs', 'signature_requests', 'single_purpose_links', 'audit_entries'], substr($this->secretOf($mails[0]), 4)), 'No table holds the secret.');
    }

    public function test_with_no_address_to_send_to_it_is_refused_naming_the_field(): void
    {
        ['as' => $as] = $this->onboarding();
        $records = $this->app->make(PersonRecords::class);
        $nobody = $records->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(3)), dateOfBirth: CarbonImmutable::now()->subYears(30)->toDateTimeImmutable()));

        $refused = $this->answered($this->emailFor($nobody, $as), 422, 'no address')->assertJsonPath('error.code', 'emailNeeded');
        $this->assertSame("You can't send {$nobody->display_name} the link without an email address. Type one.", $refused->json('error.message'));
        $this->assertSame('An email address is needed.', $refused->json('error.fields.email'));
        $this->assertSame(0, $this->stored(SignatureRequest::class)->where('person_id', $nobody->id)->count());
    }

    public function test_a_person_is_sent_at_most_their_number_of_links_for_an_agreement_in_a_day(): void
    {
        ['as' => $as, 'person' => $person] = $this->onboarding();
        for ($press = 0; $press < 2; $press++) {
            $this->emailFor($person, $as)->assertStatus(201);
        }
        $this->emailFor($person, $as, 'typed-'.bin2hex(random_bytes(3)).'@example.net')->assertStatus(201);
        $this->assertSame(
            "You can't send {$person->display_name} the link again today. Show them the code instead.",
            $this->answered($this->emailFor($person, $as), 429, 'the fourth in a day')->assertJsonPath('error.code', 'overLimit')->json('error.message'),
        );
        $this->pressFor($person, $as)->assertStatus(201);

        $this->travelTo(CarbonImmutable::now()->addHours(23));
        [, $as] = $this->holding(StartingRoles::MEMBERSHIP);
        $this->answered($this->emailFor($person, $as), 429, 'still within the day');
        $this->travelTo(CarbonImmutable::now()->addHours(1)->addMinute());
        [, $as] = $this->holding(StartingRoles::MEMBERSHIP);
        $this->emailFor($person, $as)->assertStatus(201);
        $this->assertSame(4, $this->stored(SignatureRequest::class)->where('person_id', $person->id)->where('delivery', 'email')->count());
    }

    public function test_a_maker_sends_at_most_their_number_of_links_in_an_hour_with_retry_after(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $this->assertNotNull($checks->problem(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_MAKER_PER_HOUR, 0));
        $this->assertNull($checks->problem(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_MAKER_PER_HOUR, 1));
        $this->settings->set(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_MAKER_PER_HOUR, 2);
        ['as' => $as] = $this->onboarding();
        $this->emailFor($this->people->withSignIn(), $as)->assertStatus(201);
        $this->travelTo(CarbonImmutable::now()->addMinutes(10));
        $this->emailFor($this->people->withSignIn(), $as)->assertStatus(201);

        $refused = $this->answered($this->emailFor($third = $this->people->withSignIn(), $as), 429, 'the third in an hour')->assertJsonPath('error.code', 'overLimit');
        $this->assertSame((string) (50 * 60), $refused->headers->get('Retry-After'), 'Until the first ages out of the hour.');
        $this->assertStringStartsWith("You can't send more links until ", (string) $refused->json('error.message'));
        $this->assertStringEndsWith('. Show the code instead.', (string) $refused->json('error.message'));
        $this->pressFor($third, $as)->assertStatus(201);
        [, $another] = $this->holding(StartingRoles::MEMBERSHIP);
        $this->emailFor($third, $another)->assertStatus(201);

        $this->travelTo(CarbonImmutable::now()->addMinutes(50)->addSecond());
        $this->emailFor($this->people->withSignIn(), $as)->assertStatus(201);
    }

    public function test_a_typed_address_is_counted_under_the_count_every_typed_address_shares(): void
    {
        ['as' => $as] = $this->onboarding();
        $this->settings->set(RateLimitSettings::TYPED_ADDRESS_PER_TARGET, 1);
        $typed = 'typed-'.bin2hex(random_bytes(4)).'@example.net';
        $second = $this->people->withSignIn();

        $this->emailFor($this->people->withSignIn(), $as, $typed)->assertStatus(201);
        $this->answered($this->emailFor($second, $as, strtoupper($typed)), 429, 'the same address typed again for another person')->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(0, $this->stored(SignatureRequest::class)->where('person_id', $second->id)->count());
    }

    public function test_one_key_twice_makes_one_and_sends_one(): void
    {
        ['as' => $as, 'person' => $person] = $this->onboarding();
        $key = 'one-press-'.$this->unknownId()->value;
        $first = $this->pressFor($person, $as, key: $key)->assertStatus(201);
        $repeat = $this->pressFor($person, $as, key: $key)->assertStatus(201);
        $this->assertSame([$first->json('id'), $first->json('secret')], [$repeat->json('id'), $repeat->json('secret')], 'The repeat answers the first.');

        $emailKey = 'one-email-'.$this->unknownId()->value;
        $this->emailFor($person, $as, key: $emailKey)->assertStatus(201);
        $this->emailFor($person, $as, key: $emailKey)->assertStatus(201);
        $this->assertSame(2, $this->stored(SignatureRequest::class)->where('person_id', $person->id)->count());
        $this->sendLinks();
        $this->assertCount(1, $this->notifier->to(SignatureRequestNotices::PERSON_REQUESTED, $this->addressOf($person)));
    }

    public function test_it_is_read_with_its_secret_and_by_its_links_token_with_no_class(): void
    {
        ['as' => $as, 'person' => $person] = $this->onboarding();
        $made = $this->pressFor($person, $as)->assertStatus(201);
        $public = $this->read((string) $made->json('id'), (string) $made->json('secret'))->assertStatus(200)->assertJsonPath('status', 'open')->assertJsonPath('event', null)->assertJsonPath('signer', 'person');
        $this->assertStringContainsString('no-store', (string) $public->headers->get('Cache-Control'));
        $this->assertSame(['id', 'status', 'expiresAt', 'agreement', 'forName', 'signer', 'event'], array_keys((array) $public->json()), 'Nothing else is given.');
        $this->answered($this->read((string) $made->json('id'), 'wrong'.$made->json('secret')), 404, 'a wrong secret');
        $this->answered($this->read((string) $made->json('id'), null), 404, 'no secret from anyone');

        $link = $this->emailFor($person, $as)->assertStatus(201);
        $this->sendLinks();
        $token = $this->exchanged($this->secretOf($this->notifier->to(SignatureRequestNotices::PERSON_REQUESTED, $this->addressOf($person))[0]));
        $this->read((string) $link->json('id'), null, $token)->assertStatus(200)->assertJsonPath('event', null)->assertJsonPath('forName', $person->display_name)->assertJsonMissingPath('createdBy');
        $this->answered($this->read((string) $made->json('id'), null, $token), 404, 'another request by the link\'s token');
    }

    public function test_the_staff_fields_go_to_whoever_reads_a_roster_or_records_paper_on_both_types(): void
    {
        $at = $this->arrivedWaiting();
        ['admin' => $admin, 'as' => $as, 'person' => $person] = $this->onboarding();
        $forPerson = $this->pressFor($person, $as)->assertStatus(201);
        $ofCheckIn = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        [, $paper] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
        [, $roster] = $this->signedIn([Permission::EventsRosterView]);
        [, $neither] = $this->signedIn([Permission::MembersPersonView]);

        foreach ([$forPerson, $ofCheckIn] as $made) {
            foreach ([$paper, $roster] as $holder) {
                $this->read((string) $made->json('id'), (string) $made->json('secret'), $holder)->assertStatus(200)->assertJsonPath('delivery', 'code')->assertJsonPath('addressTyped', false)->assertJsonMissingPath('secret');
            }
            $plain = $this->read((string) $made->json('id'), (string) $made->json('secret'), $neither)->assertStatus(200);
            foreach (['eventCheckInId', 'delivery', 'createdBy', 'createdAt', 'addressHint', 'addressTyped', 'signedAt'] as $field) {
                $plain->assertJsonMissingPath($field);
            }
        }
        $this->read((string) $forPerson->json('id'), null, $paper)->assertStatus(200)->assertJsonPath('createdBy.id', $admin->public_id);
        $this->answered($this->read((string) $forPerson->json('id'), null, $roster), 404, 'a roster reader reads a person\'s request only with its secret');
    }

    public function test_it_is_signed_at_onboarding_in_its_own_agreement_and_announced(): void
    {
        ['as' => $as, 'person' => $person] = $this->onboarding();
        $made = $this->pressFor($person, $as)->assertStatus(201);
        $hooks = DB::table('hook_outbox')->where('name', HookName::AgreementSigned->value)->count();

        $this->answered($this->signFor($made, ['agreementKey' => $this->waiver->key]), 422, 'another agreement')->assertJsonPath('error.code', 'unknownReference');
        $signed = $this->signFor($made)->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('event', null);
        $this->assertStringContainsString('no-store', (string) $signed->headers->get('Cache-Control'));
        $signature = $this->stored(AgreementSignature::class)->where('signature_request_id', $this->storedRequest($made)->id)->sole();
        $this->assertSame([AgreementSigningPlace::Onboarding, $person->id, null, 'Sample Signer', false], [$signature->place, $signature->person_id, $signature->guardian_person_id, $signature->name_as_signed, $signature->signed_by_guardian_not_on_record]);
        $this->assertTrue($this->app->make(Agreements::class)->isCurrent($person, $this->agreement, CarbonImmutable::now()->toDateTimeImmutable()));
        $this->assertSame($hooks + 1, DB::table('hook_outbox')->where('name', HookName::AgreementSigned->value)->count());
        $this->deliverSignatureHooks($person);
        $this->assertSame('signatureRequestRefused', $this->signFor($made)->json('error.code'), 'One signature spends it.');

        $later = $this->people->withSignIn();
        $old = $this->pressFor($later, $as)->assertStatus(201);
        $book = $this->app->make(AgreementBook::class);
        $number = $book->currentVersions([$this->agreement])[$this->agreement->id]->number;
        DB::transaction(fn (): object => $book->publish($this->agreement, 'A newer text.'));
        $this->answered($this->signFor($old, ['versionNumber' => $number]), 409, 'an earlier version')->assertJsonPath('error.code', 'versionNotCurrent');
        $this->signFor($old)->assertStatus(200)->assertJsonPath('agreement.versionNumber', $number + 1);
    }

    public function test_the_person_s_requests_are_listed_and_are_the_first_page_of_their_read(): void
    {
        $person = $this->member(null);
        $at = $this->arrivedWaiting($person);
        $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        [, $as] = $this->holding(StartingRoles::MEMBERSHIP);
        $first = $this->pressFor($person, $as)->assertStatus(201);
        $second = $this->emailFor($person, $as)->assertStatus(201);

        $list = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/signatureRequests?limit=1', headers: $as)->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $second->json('id'));
        $this->assertStringContainsString('no-store', (string) $list->headers->get('Cache-Control'));
        $this->assertNotNull($list->json('nextCursor'));
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/signatureRequests?limit=1&cursor='.urlencode((string) $list->json('nextCursor')), headers: $as)->assertStatus(200)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $first->json('id'))->assertJsonPath('items.0.status', 'open')->assertJsonMissingPath('items.0.secret')->assertJsonPath('nextCursor', null);

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=signatureRequests', headers: $as)->assertStatus(200);
        $this->assertSame([$second->json('id'), $first->json('id')], array_column((array) $read->json('included.signatureRequests.items'), 'id'), 'Newest first, and never a class\'s.');
        $this->assertSame($this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/signatureRequests', headers: $as)->json('items'), $read->json('included.signatureRequests.items'), 'The include is the list\'s first page.');
        $this->assertStringNotContainsString((string) $first->json('secret'), (string) $read->getContent());

        [, $member] = $this->signedIn([Permission::MembersPersonView]);
        $this->answered($this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/signatureRequests', headers: $member), 403, 'without the permission')->assertJsonPath('error.code', 'permissionMissing');
        $left = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=signatureRequests', headers: $member);
        $this->assertSame(200, $left->status(), (string) $left->getContent());
        $this->assertNull($left->json('included.signatureRequests'), 'Left out of the read.');
        $this->assertNotContains('signatureRequests', (array) $left->json('includable'));
        $this->answered($this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/signatureRequests', headers: $as), 404, 'a person not given');
    }

    /**
     * Record the agreement signed on paper for a person.
     *
     * @param  Person  $person  The person.
     */
    private function signedOnPaper(Person $person): void
    {
        $version = $this->app->make(AgreementBook::class)->currentVersions([$this->agreement])[$this->agreement->id];
        $signed = DB::transaction(fn (): object => $this->app->make(Agreements::class)->record(new SignatureToRecord($version, $person, $person->display_name, AgreementSigningPlace::Paper, signedAt: CarbonImmutable::now()->toDateTimeImmutable())));
        $this->assertInstanceOf(AgreementSignature::class, $signed);
    }
}
