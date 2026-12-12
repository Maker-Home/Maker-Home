<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Log\LogList;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Kit\NoPermission;

/**
 * The stored log's screen (docs/design.md LOG-4, SEC-59) through the whole frontend, the API answering
 * as the contract describes listLogEntries, which asks for a recent reauthentication. The lines are drawn
 * under the list's bar, from what the list declares: When, Level, Request id and Done by shown from the
 * start and the line's id under Add filter, each day sent as the moment it begins, each link into the
 * log drawing its pill, a mended address and a refusal above the lines.
 */
final class LogScreenTest extends SystemScreenTestCase
{
    public function test_each_line_shows_its_level_message_context_and_request(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/logEntries', 200, ['items' => [self::line()], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/log')->assertOk();

        $response->assertSee('<span class="badge bg-warning-lt">Warning</span>', false)->assertSee('A delivery was retried &lt;b&gt;later&lt;/b&gt;', false);
        $response->assertSee('<summary class="link-primary">2 details</summary>', false);
        $response->assertSeeInOrder(['<details data-testid="logContext">', '"subscriptionId": "Sub00000000000000000000001"', '"attempt": 2', '</details>'], false);
        $response->assertSee('href="http://localhost/admin/log?requestId=Request0000000000000000001"', false);
        $response->assertSee('href="http://localhost/admin/audit?requestId=Request0000000000000000001"', false);
        $response->assertSee('href="http://localhost/admin/log?id=Line000000000000000000001"', false);
        // The link's name holds the moment it shows, so a person who reads it can say it (WCAG 2.5.3).
        $response->assertDontSee('aria-label="This line alone"', false)->assertSee('<span class="visually-hidden">, this line alone</span>', false);
        self::assertNothingInline($response);
    }

    public function test_the_log_registers_its_lists_declaration(): void
    {
        $this->assertEquals(LogList::declaration(), app(ListRegistry::class)->named(LogList::ROUTE, LogList::OPERATION));
    }

    public function test_when_level_request_and_person_are_on_the_bar_from_the_start_and_the_line_id_under_add_filter(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/logEntries', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/log')->assertOk()->getContent();

        $this->assertSame([['returnTotalSize' => 'true']], array_map(self::queryOf(...), $this->sent('GET', '/api/v1/logEntries')), 'Nothing narrows the list that its address does not say.');
        $form = self::between($html, '<form method="get" action="http://localhost/admin/log"', '</form>');
        $at = 0;
        foreach (['from' => 'When', 'level' => 'Level', 'requestId' => 'Request id', 'personId' => 'Done by'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown, not set.');
            $this->assertGreaterThan($at, (int) strpos($form, 'pill-'.$field), 'In the order the list declares.');
            $at = (int) strpos($form, 'pill-'.$field);
        }
        foreach (['debug' => 'Debug', 'info' => 'Info', 'warning' => 'Warning', 'error' => 'Error'] as $value => $words) {
            $this->assertMatchesRegularExpression('#name="level" value="'.$value.'"\s*>\s*<span>'.$words.' and above</span>#', $form);
        }
        $this->assertStringContainsString('<label class="form-label" for="bar-to">Before</label>', $form);
        $this->assertStringContainsString('data-testid="more-id" data-mh-add="id" data-label="Line id"', self::between($form, 'data-testid="addFilter"', '</details>'));
        foreach (['data-testid="views"', 'data-testid="listSearch"', 'data-testid="clearAll"', 'logSearch', 'logTimes', 'own time zone', 'Show all lines'] as $none) {
            $this->assertStringNotContainsString($none, $html, 'No views, no search, nothing to clear, and nothing of the old search.');
        }
        $this->assertStringContainsString('No lines found.', $html);
    }

    public function test_the_filters_are_sent_by_apply_each_day_as_the_moment_it_begins_in_the_organizations_zone(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->organizationIn('America/New_York');
        $this->respond('GET', '/api/v1/logEntries', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => 'more']);

        $html = (string) $this->get('/admin/log?from=2001-01-01&to=2001-02-01&level=error&personId='.self::PERSON_ID.'&id=Line000000000000000000001')->assertOk()->getContent();

        $this->assertSame(['from' => '2001-01-01T05:00:00Z', 'to' => '2001-02-01T05:00:00Z', 'personId' => self::PERSON_ID, 'id' => 'Line000000000000000000001', 'level' => 'error', 'returnTotalSize' => 'true'], self::queryOf($this->sent('GET', '/api/v1/logEntries')[0]));
        $this->assertStringContainsString('>When: Jan 1, 2001 – Jan 31, 2001<', $html);
        $this->assertStringContainsString('>Level: Error and above<', $html);
        $this->assertStringContainsString('>Done by: '.self::PERSON_ID.'<', $html);
        $this->assertMatchesRegularExpression('#data-testid="pill-id".*?<summary class="btn mh-btn--soft mh-pill mh-pill--set"\s+aria-current="true"\s*>Line id: Line000000000000000000001<#s', $html, 'A filter added under Add filter is drawn as its pill.');
        $this->assertStringContainsString('href="http://localhost/admin/log?from=2001-01-01&amp;to=2001-02-01&amp;level=error&amp;personId='.self::PERSON_ID.'&amp;id=Line000000000000000000001&amp;cursor=more"', $html, 'The next page keeps the filters.');
        $this->assertStringContainsString('href="http://localhost/admin/log" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html);
    }

    public function test_each_link_into_the_log_opens_it_with_its_filter_drawn_as_a_pill(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView, PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/logEntries', 200, ['items' => [self::line()], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/jobQueueItems', 200, ['items' => [[
            'id' => 'Task000000000000001',
            'etag' => '"r8c4b66faf3727d290d568cb6ec35c0bb"', 'type' => 'hook.deliver', 'state' => 'failed', 'attempts' => 3, 'nextAttemptAt' => null,
            'lastError' => 'The address answered 500.', 'requestId' => 'Request0000000000000000001', 'createdAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
        ]], 'previousCursor' => null, 'nextCursor' => null]);

        $log = (string) $this->get('/admin/log')->assertOk()->getContent();
        $taskList = (string) $this->get('/admin/jobs/queue')->assertOk()->getContent();
        $line = (string) $this->get('/admin/log?id=Line000000000000000000001')->assertOk()->getContent();
        $request = (string) $this->get('/admin/log?requestId=Request0000000000000000001')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/admin/log?id=Line000000000000000000001"', $log, 'A line\'s time.');
        $this->assertStringContainsString('href="http://localhost/admin/log?requestId=Request0000000000000000001"', $log, 'A line\'s request.');
        $this->assertStringContainsString('href="http://localhost/admin/log?requestId=Request0000000000000000001">See the log</a>', $taskList, 'The background task\'s See the log.');
        $this->assertStringContainsString('href="http://localhost/admin/audit?requestId=Request0000000000000000001">In the audit trail</a>', $log);
        $this->assertStringContainsString('>Line id: Line000000000000000000001<', $line);
        $this->assertStringContainsString('>Request id: Request0000000000000000001<', $request);
        $this->assertSame([['returnTotalSize' => 'true'], ['id' => 'Line000000000000000000001', 'returnTotalSize' => 'true'], ['requestId' => 'Request0000000000000000001', 'returnTotalSize' => 'true']], array_map(self::queryOf(...), $this->sent('GET', '/api/v1/logEntries')));
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->organizationIn();

        $this->get('/admin/log?from=2030-01-01T08:00&level=everything&requestId=&bogus=1')->assertStatus(303)->assertRedirect('http://localhost/admin/log');
        $this->get('/admin/log?level=error&to=yesterday')->assertStatus(303)->assertRedirect('http://localhost/admin/log?level=error');

        $this->assertSame([], $this->sent('GET', '/api/v1/logEntries'), 'The list is asked only at the address as mended.');
    }

    public function test_a_refusal_of_the_log_is_shown_above_the_lines_under_the_bar(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/logEntries', 400, 'invalidArgument', 'Check the search.', ['requestId' => 'This is not a request id.']);

        $html = (string) $this->get('/admin/log?requestId=Request0000000000000000001')->assertStatus(400)->getContent();

        $this->assertLessThan(strpos($html, 'Check the search.'), strpos($html, 'data-testid="listBar"'), 'The bar stays above, to change the filter.');
        $this->assertLessThan(strpos($html, 'Check the search.'), strpos($html, 'data-testid="logEntries"'));
        $this->assertStringNotContainsString('data-testid="noLines"', $html);
        $this->assertStringNotContainsString('is-invalid', $html, 'No field of the old search is marked.');
    }

    public function test_one_line_is_asked_for_by_its_own_id(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/logEntries', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $this->get('/admin/log?id=LineLineLineLineLine01')->assertOk();

        $this->assertSame(['id' => 'LineLineLineLineLine01', 'returnTotalSize' => 'true'], self::queryOf($this->sent('GET', '/api/v1/logEntries')[0]));
    }

    public function test_reading_without_a_recent_reauthentication_draws_the_dialog_and_opens_the_same_search_again_once_it_is_given(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->organizationIn();
        $this->reauthenticationNeededFor('GET', '/api/v1/logEntries');

        $this->get('/admin/log?level=error')->assertStatus(403)->assertSee('data-testid="confirmDialog"', false);

        $asked = self::bodyOf($this->sent('POST', '/api/v1/frontendReauthentications')[0]);
        $this->assertSame('listLogEntries', $asked['operationId']);
        $this->assertSame([], $asked['pathParameters']);

        $this->comeBackFromTheReauthenticationPage()->assertRedirect('http://localhost/admin/log?level=error');
        $this->assertEmpty(session(Reauthentications::SESSION_KEY));
        $this->assertCount(1, $this->sent('GET', '/api/v1/logEntries'), 'The page is opened again by the browser, not by the return.');
    }

    public function test_a_page_whose_reauthentication_cannot_be_begun_for_want_of_a_sign_in_ends_it_keeps_the_page_with_its_query_and_opens_it_again_after(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/logEntries', 403, 'reauthenticationNeeded', 'Please prove it is you again before doing this.');
        $this->refuse('POST', '/api/v1/frontendReauthentications', 401, 'signInNeeded', 'Sign in again to carry on.');
        $this->respond('POST', '/api/v1/frontendSignIns/signOuts', 204);
        $this->respond('DELETE', '/api/v1/people/'.self::PERSON_ID.'/signInSessions/Session000000000000000001', 204);

        $refused = $this->get('/admin/log?level=error');

        $refused->assertStatus(303);
        $this->assertSame('/signIn?returnTo=%2Fconfirm%2Fagain', $refused->headers->get('Location'));
        $this->assertCount(1, $this->sent('POST', '/api/v1/frontendSignIns/signOuts'), 'The frontend\'s sign-in was ended.');
        $this->assertSame(['GET', '/admin/log', ['level' => 'error']], [session(Reauthentications::AFTER_SIGN_IN_KEY.'.method'), session(Reauthentications::AFTER_SIGN_IN_KEY.'.path'), session(Reauthentications::AFTER_SIGN_IN_KEY.'.input')]);

        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->get('/confirm/again')->assertRedirect('/admin/log?level=error');
        $this->assertNull(session(Reauthentications::AFTER_SIGN_IN_KEY));
    }

    public function test_a_person_the_api_refuses_sees_its_words_and_no_menu_entry(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditEntryView);
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/logEntries', 403, 'permissionMissing', 'You may not search the log.');

        $response = $this->get('/admin/log')->assertForbidden();

        $response->assertSee('You may not search the log.')->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">System log</span>', false);
    }

    public function test_the_menu_offers_the_log_to_a_person_who_may_search_it(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->homeWithNoTaskLists();
        $this->get('/admin')->assertOk()->assertSee('<span class="nav-link-title">System log</span>', false);
    }

    /**
     * A line of the log as the API answers it.
     *
     * @return array<string, mixed>
     */
    private static function line(): array
    {
        return [
            'id' => 'Line000000000000000000001',
            'etag' => '"rb4aaec88fe9aefac1fed8be35907f747"',
            'at' => gmdate('Y-m-d\TH:i:s\Z', time() - 30),
            'level' => 'warning',
            'message' => 'A delivery was retried <b>later</b>',
            'requestId' => 'Request0000000000000000001',
            'context' => ['subscriptionId' => 'Sub00000000000000000000001', 'attempt' => 2],
            'fingerprint' => null,
        ];
    }

    /**
     * The part of a page from one text to the next text after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part begins.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
