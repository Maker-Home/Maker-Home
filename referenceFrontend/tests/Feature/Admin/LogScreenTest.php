<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;

/**
 * The stored log's screen (docs/design.md LOG-4, SEC-59) through the whole frontend, the API answering
 * as the contract describes listLogEntries, which asks for a recent reauthentication.
 */
final class LogScreenTest extends SystemScreenTestCase
{
    public function test_each_line_shows_its_level_message_context_and_request(): void
    {
        $this->signInHolding(PermissionKey::SystemLogView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/logEntries', 200, ['items' => [[
            'id' => 'Line000000000000000000001',
            'at' => gmdate('Y-m-d\TH:i:s\Z', time() - 30),
            'level' => 'warning',
            'message' => 'A delivery was retried <b>later</b>',
            'requestId' => 'Request0000000000000000001',
            'context' => ['subscriptionId' => 'Sub00000000000000000000001', 'attempt' => 2],
        ]], 'nextCursor' => null]);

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

    public function test_one_line_is_opened_by_its_own_id(): void
    {
        $this->signInHolding(PermissionKey::SystemLogView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/logEntries', 200, ['items' => [], 'nextCursor' => null]);

        $this->get('/admin/log?id=Line000000000000000000001')->assertOk()->assertSee('name="id" value="Line000000000000000000001"', false);

        $this->assertSame(['id' => 'Line000000000000000000001'], self::queryOf($this->sent('GET', '/api/v1/logEntries')[0]));
    }

    public function test_the_search_sends_its_filters(): void
    {
        $this->signInHolding(PermissionKey::SystemLogView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/logEntries', 200, ['items' => [], 'nextCursor' => 'more']);

        $response = $this->get('/admin/log?level=error&personId='.self::PERSON_ID.'&requestId=Request0000000000000000001')->assertOk();

        $this->assertSame(['requestId' => 'Request0000000000000000001', 'personId' => self::PERSON_ID, 'level' => 'error'], self::queryOf($this->sent('GET', '/api/v1/logEntries')[0]));
        $response->assertSee('cursor=more', false)->assertSee('id="log-level-4" name="level" value="error" checked', false);
    }

    public function test_one_line_is_asked_for_by_its_own_id(): void
    {
        $this->signInHolding(PermissionKey::SystemLogView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/logEntries', 200, ['items' => [], 'nextCursor' => null]);

        $this->get('/admin/log?id=LineLineLineLineLine01')->assertOk();

        $this->assertSame(['id' => 'LineLineLineLineLine01'], self::queryOf($this->sent('GET', '/api/v1/logEntries')[0]));
    }

    public function test_an_empty_log_says_so_and_a_search_that_finds_nothing_leads_back_to_every_line(): void
    {
        $this->signInHolding(PermissionKey::SystemLogView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/logEntries', 200, ['items' => [], 'nextCursor' => null]);

        $this->get('/admin/log')->assertOk()->assertSee('No lines found.')->assertDontSee('Show all lines')->assertDontSee('name="id"', false);
        $this->get('/admin/log?level=error')->assertOk()->assertSee('No lines found.')
            ->assertSee('<a class="btn btn-outline-secondary" href="http://localhost/admin/log">Show all lines</a>', false);
    }

    public function test_reading_without_a_recent_reauthentication_draws_the_dialog_and_opens_the_same_search_again_once_it_is_given(): void
    {
        $this->signInHolding(PermissionKey::SystemLogView);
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
        $this->signInHolding(PermissionKey::SystemLogView);
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/logEntries', 403, 'reauthenticationNeeded', 'Please prove it is you again before doing this.');
        $this->refuse('POST', '/api/v1/frontendReauthentications', 401, 'signInNeeded', 'Sign in again to carry on.');
        $this->answer('POST', '/api/v1/frontendSignIns/signOuts', 204);
        $this->answer('DELETE', '/api/v1/people/'.self::PERSON_ID.'/signInSessions/Session000000000000000001', 204);

        $refused = $this->get('/admin/log?level=error');

        $refused->assertStatus(303);
        $this->assertSame('/signIn?returnTo=%2Fconfirm%2Fagain', $refused->headers->get('Location'));
        $this->assertCount(1, $this->sent('POST', '/api/v1/frontendSignIns/signOuts'), 'The frontend\'s sign-in was ended.');
        $this->assertSame(['GET', '/admin/log', ['level' => 'error']], [session(Reauthentications::AFTER_SIGN_IN_KEY.'.method'), session(Reauthentications::AFTER_SIGN_IN_KEY.'.path'), session(Reauthentications::AFTER_SIGN_IN_KEY.'.input')]);

        $this->signInHolding(PermissionKey::SystemLogView);
        $this->get('/confirm/again')->assertRedirect('/admin/log?level=error');
        $this->assertNull(session(Reauthentications::AFTER_SIGN_IN_KEY));
    }

    public function test_a_person_the_api_refuses_sees_its_words_and_no_menu_entry(): void
    {
        $this->signInHolding(PermissionKey::SystemAuditView);
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/logEntries', 403, 'permissionMissing', 'You may not search the log.');

        $response = $this->get('/admin/log')->assertForbidden();

        $response->assertSee('You may not search the log.')->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Log</span>', false);
    }

    public function test_the_menu_offers_the_log_to_a_person_who_may_search_it(): void
    {
        $this->signInHolding(PermissionKey::SystemLogView);
        $this->homeWithNoQueues();
        $this->get('/admin')->assertOk()->assertSee('<span class="nav-link-title">Log</span>', false);
    }
}
