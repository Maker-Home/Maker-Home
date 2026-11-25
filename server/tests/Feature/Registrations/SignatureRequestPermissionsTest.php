<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Events\Event;
use App\Models\Registrations\SignatureRequest;
use App\Services\Events\EventBook;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Settings\SettingChecks;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * Who may make a signature request, and when one is made (docs/design.md AGR-6, AGR-8, EVT-11, PRM-12,
 * PRM-15, SEC-10): the full set, as for a credential that signs a legal agreement. An instructor of the
 * class and an admin who takes any class's attendance make a code, shown once; an instructor of another
 * class, the attendee, a personal token and a key are refused, and a check-in outside the caller's reach is
 * not found. A person checked in, a class canceled or submitted and a way not offered are refused,
 * and nothing refused is stored. A second code ends the first, a repeat of one press makes one, and the
 * setting has its floor. The roster's readers are given the fields the code's holder is not.
 */
final class SignatureRequestPermissionsTest extends SignatureRequestsTestCase
{
    public function test_the_table_is_a_record_on_the_audit_path(): void
    {
        $this->assertContains('signature_requests', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['signature_requests', 'agreement_signatures']));
    }

    public function test_an_instructor_of_the_class_makes_a_code_shown_once_and_each_audience_is_given_its_fields(): void
    {
        $at = $this->arrivedWaiting();

        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201)->assertJsonPath('status', 'open')->assertJsonPath('forName', $at['person']->display_name)
            ->assertJsonPath('stillToSign', ['person'])->assertJsonPath('event.id', $at['event']->public_id)->assertJsonPath('agreement.documentId', $this->placeAgreement->public_id)->assertJsonPath('agreement.title', 'Liability release');
        $this->assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'));
        $secret = (string) $made->json('secret');
        $this->assertGreaterThanOrEqual(43, strlen($secret), '256 random bits.');
        $stored = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertSame([$this->checkInNow($at['checkInId'])->id, $at['teacher']->id, 'code', false, null], [$stored->event_check_in_id, $stored->made_by_person_id, $stored->delivery->value, $stored->address_typed, $stored->sent_to_address]);
        $this->assertNotSame($secret, $stored->secret_fingerprint);
        $this->assertEqualsWithDelta(600, $stored->created_at->diffInSeconds($stored->expires_at), 1, 'Ten minutes.');

        $public = $this->read((string) $made->json('id'), $secret)->assertStatus(200)->assertJsonPath('status', 'open')->assertJsonPath('forName', $at['person']->display_name);
        $this->assertStringContainsString('no-store', (string) $public->headers->get('Cache-Control'));
        $this->assertNull($public->json('secret'), 'The secret is given by the press alone.');
        foreach (['eventCheckInId', 'delivery', 'createdBy', 'addressHint', 'addressTyped', 'signedAt', 'secret'] as $field) {
            $public->assertJsonMissingPath($field);
        }
        $this->assertSame(['id', 'etag', 'status', 'expiresAt', 'agreement', 'forName', 'stillToSign', 'signers', 'event', 'place'], array_keys((array) $public->json()), 'Nothing else is given.');

        $roster = $this->read((string) $made->json('id'), null, $at['as'])->assertStatus(200)->assertJsonPath('eventCheckInId', $at['checkInId'])->assertJsonPath('delivery', 'code')
            ->assertJsonPath('createdBy.id', $at['teacher']->public_id)->assertJsonPath('addressHint', null)->assertJsonPath('addressTyped', false)->assertJsonPath('signedAt', null);
        $roster->assertJsonMissingPath('secret');
        $this->callOperation('GET', '/api/v1/events/'.$at['event']->public_id.'/signatureRequests', headers: $at['as'])->assertStatus(200)
            ->assertJsonPath('items.0.id', $made->json('id'))->assertJsonPath('items.0.status', 'open')->assertJsonPath('items.0.createdBy.id', $at['teacher']->public_id)->assertJsonMissingPath('items.0.secret');
    }

    public function test_an_admin_who_takes_every_classes_attendance_makes_one(): void
    {
        $at = $this->arrivedWaiting();
        [$admin, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);

        $made = $this->press($at['checkInId'], $as)->assertStatus(201)->assertJsonPath('status', 'open');
        $this->assertSame($admin->id, $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole()->made_by_person_id);
    }

    public function test_another_classes_instructor_the_attendee_a_personal_token_and_a_key_are_refused(): void
    {
        $at = $this->arrivedWaiting();
        $other = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $otherTeacher = $this->people->withSignIn();
        $this->teach($other, [$otherTeacher]);
        $before = $this->stored(SignatureRequest::class)->count();

        $this->answered($this->press($at['checkInId'], $this->signedIn(person: $otherTeacher)[1]), 403, 'an instructor of another class')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->press($at['checkInId'], $this->signedIn(person: $at['person'])[1]), 403, 'the attendee')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->press($this->unknownId()->value, $at['as']), 403, 'a check-in that does not exist, to an instructor who reaches check-ins by teaching alone')->assertJsonPath('error.code', 'permissionMissing');
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(PermissionAnswer::class)->forRecord($key, [Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInSignatureRequestMineCreate], $this->checkInNow($at['checkInId'])), 'A key alone reaches no check-in.');
        $this->answered($this->read((string) $this->press($at['checkInId'], $at['as'])->json('id'), null, $this->signedIn(person: $otherTeacher)[1]), 404, 'another class\'s instructor reads with no secret');
        $this->assertSame($before + 1, $this->stored(SignatureRequest::class)->count(), 'Nothing refused is stored.');
    }

    public function test_a_person_checked_in_a_class_canceled_or_submitted_and_another_way_are_refused(): void
    {
        $at = $this->arrivedWaiting();
        $this->answered($this->press($at['checkInId'], $at['as'], body: ['delivery' => 'text']), 400, 'a way not offered')->assertJsonPath('error.code', 'malformed');
        $this->answered($this->press($at['checkInId'], $at['as'], body: []), 400, 'no way')->assertJsonPath('error.code', 'malformed');
        $this->answered($this->press($at['checkInId'], $at['as'], body: ['delivery' => 'code', 'address' => 'someone@example.org']), 400, 'a field not declared');

        $this->signAgreement($at['person']);
        $this->deliverSignatureHooks($at['person']);
        $this->assertSame(
            "{$at['person']->display_name} isn't waiting to sign anything.",
            $this->answered($this->press($at['checkInId'], $at['as']), 409, 'checked in')->assertJsonPath('error.code', 'notWaiting')->json('error.message'),
        );

        $canceled = $this->arrivedWaiting();
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($this->stored(Event::class)->whereKey($canceled['event']->id)->sole(), 'The room flooded.'));
        $this->assertSame('eventCanceled', $this->press($canceled['checkInId'], $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate])[1])->json('error.code'));

        $submitted = $this->arrivedWaiting();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$submitted['event']->public_id.'/submitAttendance', headers: $submitted['as'])->assertStatus(200);
        $this->answered($this->press($submitted['checkInId'], $submitted['as']), 409, 'submitted')->assertJsonPath('error.code', 'attendanceSubmitted');

        $this->assertSame(0, $this->stored(SignatureRequest::class)->whereIn('event_check_in_id', [$this->checkInNow($at['checkInId'])->id, $this->checkInNow($canceled['checkInId'])->id, $this->checkInNow($submitted['checkInId'])->id])->count(), 'Nothing refused is stored.');
    }

    public function test_a_second_code_ends_the_first_and_a_repeat_of_one_press_makes_one(): void
    {
        $at = $this->arrivedWaiting();
        $key = 'one-press-'.$this->unknownId()->value;
        $first = $this->press($at['checkInId'], $at['as'], $key)->assertStatus(201);
        $repeat = $this->press($at['checkInId'], $at['as'], $key)->assertStatus(201);
        $this->assertSame([$first->json('id'), $first->json('secret')], [$repeat->json('id'), $repeat->json('secret')], 'The repeat answers the first.');
        $this->assertSame(1, $this->stored(SignatureRequest::class)->where('event_check_in_id', $this->checkInNow($at['checkInId'])->id)->count());

        $second = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $this->assertSame('ended', $this->statusOf($first));
        $this->assertSame('open', $this->statusOf($second));
    }

    public function test_the_setting_starts_at_ten_minutes_and_never_goes_under_a_minute(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $this->assertNotNull($checks->problem(RegistrationSettings::SIGNATURE_REQUEST_CODE_SECONDS, 59));
        $this->assertNull($checks->problem(RegistrationSettings::SIGNATURE_REQUEST_CODE_SECONDS, 60));

        $at = $this->arrivedWaiting();
        $this->settings->set(RegistrationSettings::SIGNATURE_REQUEST_CODE_SECONDS, 5);
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $stored = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertEqualsWithDelta(60, $stored->created_at->diffInSeconds($stored->expires_at), 1, 'A stored value under the floor is read as the floor.');
    }
}
