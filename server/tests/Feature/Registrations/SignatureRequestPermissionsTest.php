<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Settings\SettingChecks;
use Tests\Support\Database\CountsStatements;

/**
 * Who may make a signature request, and when one is made: an instructor of the class and an admin who takes attendance
 * make a code shown once, an instructor of another class, the attendee, a personal token and a key are refused, a
 * person checked in or a class canceled or submitted gets none, and a second code ends the first (AGR-6, AGR-8, EVT-11,
 * PRM-12, PRM-15, SEC-10).
 */
final class SignatureRequestPermissionsTest extends SignatureRequestsTestCase
{
    use CountsStatements;

    public function test_an_instructor_of_the_class_makes_a_code_shown_once_and_each_audience_is_given_its_fields(): void
    {
        $at = $this->arrivedWaiting();

        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201)->assertJsonPath('status', 'open')->assertJsonPath('forName', $at['person']->display_name)
            ->assertJsonPath('stillToSign', ['person'])->assertJsonPath('session.id', $at['event']->public_id)->assertJsonPath('agreement.documentId', $this->placeAgreement->public_id)->assertJsonPath('agreement.title', 'Liability release');
        $this->assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'));
        $secret = (string) $made->json('secret');
        $this->assertGreaterThanOrEqual(43, strlen($secret), '256 random bits.');
        $stored = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertSame([$this->checkInNow($at['checkInId'])->id, $at['teacher']->id, 'code', false, null], [$stored->check_in_id, $stored->made_by_person_id, $stored->delivery->value, $stored->address_typed, $stored->sent_to_address]);
        $this->assertNotSame($secret, $stored->secret_fingerprint);
        $this->assertEqualsWithDelta(600, $stored->created_at->diffInSeconds($stored->expires_at), 1, 'Ten minutes.');

        $public = $this->read((string) $made->json('id'), $secret)->assertStatus(200)->assertJsonPath('status', 'open')->assertJsonPath('forName', $at['person']->display_name);
        $this->assertStringContainsString('no-store', (string) $public->headers->get('Cache-Control'));
        $this->assertNull($public->json('secret'), 'The secret is given by the press alone.');
        foreach (['checkInId', 'delivery', 'createdBy', 'addressHint', 'addressTyped', 'signedAt', 'secret'] as $field) {
            $public->assertJsonMissingPath($field);
        }
        $this->assertSame(['id', 'etag', 'status', 'expiresAt', 'agreement', 'forName', 'stillToSign', 'signers', 'session', 'place'], array_keys((array) $public->json()), 'Nothing else is given.');

        $roster = $this->read((string) $made->json('id'), null, $at['as'])->assertStatus(200)->assertJsonPath('checkInId', $at['checkInId'])->assertJsonPath('delivery', 'code')
            ->assertJsonPath('createdBy.id', $at['teacher']->public_id)->assertJsonPath('addressHint', null)->assertJsonPath('addressTyped', false)->assertJsonPath('signedAt', null);
        $roster->assertJsonMissingPath('secret');
        $this->callOperation('GET', '/api/v1/sessions/'.$at['event']->public_id.'/signatureRequests', headers: $at['as'])->assertStatus(200)
            ->assertJsonPath('items.0.id', $made->json('id'))->assertJsonPath('items.0.status', 'open')->assertJsonPath('items.0.createdBy.id', $at['teacher']->public_id)->assertJsonMissingPath('items.0.secret');
    }

    public function test_a_page_of_four_requests_at_four_check_ins_costs_the_statements_of_one(): void
    {
        $others = [$this->member(null), $this->member(null), $this->member(null)];
        $at = $this->arrivedWaiting(null, $others);
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/sessions/'.$at['event']->public_id.'/signatureRequests', headers: $at['as'])->assertStatus(200);
        $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach ($others as $other) {
            $registration = $this->stored(Registration::class)->where('session_id', $at['event']->id)->where('person_id', $other->id)->sole();
            $this->press((string) $this->checkIn($at['event'], $registration, $at['as'])->assertStatus(201)->json('id'), $at['as'])->assertStatus(201);
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four requests, each at the check-in of a person of its own, cost what one does.');
    }

    public function test_an_admin_who_takes_every_classes_attendance_makes_one(): void
    {
        $at = $this->arrivedWaiting();
        [$admin, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);

        $made = $this->press($at['checkInId'], $as)->assertStatus(201)->assertJsonPath('status', 'open');
        $this->assertSame($admin->id, $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole()->made_by_person_id);
    }

    public function test_another_classes_instructor_the_attendee_a_personal_token_and_a_key_are_refused(): void
    {
        $at = $this->arrivedWaiting();
        $other = $this->sessionWithAgeLines([], $this->at(3), agreementsAsked: true);
        $otherTeacher = $this->people->withSignIn();
        $this->teach($other, [$otherTeacher]);
        $before = $this->stored(SignatureRequest::class)->count();

        $this->answered($this->press($at['checkInId'], $this->signedIn(person: $otherTeacher)[1]), 403, 'an instructor of another class')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->press($at['checkInId'], $this->signedIn(person: $at['person'])[1]), 403, 'the attendee')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->press($this->unknownId()->value, $at['as']), 403, 'a check-in that does not exist, to an instructor who reaches check-ins by teaching alone')->assertJsonPath('error.code', 'permissionMissing');
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(Authorizer::class)->checkRecord($key, [Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInSignatureRequestMineCreate], $this->checkInNow($at['checkInId'])), 'A key alone reaches no check-in.');
        $this->answered($this->read((string) $this->press($at['checkInId'], $at['as'])->json('id'), null, $this->signedIn(person: $otherTeacher)[1]), 404, 'another class\'s instructor reads with no secret');
        $this->assertSame($before + 1, $this->stored(SignatureRequest::class)->count(), 'Nothing refused is stored.');
    }

    public function test_a_person_checked_in_a_class_canceled_or_submitted_and_another_way_are_refused(): void
    {
        $at = $this->arrivedWaiting();
        $this->answered($this->press($at['checkInId'], $at['as'], body: ['delivery' => 'text']), 400, 'a way not offered')->assertJsonPath('error.code', 'invalidArgument');
        $this->answered($this->press($at['checkInId'], $at['as'], body: []), 400, 'no way')->assertJsonPath('error.code', 'invalidArgument');
        $this->answered($this->press($at['checkInId'], $at['as'], body: ['delivery' => 'code', 'address' => 'someone@example.org']), 400, 'a field not declared');

        $this->signAgreement($at['person']);
        $this->deliverSignatureHooks($at['person']);
        $this->assertSame(
            "{$at['person']->display_name} isn't waiting to sign anything.",
            $this->answered($this->press($at['checkInId'], $at['as']), 409, 'checked in')->assertJsonPath('error.code', 'notWaiting')->json('error.message'),
        );

        $canceled = $this->arrivedWaiting();
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($this->stored(Session::class)->whereKey($canceled['event']->id)->sole(), 'The room flooded.'));
        $this->assertSame('sessionCanceled', $this->press($canceled['checkInId'], $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate])[1])->json('error.code'));

        $submitted = $this->arrivedWaiting();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$submitted['event']->public_id.'/submitAttendance', headers: $submitted['as'])->assertStatus(200);
        $this->answered($this->press($submitted['checkInId'], $submitted['as']), 409, 'submitted')->assertJsonPath('error.code', 'attendanceSubmitted');

        $this->assertSame(0, $this->stored(SignatureRequest::class)->whereIn('check_in_id', [$this->checkInNow($at['checkInId'])->id, $this->checkInNow($canceled['checkInId'])->id, $this->checkInNow($submitted['checkInId'])->id])->count(), 'Nothing refused is stored.');
    }

    public function test_a_second_code_ends_the_first_and_a_repeat_of_one_press_makes_one(): void
    {
        $at = $this->arrivedWaiting();
        $key = 'one-press-'.self::idempotencyKey();
        $first = $this->press($at['checkInId'], $at['as'], $key)->assertStatus(201);
        $repeat = $this->press($at['checkInId'], $at['as'], $key)->assertStatus(201);
        $this->assertSame([$first->json('id'), $first->json('secret')], [$repeat->json('id'), $repeat->json('secret')], 'The repeat answers the first.');
        $this->assertSame(1, $this->stored(SignatureRequest::class)->where('check_in_id', $this->checkInNow($at['checkInId'])->id)->count());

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
