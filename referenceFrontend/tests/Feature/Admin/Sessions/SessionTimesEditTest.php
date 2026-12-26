<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\ChangeSession;
use App\Support\Kit\NoPermission;

/**
 * A session's times, areas and location in its one Edit, driven through the pages with the API's answers scripted: Date
 * and time and Location drawn after the facts in the organization's zone, sent with the facts only where a time, an
 * area or the place changed, the Reason a published session asks, the range of a session of a run, the group disabled
 * and unsent for a person who may not manage sessions, and a published session's for one who may not move it, and a
 * later call refused after the times were saved (EVT-15, EVT-8, EVT-25).
 */
final class SessionTimesEditTest extends SessionsScreenTestCase
{
    /** The session's tag as changeSession answers it once it moved. */
    private const string MOVED_TAG = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    /** What an admin who manages sessions holds. */
    private const array MANAGES = [PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionMove, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat,
        PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView];

    public function test_edit_draws_date_and_time_then_location_first_in_when_and_where_where_the_organization_is(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $session = self::managed();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);

        $page = $this->get('/admin/sessions/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-testid="whenAndWhere"', 'data-testid="eventTimes"', '<legend class="form-label visually-hidden">Date and time</legend>', '>Starts', '>Ends', 'data-testid="areaRows"',
            '>Area one</option>', 'data-testid="repeatPreset"', '>Repeat</label>', 'data-testid="eventPlace"', '>Location</', 'data-testid="eventOwnFields"', 'data-testid="eventEditAccess"'], false);
        $page->assertSee('name="areas[0][areaId]"', false)->assertSee('name="drawn[areas]" value="'.self::AREA.'||"', false);
        $page->assertSee('name="areas[__place__][areaId]"', false)->assertSee('value="add areas" formnovalidate data-mh-repeater-add>+ Add area</button>', false);
        $page->assertSee('name="startsAt" value="'.self::typed($session['startsAt']).'"', false)->assertSee('name="endsAt" value="'.self::typed($session['endsAt']).'"', false);
        $page->assertSee('name="shownStartsAt" value="'.(new \DateTimeImmutable($session['startsAt']))->format(\DATE_ATOM).'"', false);
        $page->assertSee('name="drawn[place][type]" value="area"', false);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $page->getContent());
        $page->assertDontSee('data-testid="moveReason"', false);
    }

    public function test_a_published_event_asks_the_reason_shown_once_a_time_or_the_place_changes_and_one_that_is_over_shows_its_times_and_location_as_text(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-9 days')], ['over' => true, 'place' => null, 'areas' => []]));

        $published = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $over = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $published->assertSee('<div data-testid="moveReason" data-mh-shown-on-change="startsAt endsAt areas place">', false)->assertSee('>Reason</label>', false);
        $published->assertSee('Asked where a time or the location changes. People read it on the calendar, beside the session.');
        $over->assertDontSee('data-testid="eventTimes"', false)->assertDontSee('name="startsAt"', false)->assertDontSee('name="place[type]"', false);
        $over->assertSee('data-testid="eventWhen"', false);
        $over->assertSee('<p class="mb-0" data-testid="eventLocationWords">No location yet</p>', false);
    }

    public function test_a_moved_start_is_sent_with_the_place_and_the_reason_and_the_event_keeps_its_length(): void
    {
        $this->holding(...self::MANAGES);
        $session = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/move', 200, $session);
        $later = self::at('+4 days');
        $form = self::unchangedEdit($session);
        $form['startsAt'] = self::typed($later);

        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'place' => ['type' => 'online', 'areaId' => self::AREA, 'onlineLink' => 'https://meet.example.org/class'], 'reason' => 'The room was needed.'])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame([[
            'startsAt' => self::sent($later),
            'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/class'],
            'reason' => 'The room was needed.',
        ]], array_column($this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/move'), 'body'), 'A published session is moved; the end left as drawn is not sent, so the session keeps its length.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'Nothing else changed, so no change is sent.');
    }

    public function test_a_published_session_is_moved_first_and_then_changed_with_the_tag_the_move_answered(): void
    {
        $this->holding(...self::MANAGES);
        $session = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/move', 200, [...$session, 'etag' => self::MOVED_TAG]);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $later = self::at('+4 days');
        $form = [...self::unchangedEdit($session), 'note' => 'Bring gloves.', 'reason' => 'The room was needed.'];
        $form['startsAt'] = self::typed($later);

        $this->patch('/admin/sessions/'.self::EVENT, $form)->assertSessionHas('admin.done', 'Session saved');

        $moves = $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/move');
        $changes = $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT);
        $this->assertSame([['startsAt' => self::sent($later), 'reason' => 'The room was needed.']], array_column($moves, 'body'));
        $this->assertSame($session['etag'], $moves[0]['headers']['If-Match'] ?? null);
        $this->assertSame([['note' => 'Bring gloves.']], array_column($changes, 'body'), 'The change sends the facts alone.');
        $this->assertSame(self::MOVED_TAG, $changes[0]['headers']['If-Match'] ?? null, 'The change takes the tag the move answered.');
    }

    public function test_an_end_emptied_after_a_moved_start_is_not_sent_so_the_event_keeps_its_length(): void
    {
        $this->holding(...self::MANAGES);
        $session = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/move', 200, $session);
        $later = self::at('+4 days');
        $form = self::unchangedEdit($session);
        $form['startsAt'] = self::typed($later);
        $form['endsAt'] = '';

        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'reason' => 'The room was needed.'])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame([['startsAt' => self::sent($later), 'reason' => 'The room was needed.']], array_column($this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/move'), 'body'), 'An end emptied is not sent, so the session keeps its length.');
    }

    public function test_areas_changed_are_sent_whole_and_with_script_off_add_saves_nothing(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $session = self::managed();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $form = self::unchangedEdit($session);
        $part = self::at('+2 days +1 hour');

        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'mhRepeater' => 'add areas'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'Add saves nothing.');
        $redrawn = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent());
        $this->assertSame(2, substr_count($redrawn, 'data-testid="bookedArea"'), 'The row typed, and one more.');

        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'areas' => [['areaId' => self::AREA, 'startsAt' => self::typed($part), 'endsAt' => '']]])->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame([['areas' => [['areaId' => self::AREA, 'startsAt' => self::sent($part)]]]], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'),
            'The areas go whole, and the times as drawn are not sent.');
    }

    public function test_a_fact_changed_with_a_range_chosen_sends_no_times(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $session = self::ofARun();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);

        $this->patch('/admin/sessions/'.self::EVENT, [...self::unchangedEdit($session), 'note' => 'Bring gloves.', 'range' => 'allSessions'])->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame([['note' => 'Bring gloves.', 'range' => 'allSessions']], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'));
    }

    public function test_a_start_in_the_hour_the_clocks_repeat_sent_back_as_drawn_is_no_change(): void
    {
        $this->holding(...self::MANAGES);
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
        $session = self::managed([], ['startsAt' => $starts, 'endsAt' => gmdate('Y-m-d\TH:i:s\Z', $back + 9000), 'startsOn' => substr($starts, 0, 10)]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/sessions/'.self::EVENT, [...self::editAsDrawn($html), 'note' => 'Bring gloves.'])->assertSessionHas('admin.done', 'Session saved');

        $this->assertStringContainsString('value="'.self::typed($starts).'"', $html);
        $this->assertSame([['note' => 'Bring gloves.']], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'), 'The repeated hour keeps its moment, so the session is not moved.');
    }

    public function test_times_and_place_as_drawn_are_not_sent_and_neither_is_a_reason_typed_beside_them(): void
    {
        $this->holding(...self::MANAGES);
        $session = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);

        $this->patch('/admin/sessions/'.self::EVENT, [...self::unchangedEdit($session), 'note' => 'Bring gloves.', 'reason' => 'Typed, with nothing moved.'])
            ->assertSessionHas('admin.done', 'Session saved');
        $this->patch('/admin/sessions/'.self::EVENT, self::unchangedEdit($session))->assertSessionHas('admin.done', 'Nothing changed');

        $this->assertSame([['note' => 'Bring gloves.']], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'));
    }

    public function test_the_calls_go_the_facts_with_the_times_then_repeat_the_first_with_the_forms_tag(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, self::general(['etag' => self::MOVED_TAG]));
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 201, ['items' => [self::managed(), self::managed()]]);
        $form = self::unchangedEdit(self::general());
        $form['startsAt'] = self::typed(self::at('+3 days'));

        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'note' => 'Bring shoes.', 'repeat' => 'daily', 'ends' => 'after', 'recurrence' => ['count' => '3']])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT)->assertSessionHas('admin.done', 'Session saved');

        $changes = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET'));
        $this->assertSame([
            'PATCH /api/v1/sessions/'.self::EVENT,
            'POST /api/v1/sessions/'.self::EVENT.'/repeat',
        ], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $changes));
        $this->assertSame([self::EVENT_TAG, null], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $changes));
        $this->assertSame(['note' => 'Bring shoes.', 'startsAt' => self::sent(self::at('+3 days'))], $changes[0]['body']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessions/'.self::EVENT), 'Nothing is read again for a tag.');
    }

    public function test_a_published_events_move_refused_for_its_reason_is_drawn_on_the_reason_with_what_was_typed(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $session = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/move', 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['reason' => 'Give the reason for the move.']));
        $form = [...self::unchangedEdit($session), 'note' => 'Bring gloves.'];
        $form['startsAt'] = self::typed(self::at('+3 days'));

        $this->patch('/admin/sessions/'.self::EVENT, $form)->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSee('<div data-testid="moveReason">', false)->assertSee('Give the reason for the move.')->assertDontSee('data-testid="othersSaved"', false);
        $page->assertSee('value="'.self::typed(self::at('+3 days')).'"', false)->assertSee('Bring gloves.');
    }

    public function test_for_an_event_of_a_run_the_range_chosen_moves_the_times_with_the_facts(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $session = self::ofARun();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['range' => 'That would change more than 400 sessions at once.']));
        $form = [...self::unchangedEdit($session), 'note' => 'Bring gloves.'];
        $form['startsAt'] = self::typed(self::at('+3 days'));

        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'range' => 'thisAndFollowing'])->assertSessionHas('admin.done', 'Session saved');
        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'range' => 'allSessions'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();

        $moved = self::sent(self::at('+3 days'));
        $this->assertSame([
            ['note' => 'Bring gloves.', 'startsAt' => $moved, 'range' => 'thisAndFollowing'],
            ['note' => 'Bring gloves.', 'startsAt' => $moved, 'range' => 'allSessions'],
        ], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'), 'The facts and the times go to the same range.');
        $this->assertStringContainsString('That would change more than 400 sessions at once.', $html);
        $this->assertMatchesRegularExpression('#name="range" value="allSessions"\s+checked\s*>#', $html, 'The range chosen is kept.');
    }

    public function test_a_person_who_may_not_manage_events_is_drawn_the_times_and_location_disabled_and_times_posted_anyway_send_nothing(): void
    {
        $this->holding(PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $session = self::managed();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $form = [...self::unchangedEdit($session), 'repeat' => 'weekly', 'ends' => 'after', 'recurrence' => ['count' => '4'], 'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/class']];
        $form['startsAt'] = self::typed(self::at('+3 days'));

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/sessions/'.self::EVENT, $form)->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertMatchesRegularExpression('#<fieldset disabled data-testid="eventTimes">#', $html);
        $this->assertStringContainsString('<div class="form-hint mb-3" data-testid="eventTimesNoPermission">'.e(NoPermission::WORDS).'</div>', $html);
        $this->assertStringContainsString('>Area one</option>', $html, 'The area it books is drawn, from the session, and no list is read.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessionAreas'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat'));
    }

    public function test_a_person_who_may_change_a_session_and_not_move_it_is_drawn_a_published_sessions_times_and_location_disabled(): void
    {
        $this->holding(...array_values(array_filter(self::MANAGES, static fn (PermissionKey $key): bool => $key !== PermissionKey::EventsSessionMove)));
        $this->scriptChoices();
        $session = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $form = [...self::unchangedEdit($session), 'reason' => 'The room was needed.'];
        $form['startsAt'] = self::typed(self::at('+4 days'));

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/sessions/'.self::EVENT, $form)->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertMatchesRegularExpression('#<fieldset disabled data-testid="eventTimes">#', $html);
        $this->assertMatchesRegularExpression('#<fieldset disabled data-testid="eventPlace">#', $html);
        $this->assertStringContainsString('<div class="form-hint mb-3" data-testid="eventTimesNoPermission">'.e(NoPermission::WORDS).'</div>', $html);
        $this->assertStringContainsString('<div class="form-hint mb-3" data-testid="eventPlaceNoPermission">'.e(NoPermission::WORDS).'</div>', $html);
        $this->assertMatchesRegularExpression('#<fieldset\s+data-testid="eventOwnFields">#', $html, "The session's own fields stay open.");
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/move'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT));
    }

    public function test_a_later_call_refused_after_the_times_were_saved_draws_them_as_saved(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $session = self::managed();
        $moved = self::at('+3 days');
        $saved = self::managed(['etag' => self::MOVED_TAG], ['startsAt' => $moved, 'endsAt' => self::at('+3 days +2 hours'), 'startsOn' => substr($moved, 0, 10)]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $saved);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/move', 200, $saved);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['recurrence.count' => 'Give from 2 to 52 occurrences.']));
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $saved);
        $form = [...self::unchangedEdit($session), 'note' => 'Bring gloves.', 'repeat' => 'daily', 'ends' => 'after', 'recurrence' => ['count' => '99']];
        $form['startsAt'] = self::typed($moved);
        $form['endsAt'] = '';

        $this->patch('/admin/sessions/'.self::EVENT, $form)->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $html = (string) $page->getContent();

        $page->assertSee('data-testid="othersSaved">The other changes were saved.</div>', false)->assertSee('Give from 2 to 52 occurrences.');
        $page->assertSee('name="endsAt" value="'.self::typed(self::at('+3 days +2 hours')).'"', false);
        $page->assertSee('name="shownStartsAt" value="'.(new \DateTimeImmutable($moved))->format(\DATE_ATOM).'"', false)->assertSee('name="etag" value="'.e(self::MOVED_TAG).'"', false);
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT)[0]['headers']['If-Match'] ?? null);
        $this->assertStringNotContainsString('data-mh-shown-on-change', $html);
        $page->assertSee('data-testid="savedNotice">'.ChangeSession::TIMES_SAVED_WORDS.'</div>', false)->assertDontSee(ChangeSession::TIMES_SAVED_TOLD);

        $this->patch('/admin/sessions/'.self::EVENT, [...self::editAsDrawn($html), 'repeat' => '', 'note' => 'Gloves.'])->assertSessionHas('admin.done', 'Session saved');

        $second = $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT)[1] ?? [];
        $this->assertSame(['note' => 'Gloves.'], $second['body'] ?? null, 'The second press, built from the page drawn again, moves nothing.');
        $this->assertSame(self::MOVED_TAG, $second['headers']['If-Match'] ?? null);
    }

    public function test_a_form_drawn_again_from_what_was_sent_keeps_the_place_and_areas_it_was_drawn_with_so_a_second_press_sends_only_what_was_changed(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $session = self::managed();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        // Once the form is drawn, another admin moves the session to another day and another area.
        $moved = self::at('+6 days');
        $areaTwo = ['id' => 'Areaea02', 'etag' => '"r37ab5827fbdb4e7a55fa4aff249edb3c"', 'name' => 'Area two'];
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['etag' => self::MOVED_TAG], [
            'etag' => '"r2ab11fa2b77c46a627f06022294d7198"',
            'place' => ['type' => 'area', 'area' => $areaTwo, 'address' => null, 'words' => null],
            'startsAt' => $moved, 'endsAt' => self::at('+6 days +2 hours'), 'startsOn' => substr($moved, 0, 10), 'areas' => [['area' => $areaTwo, 'startsAt' => null, 'endsAt' => null]],
        ]));
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $form = self::editAsDrawn((string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent());
        $typed = [...$form, 'note' => 'Bring gloves.', 'startsAt' => self::skipped()];

        $this->patch('/admin/sessions/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $again = [...self::editAsDrawn($html), 'startsAt' => $form['startsAt']];
        $this->patch('/admin/sessions/'.self::EVENT, $again)->assertSessionHas('admin.done', 'Session saved');

        $this->assertStringContainsString('name="drawn[areas]" value="'.self::AREA.'||"', $html);
        $this->assertStringContainsString('>Area two</option>', $html, 'The page was read again, as the session now stands.');
        $this->assertStringContainsString('name="etag" value="'.e(self::EVENT_TAG).'"', $html, 'The tag it was sent with.');
        $sent = $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT)[0] ?? [];
        $this->assertSame(['note' => 'Bring gloves.'], $sent['body'] ?? null, 'Neither the place nor a time was changed by the person.');
        $this->assertSame(self::EVENT_TAG, $sent['headers']['If-Match'] ?? null);
    }

    public function test_times_saved_then_the_repeat_refused_says_the_people_registered_were_told_and_draws_the_times_and_place_as_saved(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $published = ['state' => 'published', 'publishedAt' => self::at('-1 day')];
        $session = self::general($published);
        $moved = self::at('+3 days');
        $saved = self::general([...$published, 'etag' => self::MOVED_TAG], ['startsAt' => $moved, 'endsAt' => self::at('+3 days +2 hours'), 'startsOn' => substr($moved, 0, 10)]);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $saved);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/move', 200, $saved);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['recurrence.count' => 'Give from 2 to 52 occurrences.']));
        $typed = [...self::editAsDrawn((string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent()), 'reason' => 'The room was needed.',
            'repeat' => 'daily', 'ends' => 'after', 'recurrence' => ['count' => '99'], 'startsAt' => self::typed($moved), 'endsAt' => ''];

        $this->patch('/admin/sessions/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $html = (string) $page->getContent();
        $this->patch('/admin/sessions/'.self::EVENT, [...self::editAsDrawn($html), 'repeat' => ''])->assertSessionHas('admin.done', 'Nothing changed');

        $page->assertSee('data-testid="savedNotice">'.ChangeSession::TIMES_SAVED_TOLD.'</div>', false)->assertSee('Give from 2 to 52 occurrences.');
        $page->assertSee('name="startsAt" value="'.self::typed($moved).'"', false);
        $this->assertMatchesRegularExpression('#<option value="'.self::AREA.'"\s+selected\s*>Area one</option>#', $html);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/move'), 'The second press moves nothing.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'Nothing else changed, so no change is sent.');
    }

    public function test_a_link_typed_under_online_with_an_area_chosen_again_is_no_change_of_place(): void
    {
        $this->holding(...self::MANAGES);
        $session = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $form = [...self::unchangedEdit($session), 'note' => 'Bring gloves.'];
        $form['place']['onlineLink'] = 'https://meet.example.org/class';

        $this->patch('/admin/sessions/'.self::EVENT, $form)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame([['note' => 'Bring gloves.']], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'));
    }

    public function test_a_time_the_clocks_skip_and_a_place_not_chosen_are_refused_before_anything_is_sent(): void
    {
        $this->holding(...self::MANAGES);
        $form = [...self::unchangedEdit(self::managed()), 'note' => 'Bring gloves.', 'place' => ['type' => ''], 'startsAt' => self::skipped()];

        $this->patch('/admin/sessions/'.self::EVENT, $form)->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $this->assertSame(['startsAt' => 'Give a time outside the hour the clocks skip.', 'place.type' => 'Choose where it is.'], session('admin.refusal')['fields']);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT));
    }

    /**
     * A moment as a time typed to the minute is sent back: the same minute, in UTC.
     *
     * @param  string  $moment  The moment as the API writes it.
     */
    private static function sent(string $moment): string
    {
        return substr($moment, 0, 16).':00Z';
    }

    /**
     * A class of a run as readSession answers it, with how many sessions each range would change.
     *
     * @return array<string, mixed>
     */
    private static function ofARun(): array
    {
        return self::managed([
            'firstOfRunId' => 'FirstFir', 'runEndsOn' => substr(self::at('+60 days'), 0, 10),
            'ranges' => ['thisSession' => ['sessions' => 1, 'people' => 0], 'thisAndFollowing' => ['sessions' => 3, 'people' => 0], 'allSessions' => ['sessions' => 5, 'people' => 0]],
        ]);
    }

    /**
     * A session of an Event program as readSession answers it.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer over the defaults.
     * @param  array<string, mixed>  $session  Fields of the session over the defaults.
     * @return array<string, mixed>
     */
    private static function general(array $managed = [], array $session = []): array
    {
        return self::managed($managed, ['type' => 'event', 'program' => ['id' => 'EventPro', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'title' => 'Open evening', ...$session]);
    }
}
