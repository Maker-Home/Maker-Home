<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The screens of an event that recurs (docs/design.md EVT-15, EVT-8), driven through the pages with the
 * API's answers scripted: Repeat's list of the usual rules and its custom rule, what each sends, and the
 * line after Save; the event's one line of its rule, with All events in this series leading to the list
 * kept to the run; and the three plain choices on Cancel and on Times and location, the button's count,
 * and what each sends.
 */
final class RecurringEventScreensTest extends EventsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    private const string FIRST = 'FirstFirstFirstFirst01';

    public function test_repeat_draws_the_usual_choices_first_and_custom_alone_shows_its_rule(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $local = self::dayOfMonth(10);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::startingAt($local));

        $page = $this->get('/admin/events/'.self::EVENT.'/repeats/new');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $own = strtoupper(substr($local->format('D'), 0, 2));
        $this->assertSame(self::presets($local, 'Monthly on the second '.$local->format('l')), self::choicesOf($html, 'repeat'));
        $this->assertMatchesRegularExpression('#<option value="weekly" selected>#', $html);
        $page->assertSee('<p class="mh-modal__line">Safety class one</p>', false)->assertSee('>Save</button>', false);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', $html);
        $page->assertSee('data-mh-shown-when="repeat:custom" data-testid="repeatCustom"', false)->assertSee('data-mh-shown-when="recurrence[frequency]:weekly"', false);
        $page->assertSeeInOrder(['Repeat every', 'name="recurrence[interval]" value="1"', '<option value="weekly" data-mh-one="week" data-mh-many="weeks" selected>week</option>'], false);
        $this->assertSame(1, preg_match_all('#class="btn-check"[^>]*\bchecked\b[^>]*\bdisabled>#', $html), 'Only the event\'s own day is pressed, and it stays pressed.');
        $this->assertMatchesRegularExpression('#value="'.$own.'" autocomplete="off" data-testid="weekday-'.$own.'" checked disabled>#', $html);
        preg_match_all('#<label class="btn btn-sm btn-icon btn-outline-primary rounded-circle" for="[^"]+"><span aria-hidden="true">(.)</span><span class="visually-hidden">([A-Za-z]+)</span></label>#', $html, $days);
        $this->assertSame(['M', 'T', 'W', 'T', 'F', 'S', 'S'], $days[1]);
        $this->assertSame(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], $days[2]);
        $this->assertSame(['Monthly on day 10', 'Monthly on the second '.$local->format('l')], self::choicesOf($html, 'monthlyOn'));
        $page->assertSeeInOrder(['Ends', 'Never', 'On', 'After', 'occurrences'])->assertSee('name="ends" value="after" checked', false);
        $page->assertSee('name="recurrence[count]" value="13"', false)->assertSee('data-mh-value-by="repeat"', false);
        $page->assertDontSee('own day')->assertDontSee('count this event')->assertDontSee('form-hint', false)->assertDontSee('Continue');
    }

    public function test_the_monthly_choices_follow_the_events_day_in_its_month(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $last = self::dayOfMonth(25);
        $fifth = self::dayOfMonth(29);
        foreach ([$last, $fifth] as $local) {
            $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::startingAt($local));
        }

        $pages = array_map(fn (): string => (string) $this->get('/admin/events/'.self::EVENT.'/repeats/new')->assertOk()->getContent(), [1, 2]);

        $this->assertSame(self::presets($last, 'Monthly on the fourth '.$last->format('l'), 'Monthly on the last '.$last->format('l')), self::choicesOf($pages[0], 'repeat'), 'The last such weekday is offered as well.');
        $this->assertSame(['Monthly on day 25', 'Monthly on the fourth '.$last->format('l'), 'Monthly on the last '.$last->format('l')], self::choicesOf($pages[0], 'monthlyOn'));
        $this->assertSame(self::presets($fifth, 'Monthly on day 29', 'Monthly on the last '.$fifth->format('l')), self::choicesOf($pages[1], 'repeat'), 'A fifth weekday has no number: its day of the month stands in.');
        $this->assertSame(['Monthly on day 29', 'Monthly on the last '.$fifth->format('l')], self::choicesOf($pages[1], 'monthlyOn'));
    }

    /**
     * Each choice of the list, or a custom rule, with each end, as the form sends it and as the
     * recurrence goes to the API, on the event's day of the month given; `{own}` stands for the event's
     * own weekday, `{day}` for its day of the month, `{weekdays}` for its own weekday with Sunday and
     * Monday, and `{until}` for an end day.
     *
     * @return array<string, array{0: int, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function choices(): array
    {
        return [
            'weekly, after 13' => [10, ['repeat' => 'weekly', 'recurrence' => ['count' => '13'], 'ends' => 'after'], ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['{own}'], 'count' => 13]],
            'daily, never' => [10, ['repeat' => 'daily', 'recurrence' => ['count' => '13'], 'ends' => 'never'], ['frequency' => 'daily', 'interval' => 1]],
            'every weekday, on a day' => [10, ['repeat' => 'weekdays', 'recurrence' => ['until' => '{until}'], 'ends' => 'on'], ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['MO', 'TU', 'WE', 'TH', 'FR'], 'until' => '{until}']],
            'monthly on the numbered weekday' => [10, ['repeat' => 'monthlyWeekday', 'recurrence' => ['count' => '12'], 'ends' => 'after'], ['frequency' => 'monthly', 'interval' => 1, 'byDay' => ['2{own}'], 'count' => 12]],
            'monthly on the last weekday' => [25, ['repeat' => 'monthlyLast', 'recurrence' => ['count' => '12'], 'ends' => 'after'], ['frequency' => 'monthly', 'interval' => 1, 'byDay' => ['-1{own}'], 'count' => 12]],
            'monthly on its day' => [29, ['repeat' => 'monthlyDay', 'recurrence' => ['count' => '12'], 'ends' => 'after'], ['frequency' => 'monthly', 'interval' => 1, 'byMonthDay' => ['{day}'], 'count' => 12]],
            'annually, after 3' => [10, ['repeat' => 'yearly', 'recurrence' => ['count' => '3', 'until' => '{until}'], 'ends' => 'after'], ['frequency' => 'yearly', 'interval' => 1, 'count' => 3]],
            'custom every 3 days, never' => [10, ['repeat' => 'custom', 'recurrence' => ['frequency' => 'daily', 'interval' => '3'], 'ends' => 'never'], ['frequency' => 'daily', 'interval' => 3]],
            'custom every 2 weeks on two days, after 4' => [10, ['repeat' => 'custom', 'recurrence' => ['frequency' => 'weekly', 'interval' => '2', 'byDay' => ['SU', 'MO'], 'count' => '4'], 'ends' => 'after'], ['frequency' => 'weekly', 'interval' => 2, 'byDay' => '{weekdays}', 'count' => 4]],
            'custom monthly on its day, on a day' => [10, ['repeat' => 'custom', 'recurrence' => ['frequency' => 'monthly', 'interval' => '1', 'until' => '{until}'], 'monthlyOn' => 'day', 'ends' => 'on'], ['frequency' => 'monthly', 'interval' => 1, 'byMonthDay' => ['{day}'], 'until' => '{until}']],
            'custom every 2 months on the numbered weekday' => [10, ['repeat' => 'custom', 'recurrence' => ['frequency' => 'monthly', 'interval' => '2', 'count' => '6'], 'monthlyOn' => 'weekday', 'ends' => 'after'], ['frequency' => 'monthly', 'interval' => 2, 'byDay' => ['2{own}'], 'count' => 6]],
            'custom every 2 years, after 3' => [10, ['repeat' => 'custom', 'recurrence' => ['frequency' => 'yearly', 'interval' => '2', 'count' => '3'], 'ends' => 'after'], ['frequency' => 'yearly', 'interval' => 2, 'count' => 3]],
        ];
    }

    /**
     * @param  int  $dayOfMonth  The event's day of the month.
     * @param  array<string, mixed>  $typed  What the form sends.
     * @param  array<string, mixed>  $sent  The recurrence the API is sent.
     */
    #[DataProvider('choices')]
    public function test_each_choice_is_sent_as_its_recurrence(int $dayOfMonth, array $typed, array $sent): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $local = self::dayOfMonth($dayOfMonth);
        $own = strtoupper(substr($local->format('D'), 0, 2));
        $until = $local->modify('+150 days')->format('Y-m-d');
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::startingAt($local));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 201, ['items' => [self::managed()]]);
        $fill = static function (mixed $value) use (&$fill, $own, $until, $local): mixed {
            return match (true) {
                is_array($value) => array_map($fill, $value),
                $value === '{until}' => $until,
                $value === '{day}' => (int) $local->format('j'),
                is_string($value) => str_replace('{own}', $own, $value),
                default => $value,
            };
        };
        $expected = $fill($sent);
        if (($expected['byDay'] ?? null) === '{weekdays}') {
            $expected['byDay'] = array_values(array_filter(['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'], static fn (string $day): bool => in_array($day, ['SU', 'MO', $own], true)));
        }

        $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => self::KEY, ...$fill($typed)])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertSame(['recurrence' => $expected], $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/repeats')[0]['body'], 'Each choice sends its own rule, and only the chosen end.');
    }

    public function test_a_custom_last_weekday_is_refused_on_its_choice_for_a_day_that_is_not_it(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::startingAt(self::dayOfMonth(10)));

        $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => self::KEY, 'repeat' => 'custom', 'recurrence' => ['frequency' => 'monthly', 'interval' => '1', 'count' => '12'], 'monthlyOn' => 'last', 'ends' => 'after'])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT.'/repeats/new');

        $this->assertSame(['monthlyOn' => 'This event is not on the last such weekday of its month. Choose another day of the month.'], session('admin.refusal')['fields']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/repeats'));
    }

    public function test_save_creates_the_events_at_once_and_says_how_many_or_that_the_event_now_repeats(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::startingAt(self::dayOfMonth(10)));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 201, ['items' => [self::managed(), self::managed(), self::managed()]]);
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 201, ['items' => [self::managed(), self::managed()]]);

        $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => self::KEY, 'repeat' => 'weekly', 'recurrence' => ['count' => '4'], 'ends' => 'after'])
            ->assertSessionHas('admin.done', 'Created 3 events.');
        $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => str_repeat('b', 32), 'repeat' => 'daily', 'ends' => 'never'])
            ->assertSessionHas('admin.done', 'The event now repeats.');

        $this->assertSame([self::KEY, str_repeat('b', 32)], array_map(static fn (array $call): mixed => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/repeats')));
        $this->post('/admin/events/'.self::EVENT.'/repeats/review', ['repeat' => 'daily', 'ends' => 'never'])->assertStatus(405);
    }

    public function test_a_refusal_is_drawn_on_its_field_or_under_repeat_where_its_field_is_not_drawn(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::startingAt(self::dayOfMonth(10)));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 400, self::refused('malformed', 'Some of what was entered needs another look.', ['recurrence.count' => 'A repeat makes at most 366 events.']));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 400, self::refused('malformed', 'Some of what was entered needs another look.', ['recurrence.byDay' => 'The days include the event\'s own day.']));

        $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => self::KEY, 'repeat' => 'custom', 'recurrence' => ['frequency' => 'daily', 'interval' => '1', 'count' => '400'], 'ends' => 'after'])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT.'/repeats/new');
        $count = $this->get('/admin/events/'.self::EVENT.'/repeats/new')->assertOk();
        $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => self::KEY, 'repeat' => 'weekdays', 'recurrence' => ['count' => '13'], 'ends' => 'after']);
        $preset = (string) $this->get('/admin/events/'.self::EVENT.'/repeats/new')->assertOk()->getContent();

        $count->assertSee('data-testid="refusal"', false);
        $this->assertMatchesRegularExpression('#class="form-control w-auto is-invalid" name="recurrence\[count\]" value="400"[^>]*>\s*<span>occurrences</span>\s*</div>\s*<div class="invalid-feedback d-block">A repeat makes at most 366 events.</div>#', (string) $count->getContent());
        $count->assertSee('<option value="custom" selected>', false)->assertSee('<option value="daily" data-mh-one="day" data-mh-many="days" selected>day</option>', false);
        $this->assertMatchesRegularExpression('#class="form-select is-invalid" id="repeat-repeat" name="repeat">.*?</select>\s*<div class="invalid-feedback d-block">The days include the event&\#039;s own day.</div>#s', $preset);
    }

    public function test_the_events_page_says_its_rule_in_one_line_and_leads_to_all_events_in_its_series(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll);
        $ends = substr(self::at('+60 days'), 0, 10);
        $rule = ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['TU', 'TH'], 'byMonthDay' => [], 'count' => 10, 'until' => null];
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['runEndsOn' => $ends, 'firstOfRunId' => self::FIRST, 'recurrence' => $rule]));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['runEndsOn' => null, 'firstOfRunId' => null, 'recurrence' => [...$rule, 'count' => null]]));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $counted = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $endless = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $none = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $counted->assertSee('<span data-testid="runRule">Repeats weekly on Tuesday, Thursday, 10 times</span> ·', false);
        $counted->assertSee('href="http://localhost/admin/events?firstOfRunId='.self::FIRST.'" data-testid="runEvents">All events in this series</a>', false);
        $counted->assertDontSee('Its run')->assertDontSee('The run ends on')->assertDontSee('The first of the run');
        $endless->assertSee('<span data-testid="runRule">Repeats weekly on Tuesday, Thursday</span>', false)->assertSee('href="http://localhost/admin/events?firstOfRunId='.self::EVENT.'"', false);
        $none->assertDontSee('data-testid="run"', false)->assertDontSee('All events in this series');
    }

    public function test_one_runs_list_asks_the_list_for_the_run_says_one_run_with_its_remove_and_an_event_opened_from_it_steps_through_it(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsCourseView, PermissionKey::AccessAreaView);
        $this->api->fallback('GET', '/api/v1/eventCategories', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $row = self::managed(['firstOfRunId' => self::FIRST], ['title' => 'The third night']);
        $this->api->answer('GET', '/api/v1/events', 200, A::list([$row]));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $row);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT.'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => self::FIRST, 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'The first night'], 'next' => null,
            'place' => 2, 'total' => 2, 'totalIsMore' => false, 'inList' => true,
        ]);
        $from = '/admin/events?firstOfRunId='.self::FIRST;

        $page = $this->get($from)->assertOk();
        $steps = (string) $this->get('/admin/events/'.self::EVENT.'?from='.rawurlencode($from))->assertOk()->getContent();

        $this->assertSame(self::FIRST, $this->api->callsTo('GET', '/api/v1/events')[0]['query']['firstOfRunId'] ?? null);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/managedEvents'), 'The run is one filter of the one list.');
        $page->assertSee('The third night')->assertSee('data-testid="oneRun"><span class="badge bg-secondary-lt">One run</span>', false);
        $page->assertSee('href="http://localhost/admin/events" data-mh-target="listElsewhere listBar listResults" data-testid="removeRun">Remove filter</a>', false);
        $page->assertSee('name="firstOfRunId" value="'.self::FIRST.'"', false)->assertDontSee('>One run</option>', false);
        $this->assertSame(self::FIRST, $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT.'/neighbors')[0]['query']['firstOfRunId'] ?? null);
        $this->assertStringContainsString('Previous result: The first night', $steps);
    }

    public function test_cancel_of_an_event_of_a_run_offers_three_plain_choices_and_the_button_carries_the_count(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::ofRun(['thisEvent' => [1, 1], 'thisAndFollowing' => [3, 4], 'allEvents' => [0, 0]]));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/cancellation', 200, self::managed(['state' => 'canceled']));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/cancellation', 200, self::managed(['state' => 'canceled']));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $this->post('/admin/events/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'reason' => 'The shop is closed.', 'range' => 'thisAndFollowing'])
            ->assertSessionHas('admin.done', 'The events were canceled.');
        $this->post('/admin/events/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('b', 32), 'reason' => 'Ill.', 'range' => 'thisEvent'])
            ->assertSessionHas('admin.done', 'The event was canceled.');

        $box = self::between((string) $page->getContent(), 'data-testid="cancelBox"', '</details>');
        preg_match_all('#<label class="form-check-label" for="[^"]+">([^<]+)#', $box, $choices);
        $this->assertSame(['This event', 'This and following events', 'All events'], $choices[1]);
        $this->assertMatchesRegularExpression('#name="range" value="thisEvent" checked\s*>#', $box);
        $this->assertMatchesRegularExpression('#data-testid="range-allEvents" title="Nothing left to cancel">\s*<input[^>]*value="allEvents"\s+disabled>\s*<label[^>]*>All events<span class="visually-hidden">, Nothing left to cancel</span>#', $box);
        $this->assertStringContainsString('<p data-mh-shown-when="range:thisEvent" data-testid="cancelPeople-thisEvent">1 registered person will be told and refunded.</p>', $box);
        $this->assertStringContainsString('<p data-mh-shown-when="range:thisAndFollowing" data-testid="cancelPeople-thisAndFollowing">4 registered people will be told and refunded.</p>', $box);
        $this->assertStringNotContainsString('cancelPeople-allEvents', $box);
        $this->assertStringContainsString('data-mh-shown-when="range:thisAndFollowing" data-testid="cancelRange-thisAndFollowing">Cancel 3 events</button>', $box);
        $this->assertStringNotContainsString('cancelRange-allEvents', $box, 'A choice that would cancel nothing has no button.');
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger" data-mh-shown-when="range:thisEvent">Cancel event</button>', $box);
        $this->assertStringNotContainsString('It frees its area.', $box);
        $sent = array_column($this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/cancellation'), 'body');
        $this->assertSame([['reason' => 'The shop is closed.', 'range' => 'thisAndFollowing'], ['reason' => 'Ill.', 'range' => 'thisEvent']], $sent);
    }

    public function test_a_refusal_of_a_range_opens_the_box_again_with_the_servers_words_and_the_choice_kept(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::ofRun(['thisEvent' => [1, 0], 'thisAndFollowing' => [2, 0], 'allEvents' => [5, 2]]));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/cancellation', 400, self::refused('malformed', 'Some of what was entered needs another look.', ['range' => 'You can\'t cancel more than 400 events at once.']));

        $this->post('/admin/events/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'reason' => 'Closed.', 'range' => 'allEvents'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $box = self::between($page, 'data-testid="cancelBox"', '</details>');
        $this->assertStringContainsString('You can&#039;t cancel more than 400 events at once.', $box);
        $this->assertMatchesRegularExpression('#name="range" value="allEvents"\s+checked\s*>#', $box);
        $this->assertStringContainsString('Cancel 5 events</button>', $box);
    }

    public function test_cancel_of_an_event_of_no_run_asks_no_choice(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['ranges' => ['thisEvent' => ['events' => 1, 'people' => 2], 'thisAndFollowing' => null, 'allEvents' => null]]));

        $box = self::between((string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent(), 'data-testid="cancelBox"', '</details>');

        $this->assertStringNotContainsString('name="range"', $box);
        $this->assertStringContainsString('<p>It frees its area.', $box);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">Cancel it</button>', $box);
    }

    public function test_times_and_location_of_an_event_of_a_run_offers_the_same_choice_and_sends_the_range(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $event = self::ofRun(['thisEvent' => [1, 2], 'thisAndFollowing' => [0, 0], 'allEvents' => [6, 9]]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $event);
        $meeting = $event['meetings'][0];

        $page = $this->get('/admin/events/'.self::EVENT.'/meetings');
        $this->put('/admin/events/'.self::EVENT.'/meetings', [
            'etag' => self::EVENT_TAG,
            'range' => 'allEvents',
            'meetings' => [['id' => self::MEETING, 'etag' => '"r65259f277c58aa8ba97b340ee8ca7c79"', 'startsAt' => self::typed($meeting['startsAt']), 'endsAt' => self::typed($meeting['endsAt']), 'shownStartsAt' => $meeting['startsAt'], 'shownEndsAt' => $meeting['endsAt']]],
            'place' => ['type' => 'area', 'areaId' => self::AREA],
        ])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="rangeChoice"', '>This event</label>', '>This and following events<span class="visually-hidden">, Nothing left to move</span></label>', '>All events</label>', 'data-testid="meetingRows"'], false);
        $this->assertMatchesRegularExpression('#value="thisAndFollowing"\s+disabled>#', $html);
        $page->assertSee('data-mh-shown-when="range:allEvents" data-testid="saveRange-allEvents">Save 6 events</button>', false)->assertSee('<button type="submit" class="btn btn-primary" data-mh-shown-when="range:thisEvent">Save</button>', false);
        $page->assertDontSee('saveRange-thisAndFollowing', false)->assertDontSee('registered people')->assertDontSee('moved by the same number of days');
        $this->assertSame('allEvents', $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings')[0]['body']['range'] ?? null);
    }

    /**
     * A local start some months ahead on a day of the month, at 18:00 in the organization's zone, in a
     * month of 31 days, so that the 29th is a fifth weekday and the 25th the last such weekday.
     *
     * @param  int  $day  The day of the month.
     */
    private static function dayOfMonth(int $day): CarbonImmutable
    {
        $month = CarbonImmutable::now(self::ZONE)->modify('first day of next month')->setTime(18, 0);
        while ((int) $month->format('t') !== 31) {
            $month = $month->modify('first day of next month');
        }

        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day);
    }

    /**
     * The event as readEvent answers it, its one meeting starting at a local moment.
     *
     * @param  CarbonImmutable  $local  When it starts, in the organization's zone.
     * @param  array<string, mixed>  $managed  The facts that manage it in place of the defaults.
     * @return array<string, mixed>
     */
    private static function startingAt(CarbonImmutable $local, array $managed = []): array
    {
        $starts = $local->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');

        return self::managed($managed, ['meetings' => [['id' => self::MEETING, 'etag' => '"rfdb290a91ce05945ebb714c029ed42ae"', 'startsAt' => $starts, 'endsAt' => $starts, 'day' => $local->format('Y-m-d')]]]);
    }

    /**
     * An event of a run as readEvent answers it, with what each choice would change.
     *
     * @param  array<string, array{0: int, 1: int}>  $ranges  Each choice's events and people.
     * @param  array<string, mixed>  $managed  The facts that manage it in place of the defaults.
     * @return array<string, mixed>
     */
    private static function ofRun(array $ranges, array $managed = []): array
    {
        return self::managed([
            'firstOfRunId' => self::FIRST,
            'runEndsOn' => substr(self::at('+60 days'), 0, 10),
            'ranges' => array_map(static fn (array $count): array => ['events' => $count[0], 'people' => $count[1]], $ranges),
            ...$managed,
        ]);
    }

    /**
     * The words of the options of a select of a repeat form, in order.
     *
     * @param  string  $html  The form.
     * @param  string  $name  The select's name.
     * @return list<string>
     */
    private static function choicesOf(string $html, string $name): array
    {
        preg_match('#<select[^>]* name="'.preg_quote($name, '#').'"[^>]*>(.*?)</select>#s', $html, $select);
        preg_match_all('#<option value="[A-Za-z]+"[^>]*>([^<]+)</option>#', $select[1] ?? '', $found);

        return array_map(static fn (string $words): string => html_entity_decode($words, ENT_QUOTES), $found[1]);
    }

    /**
     * The list of Repeat's choices for an event's day, in order, with the monthly ones given.
     *
     * @param  CarbonImmutable  $local  The event's day.
     * @param  string  ...$monthly  The words of the monthly choices.
     * @return list<string>
     */
    private static function presets(CarbonImmutable $local, string ...$monthly): array
    {
        return array_values([
            'Weekly on '.$local->format('l'),
            'Daily',
            ...($local->isWeekday() ? ['Every weekday (Monday to Friday)'] : []),
            ...$monthly,
            'Annually on '.$local->format('F j'),
            'Custom…',
        ]);
    }

    /**
     * The part of a page from one string to the next after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part starts.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start);

        return substr($html, (int) $start, (int) strpos($html, $to, (int) $start) - (int) $start);
    }
}
