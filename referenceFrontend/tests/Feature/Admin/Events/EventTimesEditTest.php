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
 * An event's times, areas and location in its one Edit (docs/design.md EVT-15, EVT-8, EVT-25), driven through
 * the pages with the API's answers scripted: Date and time and Location drawn after the facts, its start and
 * end in the organization's zone with its areas; what is sent with the facts only where a time, an area or
 * the place changed; the order of the calls, each with the tag the one before answered; the Reason a
 * published event asks; the range of an event of a run; the group disabled and unsent for a person who may
 * not manage events; a later call refused after the times were saved; the place drawn from the event after a
 * refusal that kept nothing typed, and as it was drawn where the form comes back from what was sent; and a
 * second press from each page drawn again.
 */
final class EventTimesEditTest extends EventsScreenTestCase
{
    /** The event's tag as the write of a line's tax class answers it. */
    private const string TAXED_TAG = '"r9e8d7c6b5a49382716051f2e3d4c5b6a"';

    /** The event's tag as changeEvent answers it once it moved. */
    private const string MOVED_TAG = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    /** What an admin who manages events holds. */
    private const array MANAGES = [PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat,
        PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView];

    public function test_edit_draws_date_and_time_then_location_after_the_facts_where_the_organization_is(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $event = self::managed();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $event);

        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-testid="eventOwnFields"', 'data-testid="eventTimes"', '<legend class="form-label visually-hidden">Date and time</legend>', '>Starts', '>Ends', 'data-testid="areaRows"',
            '>Area one</option>', 'data-testid="repeatPreset"', '>Repeat</label>', 'data-testid="eventPlace"', '>Location</', 'data-testid="eventEditAccess"'], false);
        $page->assertSee('name="areas[0][areaId]"', false)->assertSee('name="drawn[areas]" value="'.self::AREA.'||"', false);
        $page->assertSee('name="areas[__place__][areaId]"', false)->assertSee('value="add areas" formnovalidate data-mh-repeater-add>+ Add area</button>', false);
        $page->assertSee('name="startsAt" value="'.self::typed($event['startsAt']).'"', false)->assertSee('name="endsAt" value="'.self::typed($event['endsAt']).'"', false);
        $page->assertSee('name="shownStartsAt" value="'.(new \DateTimeImmutable($event['startsAt']))->format(\DATE_ATOM).'"', false);
        $page->assertSee('name="drawn[place][type]" value="area"', false);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $page->getContent());
        $page->assertDontSee('data-testid="moveReason"', false);
    }

    public function test_a_published_event_asks_the_reason_shown_once_a_time_or_the_place_changes_and_one_that_is_over_shows_its_times_and_location_as_text(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-9 days')], ['over' => true, 'place' => null, 'areas' => []]));

        $published = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $over = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $published->assertSee('<div data-testid="moveReason" data-mh-shown-on-change="startsAt endsAt areas place">', false)->assertSee('>Reason</label>', false);
        $published->assertSee('Asked where a time or the location changes. People read it on the calendar, beside the event.');
        $over->assertDontSee('data-testid="eventTimes"', false)->assertDontSee('name="startsAt"', false)->assertDontSee('name="place[type]"', false);
        $over->assertSee('data-testid="eventWhen"', false);
        $over->assertSee('<p class="mb-0" data-testid="eventLocationWords">No location yet</p>', false);
    }

    public function test_a_moved_start_is_sent_with_the_place_and_the_reason_and_the_event_keeps_its_length(): void
    {
        $this->holding(...self::MANAGES);
        $event = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $later = self::at('+4 days');
        $form = self::unchangedEdit($event);
        $form['startsAt'] = self::typed($later);

        $this->patch('/admin/events/'.self::EVENT, [...$form, 'place' => ['type' => 'online', 'areaId' => self::AREA, 'onlineLink' => 'https://meet.example.org/class'], 'reason' => 'The room was needed.'])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame([[
            'startsAt' => self::sent($later),
            'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/class'],
            'reason' => 'The room was needed.',
        ]], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'), 'The end left as drawn is not sent, so the event keeps its length.');
    }

    public function test_an_end_emptied_after_a_moved_start_is_not_sent_so_the_event_keeps_its_length(): void
    {
        $this->holding(...self::MANAGES);
        $event = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $later = self::at('+4 days');
        $form = self::unchangedEdit($event);
        $form['startsAt'] = self::typed($later);
        $form['endsAt'] = '';

        $this->patch('/admin/events/'.self::EVENT, [...$form, 'reason' => 'The room was needed.'])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame([['startsAt' => self::sent($later), 'reason' => 'The room was needed.']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'), 'An end emptied is not sent, so the event keeps its length.');
    }

    public function test_areas_changed_are_sent_whole_and_with_script_off_add_saves_nothing(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $event = self::managed();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $form = self::unchangedEdit($event);
        $part = self::at('+2 days +1 hour');

        $this->patch('/admin/events/'.self::EVENT, [...$form, 'mhRepeater' => 'add areas'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'Add saves nothing.');
        $redrawn = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent());
        $this->assertSame(2, substr_count($redrawn, 'data-testid="bookedArea"'), 'The row typed, and one more.');

        $this->patch('/admin/events/'.self::EVENT, [...$form, 'areas' => [['areaId' => self::AREA, 'startsAt' => self::typed($part), 'endsAt' => '']]])->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame([['areas' => [['areaId' => self::AREA, 'startsAt' => self::sent($part)]]]], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'),
            'The areas go whole, and the times as drawn are not sent.');
    }

    public function test_a_fact_changed_with_a_range_chosen_sends_no_times(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $event = self::ofARun();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);

        $this->patch('/admin/events/'.self::EVENT, [...self::unchangedEdit($event), 'note' => 'Bring gloves.', 'range' => 'allEvents'])->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame([['note' => 'Bring gloves.', 'range' => 'allEvents']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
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
        $event = self::managed([], ['startsAt' => $starts, 'endsAt' => gmdate('Y-m-d\TH:i:s\Z', $back + 9000), 'startsOn' => substr($starts, 0, 10)]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/events/'.self::EVENT, [...self::editAsDrawn($html), 'note' => 'Bring gloves.'])->assertSessionHas('admin.done', 'Event saved');

        $this->assertStringContainsString('value="'.self::typed($starts).'"', $html);
        $this->assertSame([['note' => 'Bring gloves.']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'), 'The repeated hour keeps its moment, so the event is not moved.');
    }

    public function test_times_and_place_as_drawn_are_not_sent_and_neither_is_a_reason_typed_beside_them(): void
    {
        $this->holding(...self::MANAGES);
        $event = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);

        $this->patch('/admin/events/'.self::EVENT, [...self::unchangedEdit($event), 'note' => 'Bring gloves.', 'reason' => 'Typed, with nothing moved.'])
            ->assertSessionHas('admin.done', 'Event saved');
        $this->patch('/admin/events/'.self::EVENT, self::unchangedEdit($event))->assertSessionHas('admin.done', 'Nothing changed');

        $this->assertSame([['note' => 'Bring gloves.']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
    }

    public function test_the_calls_go_tax_class_then_the_facts_with_the_times_then_repeat_each_with_the_tag_the_one_before_answered(): void
    {
        $this->holding(...self::MANAGES, ...[PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView]);
        $general = static fn (array $managed): array => self::managed($managed, ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening']);
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, $general(['etag' => self::TAXED_TAG]));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $general(['etag' => self::MOVED_TAG]));
        $this->api->respond('POST', '/api/v1/events/'.self::EVENT.'/repeat', 201, ['items' => [self::managed(), self::managed()]]);
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none', 'private' => '0',
            'registration' => 'here', 'seats' => '6', 'guestLimit' => '0', 'pricingLevels' => '', 'agreementsAsked' => '1', 'note' => '',
            'taxClasses' => ['classSeat' => '', 'materialsFee' => '']];
        $form = self::unchangedEdit($general([]));
        $form['startsAt'] = self::typed(self::at('+3 days'));

        $this->patch('/admin/events/'.self::EVENT, [...$form, ...$drawn, 'categoryIds' => [self::CATEGORY], 'type' => '', 'drawn' => [...$form['drawn'], ...$drawn],
            'note' => 'Bring shoes.', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => ''], 'advisedBy' => 'The accountant', 'repeat' => 'daily', 'ends' => 'after', 'recurrence' => ['count' => '3']])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'Event saved');

        $changes = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET'));
        $this->assertSame([
            'PUT /api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass',
            'PATCH /api/v1/events/'.self::EVENT,
            'POST /api/v1/events/'.self::EVENT.'/repeat',
        ], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $changes));
        $this->assertSame([self::EVENT_TAG, self::TAXED_TAG, null], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $changes));
        $this->assertSame(['note' => 'Bring shoes.', 'startsAt' => self::sent(self::at('+3 days'))], $changes[1]['body']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT), 'Nothing is read again for a tag.');
    }

    public function test_a_published_events_move_refused_for_its_reason_is_drawn_on_the_reason_with_what_was_typed(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $event = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['reason' => 'Give the reason for the move.']));
        $form = [...self::unchangedEdit($event), 'note' => 'Bring gloves.'];
        $form['startsAt'] = self::typed(self::at('+3 days'));

        $this->patch('/admin/events/'.self::EVENT, $form)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('<div data-testid="moveReason">', false)->assertSee('Give the reason for the move.')->assertDontSee('data-testid="othersSaved"', false);
        $page->assertSee('value="'.self::typed(self::at('+3 days')).'"', false)->assertSee('Bring gloves.');
    }

    public function test_for_an_event_of_a_run_the_range_chosen_moves_the_times_with_the_facts(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $event = self::ofARun();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['range' => 'That would change more than 400 events at once.']));
        $form = [...self::unchangedEdit($event), 'note' => 'Bring gloves.'];
        $form['startsAt'] = self::typed(self::at('+3 days'));

        $this->patch('/admin/events/'.self::EVENT, [...$form, 'range' => 'thisAndFollowing'])->assertSessionHas('admin.done', 'Event saved');
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'range' => 'allEvents'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $moved = self::sent(self::at('+3 days'));
        $this->assertSame([
            ['note' => 'Bring gloves.', 'startsAt' => $moved, 'range' => 'thisAndFollowing'],
            ['note' => 'Bring gloves.', 'startsAt' => $moved, 'range' => 'allEvents'],
        ], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'), 'The facts and the times go to the same range.');
        $this->assertStringContainsString('That would change more than 400 events at once.', $html);
        $this->assertMatchesRegularExpression('#name="range" value="allEvents"\s+checked\s*>#', $html, 'The range chosen is kept.');
    }

    public function test_a_person_who_may_not_manage_events_is_drawn_the_times_and_location_disabled_and_times_posted_anyway_send_nothing(): void
    {
        $this->holding(PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $form = [...self::unchangedEdit($event), 'repeat' => 'weekly', 'ends' => 'after', 'recurrence' => ['count' => '4'], 'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/class']];
        $form['startsAt'] = self::typed(self::at('+3 days'));

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/events/'.self::EVENT, $form)->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertMatchesRegularExpression('#<fieldset disabled data-testid="eventTimes">#', $html);
        $this->assertStringContainsString('<div class="form-hint mb-3" data-testid="eventTimesNoPermission">'.e(NoPermission::WORDS).'</div>', $html);
        $this->assertStringContainsString('>Area one</option>', $html, 'The area it books is drawn, from the event, and no list is read.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/eventAreas'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/repeat'));
    }

    public function test_a_later_call_refused_after_the_times_were_saved_draws_them_as_saved(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $event = self::managed();
        $moved = self::at('+3 days');
        $saved = self::managed(['etag' => self::MOVED_TAG], ['startsAt' => $moved, 'endsAt' => self::at('+3 days +2 hours'), 'startsOn' => substr($moved, 0, 10)]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $saved);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $saved);
        $this->api->respond('POST', '/api/v1/events/'.self::EVENT.'/repeat', 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['recurrence.count' => 'Give from 2 to 52 occurrences.']));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $saved);
        $form = [...self::unchangedEdit($event), 'note' => 'Bring gloves.', 'repeat' => 'daily', 'ends' => 'after', 'recurrence' => ['count' => '99']];
        $form['startsAt'] = self::typed($moved);
        $form['endsAt'] = '';

        $this->patch('/admin/events/'.self::EVENT, $form)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $html = (string) $page->getContent();

        $page->assertSee('data-testid="othersSaved">The other changes were saved.</div>', false)->assertSee('Give from 2 to 52 occurrences.');
        $page->assertSee('name="endsAt" value="'.self::typed(self::at('+3 days +2 hours')).'"', false);
        $page->assertSee('name="shownStartsAt" value="'.(new \DateTimeImmutable($moved))->format(\DATE_ATOM).'"', false)->assertSee('name="etag" value="'.e(self::MOVED_TAG).'"', false);
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0]['headers']['If-Match'] ?? null);
        $this->assertStringNotContainsString('data-mh-shown-on-change', $html);
        $page->assertSee('data-testid="savedNotice">'.ChangeEvent::TIMES_SAVED_WORDS.'</div>', false)->assertDontSee(ChangeEvent::TIMES_SAVED_TOLD);

        $this->patch('/admin/events/'.self::EVENT, [...self::editAsDrawn($html), 'repeat' => '', 'note' => 'Gloves.'])->assertSessionHas('admin.done', 'Event saved');

        $second = $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[1] ?? [];
        $this->assertSame(['note' => 'Gloves.'], $second['body'] ?? null, 'The second press, built from the page drawn again, moves nothing.');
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
        $this->holding(...self::MANAGES, ...[PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView]);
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
            $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::TAXED_TAG]));
            $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 412, self::refused('changedSinceRead', 'Someone changed this event since you opened it. Open it again, then save.'));
        } else {
            $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/picture', 422, self::refused('fileRefused', 'This file is not a picture that can be used.'));
        }
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);

        $this->patch('/admin/events/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/events/'.self::EVENT, [...self::editAsDrawn($html), 'note' => 'Second.'])->assertSessionHas('admin.done', 'Event saved');

        $this->assertMatchesRegularExpression('#name="place\[type\]" value="area"\s+checked[\s>]#', $html, 'The event\'s area is chosen.');
        $this->assertMatchesRegularExpression('#<option value="'.self::AREA.'"\s+selected\s*>Area one</option>#', $html);
        $this->assertCount($way === 'changedSince' ? 1 : 0, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'));
        $this->assertSame(['note' => 'Second.'], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body')[$way === 'picture' ? 0 : 1] ?? null, 'The second press moves nothing.');
    }

    public function test_a_form_drawn_again_from_what_was_sent_keeps_the_place_and_areas_it_was_drawn_with_so_a_second_press_sends_only_what_was_changed(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $event = self::managed();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        // Once the form is drawn, another admin moves the event to another day and another area.
        $moved = self::at('+6 days');
        $areaTwo = ['id' => 'AreaAreaAreaAreaArea02', 'etag' => '"r37ab5827fbdb4e7a55fa4aff249edb3c"', 'name' => 'Area two'];
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['etag' => self::MOVED_TAG], [
            'place' => ['type' => 'area', 'area' => $areaTwo, 'address' => null, 'words' => null],
            'startsAt' => $moved, 'endsAt' => self::at('+6 days +2 hours'), 'startsOn' => substr($moved, 0, 10), 'areas' => [['area' => $areaTwo, 'startsAt' => null, 'endsAt' => null]],
        ]));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $form = self::editAsDrawn((string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent());
        $typed = [...$form, 'note' => 'Bring gloves.', 'startsAt' => self::skipped()];

        $this->patch('/admin/events/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $again = [...self::editAsDrawn($html), 'startsAt' => $form['startsAt']];
        $this->patch('/admin/events/'.self::EVENT, $again)->assertSessionHas('admin.done', 'Event saved');

        $this->assertStringContainsString('name="drawn[areas]" value="'.self::AREA.'||"', $html);
        $this->assertStringContainsString('>Area two</option>', $html, 'The page was read again, as the event now stands.');
        $this->assertStringContainsString('name="etag" value="'.e(self::EVENT_TAG).'"', $html, 'The tag it was sent with.');
        $sent = $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0] ?? [];
        $this->assertSame(['note' => 'Bring gloves.'], $sent['body'] ?? null, 'Neither the place nor a time was changed by the person.');
        $this->assertSame(self::EVENT_TAG, $sent['headers']['If-Match'] ?? null);
    }

    public function test_times_saved_then_the_picture_refused_says_the_people_registered_were_told_and_draws_the_times_and_place_as_saved(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::taxTable());
        $published = ['state' => 'published', 'publishedAt' => self::at('-1 day')];
        $event = self::general($published);
        $moved = self::at('+3 days');
        $saved = self::general([...$published, 'etag' => self::MOVED_TAG], ['startsAt' => $moved, 'endsAt' => self::at('+3 days +2 hours'), 'startsOn' => substr($moved, 0, 10)]);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $saved);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $saved);
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/picture', 422, self::refused('fileRefused', 'This file is not a picture that can be used.'));
        $typed = [...self::editAsDrawn((string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent()), 'reason' => 'The room was needed.',
            'picture' => UploadedFile::fake()->createWithContent('picture.png', 'not a picture'), 'startsAt' => self::typed($moved), 'endsAt' => ''];

        $this->patch('/admin/events/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $html = (string) $page->getContent();
        $this->patch('/admin/events/'.self::EVENT, self::editAsDrawn($html))->assertSessionHas('admin.done', 'Nothing changed');

        $page->assertSee('data-testid="savedNotice">'.ChangeEvent::TIMES_SAVED_TOLD.'</div>', false)->assertSee('This file is not a picture that can be used.');
        $page->assertSee('name="startsAt" value="'.self::typed($moved).'"', false);
        $this->assertMatchesRegularExpression('#<option value="'.self::AREA.'"\s+selected\s*>Area one</option>#', $html);
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'The second press moves nothing.');
    }

    public function test_a_link_typed_under_online_with_an_area_chosen_again_is_no_change_of_place(): void
    {
        $this->holding(...self::MANAGES);
        $event = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $form = [...self::unchangedEdit($event), 'note' => 'Bring gloves.'];
        $form['place']['onlineLink'] = 'https://meet.example.org/class';

        $this->patch('/admin/events/'.self::EVENT, $form)->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame([['note' => 'Bring gloves.']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
    }

    public function test_times_that_clash_after_a_tax_class_saved_come_back_warned_as_typed_and_save_anyway_sends_the_times_and_the_rest_once(): void
    {
        $this->holding(...self::MANAGES, ...[PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView]);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::taxTable());
        $event = self::general();
        $taxed = self::general(['etag' => self::TAXED_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies']]]);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $taxed);
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, $taxed);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 409, self::refused('areaClash', 'Area one is booked then by another event.', ['areas' => 'Area one is booked then by another event.']));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::MOVED_TAG]));
        $typed = [...self::editAsDrawn((string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent()), 'note' => 'Bring gloves.',
            'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => ''], 'advisedBy' => 'The accountant', 'startsAt' => self::typed(self::at('+5 days'))];

        $this->patch('/admin/events/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $this->patch('/admin/events/'.self::EVENT, [...self::editAsDrawn((string) $page->getContent()), 'allowDoubleBooking' => '1'])->assertSessionHas('admin.done', 'Event saved');

        $page->assertSee('data-testid="othersSaved">The other changes were saved.</div>', false)->assertSee('data-testid="doubleBooking"', false)->assertSee('data-testid="saveAnyway">Book anyway</button>', false);
        $page->assertSee('value="'.self::typed(self::at('+5 days')).'"', false)->assertSee('Bring gloves.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'), 'The tax class saved is not sent again.');
        $changes = $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT);
        $this->assertSame([self::TAXED_TAG, self::TAXED_TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $changes));
        $this->assertSame(['note' => 'Bring gloves.', 'startsAt' => self::sent(self::at('+5 days')), 'allowDoubleBooking' => true], $changes[1]['body'] ?? null);
    }

    public function test_a_time_the_clocks_skip_and_a_place_not_chosen_are_refused_before_anything_is_sent(): void
    {
        $this->holding(...self::MANAGES);
        $form = [...self::unchangedEdit(self::managed()), 'note' => 'Bring gloves.', 'place' => ['type' => ''], 'startsAt' => self::skipped()];

        $this->patch('/admin/events/'.self::EVENT, $form)->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertSame(['startsAt' => 'Give a time outside the hour the clocks skip.', 'place.type' => 'Choose where it is.'], session('admin.refusal')['fields']);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT));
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
     * A class of a run as readEvent answers it, with how many events each range would change.
     *
     * @return array<string, mixed>
     */
    private static function ofARun(): array
    {
        return self::managed([
            'firstOfRunId' => 'FirstFirstFirstFirst01', 'runEndsOn' => substr(self::at('+60 days'), 0, 10),
            'ranges' => ['thisEvent' => ['events' => 1, 'people' => 0], 'thisAndFollowing' => ['events' => 3, 'people' => 0], 'allEvents' => ['events' => 5, 'people' => 0]],
        ]);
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
