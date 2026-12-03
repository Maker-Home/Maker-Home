<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\ChangeEvent;
use App\Support\Kit\NoPermission;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\BillingAnswers as B;

/**
 * An event's times and location in its one Edit (docs/design.md EVT-15, EVT-8, EVT-25), driven through the
 * pages with the API's answers scripted: Date and time and Location drawn after the facts, a row for each
 * meeting in the organization's zone; what is sent only where a time or the place changed; the order of the
 * calls, each with the tag the one before answered; the Reason a published event asks; the range of an event
 * of a run; the group disabled and unsent for a person who may not manage events; a later call refused after
 * the times were saved; the place drawn from the event after a refusal that kept nothing typed, and as it was
 * drawn where the form comes back from what was sent; a second press from each page drawn again; and the old
 * Times and location gone.
 */
final class EventTimesEditTest extends EventsScreenTestCase
{
    /** The event's tag as the write of a line's tax class answers it. */
    private const string TAXED_TAG = '"r9e8d7c6b5a49382716051f2e3d4c5b6a"';

    /** The event's tag as setEventMeetings answers it. */
    private const string MOVED_TAG = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    public function test_edit_draws_date_and_time_then_location_after_the_facts_each_meeting_where_the_organization_is(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed();
        $meeting = $event['meetings'][0];
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $event);

        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-testid="eventOwnFields"', 'data-testid="eventTimes"', '<legend class="form-label">Date and time</legend>', 'data-testid="meetingRows"',
            '>Area one</option>', 'data-testid="repeatPreset"', '>Repeat</label>', 'data-testid="eventPlace"', '>Location</', 'data-testid="eventEditAccess"'], false);
        $page->assertSee('name="meetings[0][areas][0][areaId]"', false)->assertSee('name="drawn[meetingAreas]['.self::MEETING.']" value="'.self::AREA.'||"', false);
        $page->assertSee('name="meetings[__place__][areas][__inner__][areaId]"', false)->assertSee('data-mh-repeater="meetings.__place__.areas" data-mh-repeater-mark="__inner__"', false);
        $page->assertSee('name="meetings[0][startsAt]" value="'.self::typed($meeting['startsAt']).'"', false)->assertSee('name="meetings[0][id]" value="'.self::MEETING.'"', false);
        $page->assertSee('name="meetings[0][shownStartsAt]" value="'.(new \DateTimeImmutable($meeting['startsAt']))->format(\DATE_ATOM).'"', false)->assertDontSee('name="meetings[1][startsAt]"', false);
        $page->assertSee('value="add meetings" formnovalidate data-mh-repeater-add>+ Add meeting</button>', false);
        $page->assertSee('name="drawn[meetingIds][]" value="'.self::MEETING.'"', false)->assertSee('name="drawn[place][type]" value="area"', false);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $page->getContent());
        $page->assertDontSee('data-testid="moveReason"', false)->assertDontSee('Times and location')->assertDontSee('/meetings"', false);
    }

    public function test_a_published_event_asks_the_reason_shown_once_a_time_or_the_place_changes_and_one_that_is_over_shows_its_location_alone(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-9 days')], ['over' => true, 'place' => null]));

        $published = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $over = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $published->assertSee('<div data-testid="moveReason" data-mh-shown-on-change="meetings place">', false)->assertSee('>Reason</label>', false);
        $published->assertSee('Asked where a time or the location changes. People read it on the calendar, beside the event.');
        $over->assertDontSee('data-testid="eventTimes"', false)->assertDontSee('name="meetings[0][startsAt]"', false)->assertDontSee('name="place[type]"', false);
        $over->assertSee('<p class="mb-0" data-testid="eventLocationWords">No location yet</p>', false);
    }

    public function test_a_meeting_moved_and_one_added_are_sent_with_the_place_and_the_reason_keeping_the_moved_meetings_row(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $event = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $meeting = $event['meetings'][0];
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $event);
        $later = self::at('+4 days');
        $form = self::unchangedEdit($event);
        $form['meetings'][] = ['startsAt' => self::typed($later), 'endsAt' => ''];
        $form['meetings'][] = ['startsAt' => '', 'endsAt' => ''];

        $this->patch('/admin/events/'.self::EVENT, [...$form, 'place' => ['type' => 'online', 'areaId' => self::AREA, 'onlineLink' => 'https://meet.example.org/class'], 'reason' => 'The room was needed.'])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'The event was changed.');

        $this->assertSame([
            'meetings' => [
                ['startsAt' => $meeting['startsAt'], 'endsAt' => $meeting['endsAt'], 'id' => self::MEETING],
                ['startsAt' => substr($later, 0, 16).':00Z'],
            ],
            'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/class'],
            'reason' => 'The room was needed.',
        ], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings')[0]['body']);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'Facts as drawn are not sent.');
    }

    public function test_a_meeting_whose_row_was_removed_is_sent_as_a_change_and_with_script_off_add_saves_nothing(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $event);
        $later = self::at('+4 days');
        $form = self::unchangedEdit($event);
        $form['drawn']['meetingIds'][] = 'OtherMeetingOtherMeet01';

        $this->patch('/admin/events/'.self::EVENT, [...$form, 'meetings' => [...$form['meetings'], ['startsAt' => self::typed($later), 'endsAt' => '']], 'mhRepeater' => 'add meetings'])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'), 'Add saves nothing.');
        $redrawn = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent());
        $this->assertSame(3, substr_count($redrawn, 'data-testid="meetingRow"'), 'The rows typed, and one more.');
        $this->assertStringContainsString('name="meetings[1][startsAt]" value="'.self::typed($later).'"', $redrawn);

        $this->patch('/admin/events/'.self::EVENT, $form)->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $meeting = $event['meetings'][0];
        $this->assertSame([['startsAt' => $meeting['startsAt'], 'endsAt' => $meeting['endsAt'], 'areas' => [['areaId' => self::AREA]], 'id' => self::MEETING]], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings')[0]['body']['meetings'] ?? null,
            'The meeting whose row was removed is left out, so the server removes it, and the one kept goes as it was, by its id.');
    }

    public function test_a_fact_changed_with_a_range_chosen_sends_no_times(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed([
            'firstOfRunId' => 'FirstFirstFirstFirst01', 'runEndsOn' => substr(self::at('+60 days'), 0, 10),
            'ranges' => ['thisEvent' => ['events' => 1, 'people' => 0], 'thisAndFollowing' => ['events' => 3, 'people' => 0], 'allEvents' => ['events' => 5, 'people' => 0]],
        ]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);

        $this->patch('/admin/events/'.self::EVENT, [...self::unchangedEdit($event), 'note' => 'Bring gloves.', 'range' => 'allEvents'])->assertSessionHas('admin.done', 'The events were changed.');

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'), 'The range alone moves no times.');
        $this->assertSame([['note' => 'Bring gloves.', 'range' => 'allEvents']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
    }

    public function test_a_meeting_in_the_hour_the_clocks_repeat_sent_back_as_drawn_is_no_change(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $back = null;
        foreach ((new \DateTimeZone(self::ZONE))->getTransitions($now->getTimestamp(), $now->modify('+400 days')->getTimestamp()) as $at => $transition) {
            if ($at > 0 && ! $transition['isdst']) {
                $back = $transition['ts'];

                break;
            }
        }
        $this->assertIsInt($back, 'The zone turns its clocks back within the year.');
        // Half past the hour the second time the clocks show it: the same words as the first time, an hour later.
        $starts = gmdate('Y-m-d\TH:i:s\Z', $back + 1800);
        $event = self::managed([], ['meetings' => [['id' => self::MEETING, 'etag' => '"rfdb290a91ce05945ebb714c029ed42ae"', 'startsAt' => $starts, 'endsAt' => gmdate('Y-m-d\TH:i:s\Z', $back + 9000), 'day' => substr($starts, 0, 10)]]]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/events/'.self::EVENT, [...self::editAsDrawn($html), 'note' => 'Bring gloves.'])->assertSessionHas('admin.done', 'The event was changed.');

        $this->assertStringContainsString('value="'.self::typed($starts).'"', $html);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'), 'The repeated hour keeps its moment, so the meeting is not moved.');
    }

    public function test_times_and_place_as_drawn_are_not_sent_and_neither_is_a_reason_typed_beside_them(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $event = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);

        $this->patch('/admin/events/'.self::EVENT, [...self::unchangedEdit($event), 'note' => 'Bring gloves.', 'reason' => 'Typed, with nothing moved.'])
            ->assertSessionHas('admin.done', 'The event was changed.');
        $this->patch('/admin/events/'.self::EVENT, self::unchangedEdit($event))->assertSessionHas('admin.done', 'Nothing was changed.');

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'));
        $this->assertSame([['note' => 'Bring gloves.']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
    }

    public function test_the_calls_go_tax_class_then_times_then_facts_then_repeat_each_with_the_tag_the_one_before_answered(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $general = static fn (array $managed): array => self::managed($managed, ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening']);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, $general(['etag' => self::TAXED_TAG]));
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $general(['etag' => self::MOVED_TAG]));
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $general(['etag' => '"r1111111111111111111111111111111a"']));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeat', 201, ['items' => [self::managed(), self::managed()]]);
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none', 'private' => '0',
            'registration' => 'here', 'seats' => '6', 'guestLimit' => '0', 'pricingLevels' => '', 'agreementsAsked' => '1', 'note' => '',
            'taxClasses' => ['classSeat' => '', 'materialsFee' => '']];
        $form = self::unchangedEdit($general([]));
        $form['meetings'][0]['startsAt'] = self::typed(self::at('+3 days'));

        $this->patch('/admin/events/'.self::EVENT, [...$form, ...$drawn, 'categoryIds' => [self::CATEGORY], 'type' => '', 'drawn' => [...$form['drawn'], ...$drawn],
            'note' => 'Bring shoes.', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => ''], 'advisedBy' => 'The accountant', 'repeat' => 'daily', 'ends' => 'after', 'recurrence' => ['count' => '3']])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'The event was changed. Created 2 events.');

        $changes = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET'));
        $this->assertSame([
            'PUT /api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass',
            'PUT /api/v1/events/'.self::EVENT.'/meetings',
            'PATCH /api/v1/events/'.self::EVENT,
            'POST /api/v1/events/'.self::EVENT.'/repeat',
        ], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $changes));
        $this->assertSame([self::EVENT_TAG, self::TAXED_TAG, self::MOVED_TAG, null], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $changes));
        $this->assertSame(['note' => 'Bring shoes.'], $changes[2]['body']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT), 'Nothing is read again for a tag.');
    }

    public function test_a_published_events_move_refused_for_its_reason_is_drawn_on_the_reason_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 400, self::refused('malformed', 'Some of what was entered needs another look.', ['reason' => 'Give the reason for the move.']));
        $form = [...self::unchangedEdit($event), 'note' => 'Bring gloves.'];
        $form['meetings'][0]['startsAt'] = self::typed(self::at('+3 days'));

        $this->patch('/admin/events/'.self::EVENT, $form)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'Nothing after the times is sent.');
        $page->assertSee('<div data-testid="moveReason">', false)->assertSee('Give the reason for the move.')->assertDontSee('data-testid="othersSaved"', false);
        $page->assertSee('value="'.self::typed(self::at('+3 days')).'"', false)->assertSee('Bring gloves.');
    }

    public function test_for_an_event_of_a_run_the_range_chosen_moves_the_times_as_it_changes_the_facts_and_a_refusal_of_it_is_drawn_at_the_times(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed([
            'firstOfRunId' => 'FirstFirstFirstFirst01', 'runEndsOn' => substr(self::at('+60 days'), 0, 10),
            'ranges' => ['thisEvent' => ['events' => 1, 'people' => 0], 'thisAndFollowing' => ['events' => 3, 'people' => 0], 'allEvents' => ['events' => 5, 'people' => 0]],
        ]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $event);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 400, self::refused('malformed', 'Some of what was entered needs another look.', ['range' => 'That would change more than 400 events at once.']));
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $event);
        $form = [...self::unchangedEdit($event), 'note' => 'Bring gloves.'];
        $form['meetings'][0]['startsAt'] = self::typed(self::at('+3 days'));

        $this->patch('/admin/events/'.self::EVENT, [...$form, 'range' => 'thisAndFollowing'])->assertSessionHas('admin.done', 'The events were changed.');
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'range' => 'allEvents'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'note' => '', 'range' => 'thisEvent'])->assertSessionHas('admin.done', 'The event was changed.');

        $moves = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings');
        $this->assertSame(['thisAndFollowing', 'allEvents', 'thisEvent'], array_map(static fn (array $call): mixed => $call['body']['range'] ?? null, $moves));
        $this->assertSame([['note' => 'Bring gloves.', 'range' => 'thisAndFollowing']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'), 'The facts go to the same range, and nothing after a refused move.');
        $this->assertMatchesRegularExpression('#data-testid="meetingRows".*?<div class="invalid-feedback d-block" data-testid="meetingsRefused">That would change more than 400 events at once.</div>#s', $html);
        $this->assertMatchesRegularExpression('#name="range" value="allEvents"\s+checked\s*>#', $html, 'The range chosen is kept.');
        $choice = substr($html, (int) strpos($html, 'data-testid="rangeChoice"'));
        $this->assertStringNotContainsString('invalid-feedback', substr($choice, 0, (int) strpos($choice, '</fieldset>')), 'The refusal is not drawn on the choice, which the facts share.');
    }

    public function test_a_person_who_may_not_manage_events_is_drawn_the_times_and_location_disabled_and_times_posted_anyway_send_nothing(): void
    {
        $this->holding(PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $form = [...self::unchangedEdit($event), 'repeat' => 'weekly', 'ends' => 'after', 'recurrence' => ['count' => '4'], 'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/class']];
        $form['meetings'][0]['startsAt'] = self::typed(self::at('+3 days'));

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/events/'.self::EVENT, $form)->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertMatchesRegularExpression('#<fieldset disabled data-testid="eventTimes">#', $html);
        $this->assertStringContainsString('<div class="form-hint mb-3" data-testid="eventTimesNoPermission">'.e(NoPermission::WORDS).'</div>', $html);
        $this->assertStringContainsString('>Area one</option>', $html, 'The area it holds is drawn, from the event, and no list is read.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/eventAreas'));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/repeat'));
    }

    public function test_a_later_call_refused_after_the_times_were_saved_draws_them_as_saved_and_the_refused_field_as_typed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed();
        $moved = self::at('+3 days');
        $saved = self::managed(['etag' => self::MOVED_TAG], ['meetings' => [['etag' => '"r4fc4baf3cffe3a38a0cab7153df39b1d"', ...$event['meetings'][0], 'startsAt' => $moved, 'endsAt' => self::at('+3 days +2 hours'), 'day' => substr($moved, 0, 10)]]]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $saved);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $saved);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 400, self::refused('malformed', 'Some of what was entered needs another look.', ['note' => 'A note is at most 500 characters.']));
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $saved);
        $form = [...self::unchangedEdit($event), 'note' => 'Bring gloves.'];
        $form['meetings'][0]['startsAt'] = self::typed($moved);
        $form['meetings'][0]['endsAt'] = '';

        $this->patch('/admin/events/'.self::EVENT, $form)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $html = (string) $page->getContent();

        $page->assertSee('data-testid="othersSaved">The other changes were saved.</div>', false)->assertSee('A note is at most 500 characters.')->assertSee('Bring gloves.');
        $page->assertSee('name="meetings[0][endsAt]" value="'.self::typed(self::at('+3 days +2 hours')).'"', false);
        $page->assertSee('name="meetings[0][shownStartsAt]" value="'.(new \DateTimeImmutable($moved))->format(\DATE_ATOM).'"', false)->assertSee('name="etag" value="'.e(self::MOVED_TAG).'"', false);
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings')[0]['headers']['If-Match'] ?? null);
        $this->assertSame(self::MOVED_TAG, $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0]['headers']['If-Match'] ?? null);
        $this->assertStringNotContainsString('data-mh-shown-on-change', $html);
        $page->assertSee('data-testid="savedNotice">'.ChangeEvent::TIMES_SAVED_WORDS.'</div>', false)->assertDontSee(ChangeEvent::TIMES_SAVED_TOLD);

        $this->patch('/admin/events/'.self::EVENT, [...self::editAsDrawn($html), 'note' => 'Gloves.'])->assertSessionHas('admin.done', 'The event was changed.');

        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'), 'The second press, built from the page drawn again, moves nothing.');
        $second = $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[1] ?? [];
        $this->assertSame(['note' => 'Gloves.'], $second['body'] ?? null);
        $this->assertSame(self::MOVED_TAG, $second['headers']['If-Match'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function refusalsThatKeepNothingTyped(): array
    {
        return [
            'the picture alone refused' => ['picture'],
            'the picture refused after the facts saved' => ['pictureAfterTheFacts'],
            'a version changed since, on the facts after a tax class saved' => ['changedSince'],
        ];
    }

    #[DataProvider('refusalsThatKeepNothingTyped')]
    public function test_after_a_refusal_that_keeps_nothing_typed_the_location_is_drawn_from_the_event_and_a_second_press_moves_nothing(string $way): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::taxTable());
        $event = self::general();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $form = self::editAsDrawn((string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent());
        $picture = UploadedFile::fake()->createWithContent('picture.png', 'not a picture');
        $typed = match ($way) {
            'picture' => [...$form, 'picture' => $picture],
            'pictureAfterTheFacts' => [...$form, 'note' => 'Bring gloves.', 'picture' => $picture],
            default => [...$form, 'note' => 'Bring gloves.', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => ''], 'advisedBy' => 'The accountant'],
        };
        if ($way === 'changedSince') {
            $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::TAXED_TAG]));
            $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 412, self::refused('changedSinceRead', 'Someone changed this event since you opened it. Open it again, then save.'));
        } else {
            $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/picture', 422, self::refused('fileRefused', 'This file is not a picture that can be used.'));
        }
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);

        $this->patch('/admin/events/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/events/'.self::EVENT, [...self::editAsDrawn($html), 'note' => 'Second.'])->assertSessionHas('admin.done', 'The event was changed.');

        $this->assertMatchesRegularExpression('#name="place\[type\]" value="area"\s+checked[\s>]#', $html, 'The event\'s area is chosen.');
        $this->assertMatchesRegularExpression('#<option value="'.self::AREA.'"\s+selected\s*>Area one</option>#', $html);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'), 'The second press moves nothing.');
        $this->assertCount($way === 'changedSince' ? 1 : 0, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'));
        $this->assertSame(['note' => 'Second.'], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body')[$way === 'picture' ? 0 : 1] ?? null);
    }

    public function test_a_form_drawn_again_from_what_was_sent_keeps_the_place_and_meetings_it_was_drawn_with_so_a_second_press_sends_only_what_was_changed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        // Once the form is drawn, another admin moves the event to another day and another area.
        $moved = self::at('+6 days');
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['etag' => self::MOVED_TAG], [
            'place' => ['type' => 'area', 'area' => ['id' => 'AreaAreaAreaAreaArea02', 'etag' => '"r37ab5827fbdb4e7a55fa4aff249edb3c"', 'name' => 'Area two'], 'address' => null, 'words' => null],
            'meetings' => [['id' => 'MeetingMeetingMeetin02', 'etag' => '"rfdb290a91ce05945ebb714c029ed42af"', 'startsAt' => $moved, 'endsAt' => self::at('+6 days +2 hours'), 'day' => substr($moved, 0, 10), 'areas' => [['area' => ['id' => 'AreaAreaAreaAreaArea02', 'etag' => '"r37ab5827fbdb4e7a55fa4aff249edb3c"', 'name' => 'Area two'], 'startsAt' => null, 'endsAt' => null]]]],
        ]));
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $form = self::editAsDrawn((string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent());
        $typed = [...$form, 'note' => 'Bring gloves.'];
        $typed['meetings'][0]['startsAt'] = self::skipped();

        $this->patch('/admin/events/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $again = self::editAsDrawn($html);
        $again['meetings'][0]['startsAt'] = $form['meetings'][0]['startsAt'];
        $this->patch('/admin/events/'.self::EVENT, $again)->assertSessionHas('admin.done', 'The event was changed.');

        $this->assertStringContainsString('name="drawn[meetingAreas]['.self::MEETING.']" value="'.self::AREA.'||"', $html);
        $this->assertStringContainsString('name="drawn[meetingIds][]" value="'.self::MEETING.'"', $html);
        $this->assertStringContainsString('>Area two</option>', $html, 'The page was read again, as the event now stands.');
        $this->assertStringNotContainsString('name="drawn[meetingIds][]" value="MeetingMeetingMeetin02"', $html);
        $this->assertStringContainsString('name="etag" value="'.e(self::EVENT_TAG).'"', $html, 'The tag it was sent with.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'), 'Neither the place nor a time was changed by the person.');
        $sent = $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0] ?? [];
        $this->assertSame(['note' => 'Bring gloves.'], $sent['body'] ?? null);
        $this->assertSame(self::EVENT_TAG, $sent['headers']['If-Match'] ?? null);
    }

    public function test_times_saved_then_the_picture_refused_says_the_people_registered_were_told_and_draws_the_times_and_place_as_saved(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::taxTable());
        $published = ['state' => 'published', 'publishedAt' => self::at('-1 day')];
        $event = self::general($published);
        $moved = self::at('+3 days');
        $saved = self::general([...$published, 'etag' => self::MOVED_TAG], ['meetings' => [['etag' => '"r4fc4baf3cffe3a38a0cab7153df39b1d"', ...$event['meetings'][0], 'startsAt' => $moved, 'endsAt' => self::at('+3 days +2 hours'), 'day' => substr($moved, 0, 10)]]]);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $saved);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $saved);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/picture', 422, self::refused('fileRefused', 'This file is not a picture that can be used.'));
        $typed = [...self::editAsDrawn((string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent()), 'reason' => 'The room was needed.',
            'picture' => UploadedFile::fake()->createWithContent('picture.png', 'not a picture')];
        $typed['meetings'][0]['startsAt'] = self::typed($moved);
        $typed['meetings'][0]['endsAt'] = '';

        $this->patch('/admin/events/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $html = (string) $page->getContent();
        $this->patch('/admin/events/'.self::EVENT, self::editAsDrawn($html))->assertSessionHas('admin.done', 'Nothing was changed.');

        $page->assertSee('data-testid="savedNotice">'.ChangeEvent::TIMES_SAVED_TOLD.'</div>', false)->assertSee('This file is not a picture that can be used.');
        $page->assertSee('name="meetings[0][startsAt]" value="'.self::typed($moved).'"', false);
        $this->assertMatchesRegularExpression('#<option value="'.self::AREA.'"\s+selected\s*>Area one</option>#', $html);
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'), 'The second press moves nothing.');
    }

    public function test_a_link_typed_under_online_with_an_area_chosen_again_is_no_change_of_place(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $event = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $form = [...self::unchangedEdit($event), 'note' => 'Bring gloves.'];
        $form['place']['onlineLink'] = 'https://meet.example.org/class';

        $this->patch('/admin/events/'.self::EVENT, $form)->assertSessionHas('admin.done', 'The event was changed.');

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'));
        $this->assertSame([['note' => 'Bring gloves.']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
    }

    public function test_times_that_clash_after_a_tax_class_saved_come_back_warned_as_typed_and_save_anyway_sends_the_times_and_the_rest_once(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::taxTable());
        $event = self::general();
        $taxed = self::general(['etag' => self::TAXED_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies']]]);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $taxed);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, $taxed);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 409, self::refused('areaClash', 'Area one is booked then by another event.', ['meetings' => 'Area one is booked then by another event.']));
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, self::general(['etag' => self::MOVED_TAG]));
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $taxed);
        $typed = [...self::editAsDrawn((string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent()), 'note' => 'Bring gloves.',
            'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => ''], 'advisedBy' => 'The accountant'];
        $typed['meetings'][0]['startsAt'] = self::typed(self::at('+5 days'));

        $this->patch('/admin/events/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'Nothing after the times is saved.');
        $this->patch('/admin/events/'.self::EVENT, [...self::editAsDrawn((string) $page->getContent()), 'allowDoubleBooking' => '1'])->assertSessionHas('admin.done', 'The event was changed.');

        $page->assertSee('data-testid="othersSaved">Some changes were saved. Save again to send the rest.</div>', false)->assertSee('data-testid="doubleBooking"', false)->assertSee('data-testid="saveAnyway">Book anyway</button>', false);
        $page->assertSee('value="'.self::typed(self::at('+5 days')).'"', false)->assertSee('Bring gloves.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'), 'The tax class saved is not sent again.');
        $moves = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings');
        $this->assertSame([self::TAXED_TAG, self::TAXED_TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $moves));
        $this->assertTrue(((array) $moves[1]['body'])['allowDoubleBooking'] ?? null);
        $sent = $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0] ?? [];
        $this->assertSame(['note' => 'Bring gloves.'], $sent['body'] ?? null);
        $this->assertSame(self::MOVED_TAG, $sent['headers']['If-Match'] ?? null);
    }

    public function test_a_time_the_clocks_skip_and_a_place_not_chosen_are_refused_before_anything_is_sent(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $form = [...self::unchangedEdit(self::managed()), 'note' => 'Bring gloves.', 'place' => ['type' => '']];
        $form['meetings'][0]['startsAt'] = self::skipped();

        $this->patch('/admin/events/'.self::EVENT, $form)->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertSame(['meetings.0.startsAt' => 'Give a time outside the hour the clocks skip.', 'place.type' => 'Choose where it is.'], session('admin.refusal')['fields']);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT));
    }

    public function test_the_times_and_location_form_and_its_press_are_gone(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['meetings' => []]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $this->get('/admin/events/'.self::EVENT.'/meetings')->assertNotFound();
        $this->put('/admin/events/'.self::EVENT.'/meetings', ['etag' => self::EVENT_TAG])->assertStatus(405);
        $page->assertDontSee('Times and location')->assertDontSee('data-testid="setMeetings"', false);
        $page->assertDontSee('data-testid="giveTime"', false)->assertSee('name="meetings[0][startsAt]"', false)->assertDontSee('name="meetings[1][startsAt]"', false);
    }

    /**
     * A general event as readEvent answers it, its lines in no tax class of their own.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer over the defaults.
     * @param  array<string, mixed>  $event  Fields of the event over the defaults.
     * @return array<string, mixed>
     */
    private static function general(array $managed = [], array $event = []): array
    {
        return self::managed(['taxClasses' => [], ...$managed], ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening', ...$event]);
    }

    /**
     * The tax table with Goods, not taxed, and Supplies, taxed.
     *
     * @return array<string, mixed>
     */
    private static function taxTable(): array
    {
        return ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass(), B::taxClass(['key' => 'supplies', 'name' => 'Supplies', 'taxed' => true])], 'lineTypes' => []];
    }
}
