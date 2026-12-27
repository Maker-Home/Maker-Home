<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use Tests\ApiTestCase;

/**
 * A missed session as its registrant reads it on the calendar: the event's `yours` answers the caller's own no-show as
 * the registration's read does (EVT-21, EVT-22).
 */
final class NoShowOnTheCalendarTest extends NoShowAppealsTestCase
{
    public function test_an_events_yours_answers_the_callers_own_no_show_with_until_when_it_may_be_appealed_and_the_appeal_on_file(): void
    {
        [$person, $missed] = $this->missedOne();
        [, $own] = $this->signedIn(person: $person);
        $path = '/api/v1/sessions/'.$this->sessionOf($missed)->public_id;

        $read = $this->callOperation('GET', $path, headers: $own)->assertStatus(200);

        $this->assertSame(['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null, 'appeal' => null], ApiTestCase::withoutTags(array_diff_key((array) $read->json('yours.registration.noShow'), ['appealUntil' => true])));
        $this->assertSame($this->callOperation('GET', '/api/v1/registrations/'.$missed->public_id, headers: $own)->assertStatus(200)->json('noShow.appealUntil'), $read->json('yours.registration.noShow.appealUntil'), 'It is the registration\'s own no-show.');
        $this->assertIsString($read->json('yours.registration.noShow.appealUntil'));
        $appealId = $this->appeal($missed, $own)->assertStatus(201)->json('id');

        $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->assertJsonPath('yours.registration.noShow.appeal', ['id' => $appealId, 'state' => 'pending']);
    }

    public function test_an_events_yours_answers_no_no_show_for_an_event_attended_one_not_registered_for_or_another_persons_no_show(): void
    {
        $person = $this->member();
        $came = $this->aClass(4);
        $attended = $this->registered($came, $person);
        $this->travelTo($came->starts_at);
        $this->checkIn($came, $attended, $this->admin())->assertStatus(201);
        $this->submit($came);
        [, $missed] = $this->missedOne();
        [, $own] = $this->signedIn(person: $person);

        $this->callOperation('GET', '/api/v1/sessions/'.$came->public_id, headers: $own)->assertStatus(200)->assertJsonPath('yours.registration.id', $attended->public_id)->assertJsonPath('yours.registration.noShow', null);
        $this->callOperation('GET', '/api/v1/sessions/'.$this->sessionOf($missed)->public_id, headers: $own)->assertStatus(200)->assertJsonPath('yours.registration', null);
        $this->callOperation('GET', '/api/v1/sessions/'.$this->aClass(9)->public_id, headers: $own)->assertStatus(200)->assertJsonPath('yours.registration', null);
    }

    /**
     * The session a registration is for.
     *
     * @param  Registration  $registration  The registration.
     */
    private function sessionOf(Registration $registration): Session
    {
        return $this->stored(Session::class)->whereKey($registration->session_id)->sole();
    }
}
