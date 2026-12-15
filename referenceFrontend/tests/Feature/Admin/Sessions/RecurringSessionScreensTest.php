<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The screens of a session that recurs (docs/design.md EVT-15, EVT-8), driven through the pages with the
 * API's answers scripted: Repeat under the times of the session's Edit and of New session, its list of the
 * usual rules and its custom rule, what each sends, what Save calls and in what order, and what is said
 * when the repeat alone is refused; the run's rule drawn disabled; the session's one line of its rule, with
 * All sessions in this run leading to the list kept to the run; and the three plain choices on Cancel
 * and on Edit, the button's count, and what each sends.
 */
final class RecurringSessionScreensTest extends SessionsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    private const string FIRST = 'FirstFirstFirstFirst01';

    public function test_edit_draws_repeat_under_the_times_with_does_not_repeat_first_and_the_usual_choices(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $local = self::dayOfMonth(10);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::startingAt($local));

        $page = $this->get('/admin/sessions/'.self::EVENT);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $own = strtoupper(substr($local->format('D'), 0, 2));
        $page->assertSeeInOrder(['data-testid="dateAndTime"', 'data-testid="areaRows"', 'data-testid="repeatPreset"', '>Repeat</label>', 'data-testid="repeatEnds"', 'name="place[type]"'], false);
        $this->assertSame(['Does not repeat', ...self::presets($local, 'Monthly on the second '.$local->format('l'))], self::choicesOf($html, 'repeat'));
        $this->assertMatchesRegularExpression('#<option value="" selected>Does not repeat</option>#', $html);
        $page->assertSee('name="repeat" data-mh-day-from="startsAt"', false)->assertSee('data-mh-on-day="Weekly on {weekday}"', false)->assertSee('data-mh-alone="Weekly"', false);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', $html);
        $page->assertSee('data-testid="repeatCustom" data-mh-shown-when="repeat:custom" hidden>', false)->assertSee('data-testid="repeatOn" data-mh-shown-when="recurrence[frequency]:weekly">', false);
        $page->assertSee('data-testid="repeatEnds" data-mh-shown-when="repeat:weekly daily weekdays monthlyWeekday monthlyDay monthlyLast yearly custom" hidden>', false);
        $page->assertSeeInOrder(['Repeat every', 'name="recurrence[interval]" value="1"', '<option value="weekly" data-mh-one="week" data-mh-many="weeks" selected>week</option>'], false);
        $this->assertSame(1, preg_match_all('#class="btn-check"[^>]*\bchecked\b[^>]*\bdisabled>#', $html), 'Only the session\'s own day is pressed, and it stays pressed.');
        $this->assertMatchesRegularExpression('#value="'.$own.'" autocomplete="off" data-testid="weekday-'.$own.'" checked disabled>#', $html);
        $this->assertSame(['Monthly on day 10', 'Monthly on the second '.$local->format('l')], self::choicesOf($html, 'monthlyOn'));
        $page->assertSeeInOrder(['Ends', 'Never', 'On', 'After', 'occurrences'])->assertSee('name="ends" value="after" checked', false);
        $page->assertSee('name="recurrence[count]" value="13"', false)->assertSee('data-mh-value-by="repeat"', false);
        $page->assertDontSee('Can&#039;t be changed after it repeats', false)->assertDontSee('Continue');
    }

    public function test_the_monthly_choices_follow_the_events_day_in_its_month(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $last = self::dayOfMonth(25);
        $fifth = self::dayOfMonth(29);
        foreach ([$last, $fifth] as $local) {
            $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::startingAt($local));
        }

        $pages = array_map(fn (): string => (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent(), [1, 2]);

        $this->assertSame(['Does not repeat', ...self::presets($last, 'Monthly on the fourth '.$last->format('l'), 'Monthly on the last '.$last->format('l'))], self::choicesOf($pages[0], 'repeat'), 'The last such weekday is offered as well.');
        $this->assertSame(['Monthly on day 25', 'Monthly on the fourth '.$last->format('l'), 'Monthly on the last '.$last->format('l')], self::choicesOf($pages[0], 'monthlyOn'));
        $this->assertSame(['Does not repeat', ...self::presets($fifth, 'Monthly on day 29', 'Monthly on the last '.$fifth->format('l'))], self::choicesOf($pages[1], 'repeat'), 'A fifth weekday has no number: its day of the month stands in.');
        $this->assertSame(['Monthly on day 29', 'Monthly on the last '.$fifth->format('l')], self::choicesOf($pages[1], 'monthlyOn'));
    }

    /**
     * Each choice of the list, or a custom rule, with each end, as the form sends it and as the
     * recurrence goes to the API, on the session's day of the month given; `{own}` stands for the session's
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
     * @param  int  $dayOfMonth  The session's day of the month.
     * @param  array<string, mixed>  $typed  What the form sends.
     * @param  array<string, mixed>  $sent  The recurrence the API is sent.
     */
    #[DataProvider('choices')]
    public function test_each_choice_is_sent_as_its_recurrence_and_unchanged_times_are_not_sent(int $dayOfMonth, array $typed, array $sent): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $local = self::dayOfMonth($dayOfMonth);
        $own = strtoupper(substr($local->format('D'), 0, 2));
        $until = $local->modify('+150 days')->format('Y-m-d');
        $session = self::startingAt($local);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 201, ['items' => [self::managed()]]);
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

        $this->patch('/admin/sessions/'.self::EVENT, [...self::unchangedEdit($session), ...$fill($typed)])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $this->assertSame(['recurrence' => $expected], $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat')[0]['body'], 'Each choice sends its own rule, and only the chosen end.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'Times as drawn are not sent.');
    }

    public function test_a_custom_last_weekday_is_refused_on_its_choice_for_a_day_that_is_not_it(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $session = self::startingAt(self::dayOfMonth(10));

        $this->patch('/admin/sessions/'.self::EVENT, [...self::unchangedEdit($session), 'repeat' => 'custom', 'recurrence' => ['frequency' => 'monthly', 'interval' => '1', 'count' => '12'], 'monthlyOn' => 'last', 'ends' => 'after'])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $this->assertSame(['monthlyOn' => 'This session is not on the last such weekday of its month. Choose another day of the month.'], session('admin.refusal')['fields']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat'));
    }

    public function test_a_repeat_added_to_a_published_event_moves_nothing_asks_no_reason_and_says_how_many_or_that_it_now_repeats(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $session = self::startingAt(self::dayOfMonth(10), ['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 201, ['items' => [self::managed(), self::managed(), self::managed()]]);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 201, ['items' => [self::managed(), self::managed()]]);

        $this->patch('/admin/sessions/'.self::EVENT, [...self::unchangedEdit($session), 'repeat' => 'weekly', 'recurrence' => ['count' => '4'], 'ends' => 'after'])
            ->assertSessionHas('admin.done', 'Session saved');
        $this->patch('/admin/sessions/'.self::EVENT, [...self::unchangedEdit($session), 'idempotencyKey' => str_repeat('b', 32), 'repeat' => 'daily', 'ends' => 'never'])
            ->assertSessionHas('admin.done', 'Session saved');
        $this->patch('/admin/sessions/'.self::EVENT, self::unchangedEdit($session))->assertSessionHas('admin.done', 'Nothing changed');

        $this->assertSame([self::KEY, str_repeat('b', 32)], array_map(static fn (array $call): mixed => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat')));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'Nothing moves, so nobody is told.');
        $this->get('/admin/sessions/'.self::EVENT.'/repeats/new')->assertNotFound();
    }

    public function test_times_moved_with_a_repeat_are_saved_first_then_repeated_from_the_new_start(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $local = self::dayOfMonth(10);
        $session = self::startingAt($local);
        $later = $local->modify('+1 day');
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 201, ['items' => [self::managed(), self::managed()]]);
        $sent = self::unchangedEdit($session);
        $sent['startsAt'] = $later->format('Y-m-d\TH:i');

        $this->patch('/admin/sessions/'.self::EVENT, [...$sent, 'repeat' => 'weekly', 'recurrence' => ['count' => '3'], 'ends' => 'after'])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT)->assertSessionHas('admin.done', 'Session saved');

        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT));
        $this->assertSame([strtoupper(substr($later->format('D'), 0, 2))], $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat')[0]['body']['recurrence']['byDay'] ?? null, 'The rule is worked out from the start as typed.');
    }

    public function test_a_refused_move_saves_nothing_and_the_form_comes_back_as_sent(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $local = self::dayOfMonth(10);
        $session = self::startingAt($local);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['startsAt' => 'A session starts before it ends.']));
        $sent = self::unchangedEdit($session);
        $sent['startsAt'] = $local->modify('+1 day')->format('Y-m-d\TH:i');

        $this->patch('/admin/sessions/'.self::EVENT, [...$sent, 'repeat' => 'daily', 'ends' => 'after', 'recurrence' => ['count' => '5']])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat'), 'Nothing is repeated where the times were refused.');
        $page->assertSee('data-testid="refusal"', false)->assertSee('A session starts before it ends.')->assertDontSee('data-testid="othersSaved"', false);
        $page->assertSee('value="'.$sent['startsAt'].'"', false)->assertSee('name="recurrence[count]" value="5"', false);
        $this->assertMatchesRegularExpression('#<option value="daily"[^>]*selected[^>]*>Daily</option>#', (string) $page->getContent());
    }

    public function test_a_repeat_refused_after_the_times_were_saved_says_so_draws_the_times_as_saved_and_its_save_sends_the_repeat_alone(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $local = self::dayOfMonth(10);
        $session = self::startingAt($local);
        $saved = [...$session, 'etag' => '"r00000000000000000000000000000001"'];
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $saved);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $saved);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 409, self::refused('sessionCanceled', 'You can\'t repeat a canceled session.'));
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 201, ['items' => [self::managed()]]);
        $sent = self::unchangedEdit($session);
        $moved = $local->modify('+1 day')->format('Y-m-d\TH:i');
        $sent['startsAt'] = $moved;

        $this->patch('/admin/sessions/'.self::EVENT, [...$sent, 'repeat' => 'weekly', 'ends' => 'after', 'recurrence' => ['count' => '4']])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $html = (string) $page->getContent();
        $this->patch('/admin/sessions/'.self::EVENT, [...self::unchangedEdit($saved), 'repeat' => 'weekly', 'ends' => 'after', 'recurrence' => ['count' => '4']])
            ->assertSessionHas('admin.done', 'Session saved');

        $page->assertSee('data-testid="othersSaved">The other changes were saved.</div>', false);
        $this->assertMatchesRegularExpression('#id="eventFacts-repeat" name="repeat".*?</select>\s*<div class="invalid-feedback" id="eventFacts-repeat-error">You can&\#039;t repeat a canceled session.</div>#s', $html, 'The refusal is drawn on Repeat.');
        $page->assertSee('value="'.self::typed($session['startsAt']).'"', false)->assertDontSee('value="'.$moved.'"', false);
        $page->assertSee('name="etag" value="'.e($saved['etag']).'"', false)->assertSee('name="recurrence[count]" value="4"', false);
        $this->assertMatchesRegularExpression('#<option value="weekly"[^>]*selected[^>]*>Weekly on #', $html, 'The rule is kept as sent.');
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'The next Save sends the repeat alone.');
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat'));
    }

    public function test_a_refusal_is_drawn_on_its_field_or_under_repeat_where_its_field_is_not_drawn(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $session = self::startingAt(self::dayOfMonth(10));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['recurrence.count' => 'A repeat makes at most 366 sessions.']));
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['recurrence.byDay' => 'The days include the session\'s own day.']));

        $this->patch('/admin/sessions/'.self::EVENT, [...self::unchangedEdit($session), 'repeat' => 'custom', 'recurrence' => ['frequency' => 'daily', 'interval' => '1', 'count' => '400'], 'ends' => 'after'])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $count = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $this->patch('/admin/sessions/'.self::EVENT, [...self::unchangedEdit($session), 'repeat' => 'weekdays', 'recurrence' => ['count' => '13'], 'ends' => 'after']);
        $preset = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();

        $count->assertSee('data-testid="refusal"', false);
        $this->assertMatchesRegularExpression('#class="form-control w-auto is-invalid" name="recurrence\[count\]" value="400"[^>]*>\s*<span>occurrences</span>\s*</div>\s*<div class="invalid-feedback d-block">A repeat makes at most 366 sessions.</div>#', (string) $count->getContent());
        $this->assertMatchesRegularExpression('#<option value="custom"[^>]*selected[^>]*>#', (string) $count->getContent());
        $count->assertSee('<option value="daily" data-mh-one="day" data-mh-many="days" selected>day</option>', false);
        $this->assertMatchesRegularExpression('#class="form-select is-invalid" id="eventFacts-repeat" name="repeat".*?</select>\s*<div class="invalid-feedback" id="eventFacts-repeat-error">The days include the session&\#039;s own day.</div>#s', $preset);
    }

    public function test_new_event_draws_repeat_under_its_times_and_one_save_creates_the_event_then_its_repeats(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();
        $local = self::dayOfMonth(10);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 201, ['items' => [self::managed(), self::managed(), self::managed()]]);

        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();
        $html = (string) $page->getContent();
        $this->post('/admin/sessions', [...self::newEvent($local), 'repeat' => 'monthlyWeekday', 'ends' => 'after', 'recurrence' => ['count' => '4']])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT)->assertSessionMissing('admin.done');

        $page->assertSeeInOrder(['<legend class="form-label visually-hidden">Date and time</legend>', '>Starts</label>', '>Ends</label>', '>Repeat</label>', 'data-testid="repeatEnds"', '</fieldset>'], false);
        $this->assertSame(['Does not repeat', 'Weekly', 'Daily', 'Every weekday (Monday to Friday)', 'Monthly', 'Annually', 'Custom…'], self::choicesOf($html, 'repeat'), 'With no day, the choices say how often alone.');
        $this->assertSame(['Monthly'], self::choicesOf($html, 'monthlyOn'));
        $this->assertMatchesRegularExpression('#data-mh-on-day="Monthly on the \{place\} \{weekday\}"\s+data-mh-fits="numbered" data-mh-instead="monthlyDay"#', $html);
        $this->assertMatchesRegularExpression('/name="repeatIdempotencyKey" value="[0-9a-f]{32}"/', $html);
        $this->assertDoesNotMatchRegularExpression('#data-testid="weekday-[A-Z]{2}" checked disabled#', $html, 'With no day, no weekday is fixed.');
        $page->assertDontSee('More dates, and repeats');
        $this->assertSame(['recurrence' => ['frequency' => 'monthly', 'interval' => 1, 'byDay' => ['2'.strtoupper(substr($local->format('D'), 0, 2))], 'count' => 4]], $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat')[0]['body']);
        $this->assertSame(str_repeat('c', 32), $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat')[0]['headers']['Idempotency-Key'] ?? null, 'The repeat goes with a key of its own.');
        $this->assertSame(self::KEY, $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions')[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertArrayNotHasKey('repeat', (array) $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions')[0]['body']);
    }

    public function test_a_rule_with_no_start_is_refused_on_repeat_and_nothing_is_created(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();
        $typed = self::newEvent(self::dayOfMonth(10));
        $typed['startsAt'] = '';

        $this->post('/admin/sessions', [...$typed, 'repeat' => 'daily', 'ends' => 'never'])->assertRedirect('http://localhost/admin/sessions/new?program='.self::EVENT_PROGRAM);
        $page = $this->get('/admin/sessions/new?program='.self::EVENT_PROGRAM)->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions'));
        $this->assertMatchesRegularExpression('#id="session-repeat" name="repeat".*?</select>\s*<div class="invalid-feedback" id="session-repeat-error">You can&\#039;t repeat a session that has no start time.</div>#s', (string) $page->getContent());
    }

    public function test_a_new_events_refused_repeat_opens_its_page_with_the_rule_as_sent_and_the_repeats_own_key(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $local = self::dayOfMonth(10);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::startingAt($local));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::startingAt($local));
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 503, self::refused('unavailable', 'The system is busy. Try again in a minute.'));
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 201, ['items' => [self::startingAt($local)]]);

        $this->post('/admin/sessions', [...self::newEvent($local), 'repeat' => 'weekly', 'ends' => 'after', 'recurrence' => ['count' => '6']])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $this->patch('/admin/sessions/'.self::EVENT, self::editAsDrawn((string) $page->getContent()))->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $repeats = $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat');
        $this->assertCount(2, $repeats, 'The second press, from its page, sends the repeat alone.');
        $this->assertSame($repeats[0]['body'], $repeats[1]['body']);
        $this->assertSame([str_repeat('c', 32), str_repeat('c', 32)], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $repeats), 'It goes with the key the refused repeat was sent with.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions'), 'The session is not made again.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT));

        $page->assertSee('data-testid="savedNotice">The session was created. It does not repeat yet.</div>', false)->assertSee('The system is busy. Try again in a minute.');
        $page->assertSee('name="idempotencyKey" value="'.str_repeat('c', 32).'"', false)->assertSee('name="recurrence[count]" value="6"', false);
        $this->assertMatchesRegularExpression('#<option value="weekly"[^>]*selected[^>]*>Weekly on '.$local->format('l').'</option>#', (string) $page->getContent());
        $page->assertSee('value="'.$local->format('Y-m-d\TH:i').'"', false);
    }

    public function test_the_events_page_says_its_rule_in_one_line_and_leads_to_all_events_in_its_series(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $ends = substr(self::at('+60 days'), 0, 10);
        $rule = ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['TU', 'TH'], 'byMonthDay' => [], 'count' => 10, 'until' => null];
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['runEndsOn' => $ends, 'firstOfRunId' => self::FIRST, 'recurrence' => $rule]));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['runEndsOn' => null, 'firstOfRunId' => null, 'recurrence' => [...$rule, 'count' => null]]));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());

        $counted = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $endless = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $none = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $counted->assertSee('<span data-testid="runRule">Repeats weekly on Tuesday, Thursday, 10 times</span> ·', false);
        $counted->assertSee('href="http://localhost/admin/sessions?firstOfRunId='.self::FIRST.'" data-testid="runEvents">All sessions in this run</a>', false);
        $counted->assertDontSee('Its run')->assertDontSee('The run ends on')->assertDontSee('The first of the run');
        $endless->assertSee('<span data-testid="runRule">Repeats weekly on Tuesday, Thursday</span>', false)->assertSee('href="http://localhost/admin/sessions?firstOfRunId='.self::EVENT.'"', false);
        $none->assertDontSee('data-testid="run"', false)->assertDontSee('All sessions in this run');
    }

    public function test_one_runs_list_asks_the_list_for_the_run_says_one_run_with_its_remove_and_an_event_opened_from_it_steps_through_it(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsProgramView, PermissionKey::EventsProgramMineView, PermissionKey::AccessAreaView);
        $this->api->fallback('GET', '/api/v1/categories', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $row = self::managed(['firstOfRunId' => self::FIRST], ['title' => 'The third night']);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([$row]));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $row);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => self::FIRST, 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'The first night'], 'next' => null,
            'place' => 2, 'totalSize' => 2, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $from = '/admin/sessions?firstOfRunId='.self::FIRST;

        $page = $this->get($from)->assertOk();
        $steps = (string) $this->get('/admin/sessions/'.self::EVENT.'?from='.rawurlencode($from))->assertOk()->getContent();

        $this->assertSame(self::FIRST, $this->api->callsTo('GET', '/api/v1/sessions')[0]['query']['firstOfRunId'] ?? null);
        $page->assertSee('The third night')->assertSee('data-testid="oneRun"><span class="badge bg-secondary-lt">One run</span>', false);
        $page->assertSee('href="http://localhost/admin/sessions" data-mh-target="listElsewhere listBar listResults" data-testid="removeRun">Remove filter</a>', false);
        $page->assertSee('name="firstOfRunId" value="'.self::FIRST.'"', false)->assertDontSee('>One run</option>', false);
        $this->assertSame(self::FIRST, $this->api->callsTo('GET', '/api/v1/sessions/'.self::EVENT.'/neighbors')[0]['query']['firstOfRunId'] ?? null);
        $this->assertStringContainsString('Previous result: The first night', $steps);
    }

    public function test_cancel_of_an_event_of_a_run_offers_three_plain_choices_and_the_button_carries_the_count(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::ofRun(['thisSession' => [1, 1], 'thisAndFollowing' => [3, 4], 'allSessions' => [0, 0]]));
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/cancel', 200, self::managed(['state' => 'canceled']));
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/cancel', 200, self::managed(['state' => 'canceled']));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $this->post('/admin/sessions/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'reason' => 'The shop is closed.', 'range' => 'thisAndFollowing'])
            ->assertSessionMissing('admin.done');
        $this->post('/admin/sessions/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('b', 32), 'reason' => 'Ill.', 'range' => 'thisSession'])
            ->assertSessionMissing('admin.done');

        $box = self::between((string) $page->getContent(), 'data-testid="cancelBox"', '</details>');
        preg_match_all('#<label class="form-check-label" for="[^"]+">([^<]+)#', $box, $choices);
        $this->assertSame(['This session', 'This and following sessions', 'All sessions'], $choices[1]);
        $this->assertMatchesRegularExpression('#name="range" value="thisSession" checked\s*>#', $box);
        $this->assertMatchesRegularExpression('#data-testid="range-allSessions" title="Nothing left to cancel">\s*<input[^>]*value="allSessions"\s+disabled>\s*<label[^>]*>All sessions<span class="visually-hidden">, Nothing left to cancel</span>#', $box);
        $this->assertStringContainsString('<p data-testid="cancelPeople-thisSession" data-mh-shown-when="range:thisSession">1 registered person will be told and refunded.</p>', $box);
        $this->assertStringContainsString('<p data-testid="cancelPeople-thisAndFollowing" data-mh-shown-when="range:thisAndFollowing" hidden>4 registered people will be told and refunded.</p>', $box);
        $this->assertStringNotContainsString('cancelPeople-allSessions', $box);
        $this->assertStringContainsString('data-testid="cancelRange-thisAndFollowing" data-mh-shown-when="range:thisAndFollowing" hidden>Cancel 3 sessions</button>', $box);
        $this->assertStringNotContainsString('cancelRange-allSessions', $box, 'A choice that would cancel nothing has no button.');
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger" data-mh-shown-when="range:thisSession">Cancel session</button>', $box);
        $this->assertStringNotContainsString('It frees its area.', $box);
        $sent = array_column($this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/cancel'), 'body');
        $this->assertSame([['reason' => 'The shop is closed.', 'range' => 'thisAndFollowing'], ['reason' => 'Ill.', 'range' => 'thisSession']], $sent);
    }

    public function test_a_refusal_of_a_range_opens_the_box_again_with_the_servers_words_and_the_choice_kept(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::ofRun(['thisSession' => [1, 0], 'thisAndFollowing' => [2, 0], 'allSessions' => [5, 2]]));
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/cancel', 400, self::refused('invalidArgument', 'Some of what was entered needs another look.', ['range' => 'You can\'t cancel more than 400 sessions at once.']));

        $this->post('/admin/sessions/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'reason' => 'Closed.', 'range' => 'allSessions'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();

        $box = self::between($page, 'data-testid="cancelBox"', '</details>');
        $this->assertStringContainsString('You can&#039;t cancel more than 400 sessions at once.', $box);
        $this->assertMatchesRegularExpression('#name="range" value="allSessions"\s+checked\s*>#', $box);
        $this->assertStringContainsString('Cancel 5 sessions</button>', $box);
    }

    public function test_cancel_of_an_event_of_no_run_asks_no_choice(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['ranges' => ['thisSession' => ['sessions' => 1, 'people' => 2], 'thisAndFollowing' => null, 'allSessions' => null]]));

        $box = self::between((string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent(), 'data-testid="cancelBox"', '</details>');

        $this->assertStringNotContainsString('name="range"', $box);
        $this->assertStringContainsString('<p>It frees its area.', $box);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">Cancel session</button>', $box);
    }

    public function test_edit_of_an_event_of_a_run_moves_its_times_by_the_same_choice_sends_the_range_and_draws_its_rule_disabled(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $session = self::ofRun(['thisSession' => [1, 2], 'thisAndFollowing' => [0, 0], 'allSessions' => [6, 9]], ['recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['TU', 'TH'], 'byMonthDay' => [], 'count' => 10, 'until' => null]]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);

        $moved = self::unchangedEdit($session);
        $moved['startsAt'] = self::typed(self::at('+3 days'));

        $page = $this->get('/admin/sessions/'.self::EVENT);
        $this->patch('/admin/sessions/'.self::EVENT, [...$moved, 'range' => 'allSessions'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT)->assertSessionHas('admin.done', 'Session saved');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="rangeChoice"', '>This session</label>', '>This and following sessions<span class="visually-hidden">, Nothing left to change</span></label>', '>All sessions</label>', 'data-testid="dateAndTime"'], false);
        $this->assertMatchesRegularExpression('#value="thisAndFollowing"\s+disabled>#', $html);
        $page->assertSee('data-testid="saveRange-allSessions" data-mh-shown-when="range:allSessions" hidden>Save 6 sessions</button>', false)->assertSee('<button type="submit" class="btn btn-primary btn-sm" form="eventForm" id="eventHeadSave" data-mh-record-save data-testid="save" data-mh-shown-when="range:thisSession">Save</button>', false);
        $this->assertSame([['startsAt' => substr(self::at('+3 days'), 0, 16).':00Z', 'range' => 'allSessions']], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'), 'Facts as drawn are not sent.');
        $this->assertStringNotContainsString('registered people', InPlace::part($html, 'eventDetails'), 'The form says nothing of who is told: Cancel does.');
        $page->assertDontSee('saveRange-thisAndFollowing', false)->assertDontSee('moved by the same number of days');
        $page->assertSeeInOrder(['data-testid="areaRows"', '>Repeat</label>', '<select class="form-select" id="eventFacts-repeat" disabled', '<option selected>Weekly on Tuesday, Thursday</option>', 'data-testid="repeatEndsShown">Ends after 10 occurrences</div>', 'Can&#039;t be changed after it repeats'], false);
        $page->assertDontSee('name="repeat"', false)->assertDontSee('data-testid="repeatEnds"', false);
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
     * The session as readSession answers it, starting at a local moment.
     *
     * @param  CarbonImmutable  $local  When it starts, in the organization's zone.
     * @param  array<string, mixed>  $managed  The facts that manage it in place of the defaults.
     * @return array<string, mixed>
     */
    private static function startingAt(CarbonImmutable $local, array $managed = []): array
    {
        $starts = $local->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');

        return self::managed($managed, ['startsAt' => $starts, 'endsAt' => $local->modify('+2 hours')->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'), 'startsOn' => $local->format('Y-m-d')]);
    }

    /**
     * A session of a run as readSession answers it, with what each choice would change.
     *
     * @param  array<string, array{0: int, 1: int}>  $ranges  Each choice's sessions and people.
     * @param  array<string, mixed>  $managed  The facts that manage it in place of the defaults.
     * @return array<string, mixed>
     */
    private static function ofRun(array $ranges, array $managed = []): array
    {
        return self::managed([
            'firstOfRunId' => self::FIRST,
            'runEndsOn' => substr(self::at('+60 days'), 0, 10),
            'ranges' => array_map(static fn (array $count): array => ['sessions' => $count[0], 'people' => $count[1]], $ranges),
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
        preg_match_all('#<option value="[A-Za-z]*"([^>]*)>([^<]+)</option>#', $select[1] ?? '', $found, PREG_SET_ORDER);
        $shown = array_filter($found, static fn (array $option): bool => preg_match('/\shidden(\s|$)/', $option[1]) !== 1);

        return array_values(array_map(static fn (array $option): string => html_entity_decode($option[2], ENT_QUOTES), $shown));
    }

    /**
     * What the form that makes a session sends for a session in an area, starting at a local moment.
     *
     * @param  CarbonImmutable  $local  When it starts, in the organization's zone.
     * @return array<string, mixed>
     */
    private static function newEvent(CarbonImmutable $local): array
    {
        return [
            'idempotencyKey' => self::KEY,
            'repeatIdempotencyKey' => str_repeat('c', 32),
            'programId' => self::EVENT_PROGRAM,
            'place' => ['type' => 'area', 'areaId' => self::AREA],
            'startsAt' => $local->format('Y-m-d\TH:i'),
        ];
    }

    /**
     * The list of Repeat's choices for a session's day, in order, with the monthly ones given.
     *
     * @param  CarbonImmutable  $local  The session's day.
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
