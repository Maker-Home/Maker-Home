<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Courses\Course;
use App\Models\Events\EventMeeting;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Registrations\CheckIns;
use App\Support\System\SystemSettings;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Registrations\CourseAgreementsAsked;

/**
 * What a class asks to be signed, at an event walk-in code (docs/design.md CNT-7, EVT-40, AGR-6): the code's read
 * names the agreement and the course's agreement still to sign, each by its title, as the event's own answer does, in an organization
 * whose time zone is not UTC; a person let in with it registers without either, and is held at the check-in
 * until the last is current.
 */
final class CourseAgreementWalkInTest extends EventWalkInsTestCase
{
    use CourseAgreementsAsked;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, 'America/New_York');
    }

    public function test_the_code_names_each_still_to_sign_and_a_walk_in_is_held_until_the_last_is_current(): void
    {
        $event = $this->twoPriceClass(0, 0, 0);
        $rules = $this->askCourseAgreement($event, $this->stored(Course::class)->whereKey($event->course_id)->firstOrFail());
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $person = $this->people->withSignIn();
        $code = $this->code($event, $teacher);
        $toSign = fn (): mixed => ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $person)[1])->assertStatus(200)->json('yours.toSign'));

        $placeAgreement = ['documentId' => $this->placeAgreement->public_id, 'versionNumber' => 1, 'title' => $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id]->title];
        $this->assertSame([$placeAgreement, ['documentId' => $rules->public_id, 'versionNumber' => 1, 'title' => 'Laser safety rules']], ApiTestCase::withoutTags($toSign()), 'Before either, each by its title.');
        $this->signDocument($rules, $person);
        $this->assertSame([$placeAgreement], ApiTestCase::withoutTags($toSign()), 'After the course\'s agreement.');

        $this->answered($this->registerWith($person, $event, $code), 201, 'registers with the code, the agreement unsigned');
        $registration = $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $person->id)->sole();
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->orderBy('starts_at')->firstOrFail();
        $this->travelTo($meeting->starts_at);
        $arrived = $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/checkIns', ['eventRegistrationId' => $registration->public_id, 'meetingId' => $meeting->public_id], $this->signedIn(person: $teacher)[1])->assertStatus(201)->assertJsonPath('checkedInAt', null);
        $this->assertSame([$this->placeAgreement->public_id], array_column((array) $arrived->json('toSign'), 'documentId'), 'Held on the agreement alone.');

        $this->signAgreement($person);
        $this->app->make(CheckIns::class)->followSignature($person);

        $this->assertNotNull($this->stored(EventCheckIn::class)->where('public_id', (string) $arrived->json('id'))->sole()->checked_in_at, 'The last current, they are checked in.');
    }
}
