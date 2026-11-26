<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Feedback\ShowFeedbackReport;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\Lists\ListBar;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's feedback reports (docs/design.md ADM-19), with the client faked: the menu's Feedback in the
 * system group, which opens the list on its view New and is drawn disabled for a person who may not list
 * reports; the list with its bar; a report's page, every text of it drawn as text and its page a link only
 * where it is a page of this frontend; Done, Declined and Reopen acting in place, and Delete back to the list,
 * each drawn disabled for a person who may not make its call; and the screenshot passed on as inert bytes.
 */
final class FeedbackScreensTest extends AdminScreenTestCase
{
    /** What reading and working the reports asks. */
    private const array WORKING = ['system.feedbackReport.view', 'system.feedbackReport.close', 'system.feedbackReport.reopen', 'system.feedbackReport.delete'];

    /**
     * A report as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function report(string $word, array $fields = []): array
    {
        return ['id' => A::id($word), 'etag' => '"rFeedback0000000000000000000000000"', 'type' => 'bug', 'status' => 'new',
            'message' => "Save does <b>nothing</b>.\nSecond line.", 'sender' => A::personSummary('sender', 'Sample Sender'), 'receivedAt' => A::MOMENT,
            'release' => 'abc', 'url' => 'http://localhost/admin/events?tab=open', 'title' => 'Events', 'referrer' => null, 'widgetVersion' => '1.2.0',
            'openedAt' => A::MOMENT, 'sentAt' => A::MOMENT, 'pageRelease' => null,
            'client' => ['userAgent' => 'Mozilla/5.0 Test', 'language' => 'en-US', 'timeZone' => 'America/New_York', 'viewport' => ['width' => 1440, 'height' => 812], 'screen' => null, 'pixelRatio' => 1.0, 'online' => true, 'touch' => false],
            'errors' => [['type' => 'consoleError', 'message' => 'TypeError: <script>x</script>', 'source' => null, 'line' => null, 'column' => null, 'stack' => 'at f (app.js:1:1)', 'at' => A::MOMENT, 'count' => 2, 'page' => null]],
            'requests' => [['url' => 'http://localhost/admin/events', 'status' => 500, 'durationMs' => 412, 'at' => A::MOMENT, 'page' => null]],
            'pages' => [], 'screenshot' => ['mediaType' => 'image/png', 'sizeBytes' => 2048, 'size' => null, 'durationMs' => null, 'surface' => 'browser'],
            'video' => null, 'closedAt' => null, ...$fields];
    }

    public function test_the_menu_opens_the_list_on_the_new_reports_and_the_list_draws_each_row(): void
    {
        $this->signInHolding(self::WORKING);
        $this->api->answer('GET', '/api/v1/feedbackReports', 200, A::list([self::report('first')]));

        $this->get('/admin/feedback')->assertRedirect(url('/admin/feedback/reports').'?status=new&view=built-in-new');
        $page = $this->get('/admin/feedback/reports?status=new&view=built-in-new');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Feedback', 'Sys Settings');
        $page->assertSeeInOrder(['Received', 'Type', 'Status', 'Message', 'Page', 'Sender', 'Bug', 'New', 'Save does &lt;b&gt;nothing&lt;/b&gt;. Second line.', 'Events', 'Sample Sender'], false);
        $this->assertSame(['status' => 'new', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/feedbackReports')[0]['query']);
        $bar = InPlace::part((string) $page->getContent(), ListBar::PART);
        foreach (['type', 'status', 'page', 'senderId'] as $field) {
            $this->assertStringContainsString('data-testid="pill-'.$field.'"', $bar);
        }
    }

    public function test_a_reports_page_draws_every_text_as_text_and_links_only_a_page_of_this_frontend(): void
    {
        $this->signInHolding(self::WORKING);
        $this->api->answer('GET', '/api/v1/feedbackReports/'.A::id('first'), 200, self::report('first'));
        $this->api->answer('GET', '/api/v1/feedbackReports/'.A::id('away'), 200, self::report('away', ['url' => 'javascript:alert(1)', 'title' => null, 'screenshot' => null]));
        $this->api->answer('GET', '/api/v1/feedbackReports/'.A::id('other'), 200, self::report('other', ['url' => 'https://elsewhere.example.org/admin/events']));

        $page = $this->get('/admin/feedback/reports/'.A::id('first'));
        $away = (string) $this->get('/admin/feedback/reports/'.A::id('away'))->getContent();
        $other = (string) $this->get('/admin/feedback/reports/'.A::id('other'))->getContent();

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString("Save does &lt;b&gt;nothing&lt;/b&gt;.\nSecond line.", $html);
        $this->assertStringContainsString('TypeError: &lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringContainsString('href="/admin/events?tab=open" data-testid="reportPageLink"', $html);
        $this->assertStringContainsString('src="'.url('/admin/feedback/reports/'.A::id('first').'/screenshot').'"', $html);
        $this->assertStringContainsString('data-testid="noVideo"', $html);
        $this->assertStringNotContainsString('reportPageLink', $away);
        $this->assertStringContainsString('javascript:alert(1)', $away);
        $this->assertStringNotContainsString('reportPageLink', $other);
    }

    public function test_done_declined_and_reopen_act_in_place_and_delete_goes_back_to_the_list(): void
    {
        $this->signInHolding(self::WORKING);
        $page = url('/admin/feedback/reports/'.A::id('first'));
        $this->api->answer('POST', '/api/v1/feedbackReports/'.A::id('first').'/close', 200, self::report('first', ['status' => 'done', 'closedAt' => A::MOMENT]));
        $this->api->answer('GET', '/api/v1/feedbackReports/'.A::id('first'), 200, self::report('first', ['status' => 'done', 'closedAt' => A::MOMENT]));
        $this->api->answer('POST', '/api/v1/feedbackReports/'.A::id('first').'/reopen', 200, self::report('first'));
        $this->api->answer('DELETE', '/api/v1/feedbackReports/'.A::id('first'), 204);

        $this->call('POST', $page.'/close', ['etag' => '"rFeedback0000000000000000000000000"', 'status' => 'done', 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowFeedbackReport::PARTS, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $closed = (string) $this->get($page, InPlace::read(ShowFeedbackReport::PARTS))->assertOk()->getContent();
        $this->call('POST', $page.'/reopen', ['etag' => '"rFeedback0000000000000000000000000"', 'idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::pressed(ShowFeedbackReport::PARTS, $page))
            ->assertNoContent();
        $this->call('DELETE', $page, ['etag' => '"rFeedback0000000000000000000000000"'])->assertRedirect(url('/admin/feedback/reports'));

        $close = $this->api->callsTo('POST', '/api/v1/feedbackReports/'.A::id('first').'/close')[0];
        $this->assertSame(['status' => 'done'], $close['body']);
        $this->assertSame('"rFeedback0000000000000000000000000"', $close['headers']['If-Match']);
        $head = InPlace::part($closed, 'reportHead');
        $this->assertStringContainsString('data-testid="reopenReport"', $head);
        $this->assertStringNotContainsString('data-testid="doneReport"', $head);
        $this->assertStringContainsString('Done', InPlace::part($closed, 'reportSummary'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/feedbackReports/'.A::id('first').'/reopen'));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/feedbackReports/'.A::id('first')));
    }

    public function test_each_act_is_drawn_disabled_for_a_person_who_may_not_make_its_call(): void
    {
        $this->signInHolding(['system.feedbackReport.view']);
        $this->api->answer('GET', '/api/v1/feedbackReports/'.A::id('first'), 200, self::report('first'));

        $html = (string) $this->get('/admin/feedback/reports/'.A::id('first'))->assertOk()->getContent();

        foreach (['doneReport', 'declineReport', 'deleteReport'] as $control) {
            InPlace::assertDisabledIn(InPlace::part($html, 'reportHead'), $control);
        }

    }

    public function test_the_menu_entry_is_drawn_disabled_for_a_person_who_may_not_list_reports(): void
    {
        $this->signInHolding(['members.person.view']);
        $this->api->answer('GET', '/api/v1/feedbackReports', 403, A::refusal('permissionMissing', 'You do not have permission to do that.', [], 'system.feedbackReport.view'));
        self::assertMenuDisables($this->get('/admin/feedback/reports'), 'Feedback');
    }

    public function test_the_screenshot_is_passed_on_as_inert_bytes_and_any_other_type_is_not_found(): void
    {
        $this->signInHolding(self::WORKING);
        $this->api->answerFile('GET', '/api/v1/feedbackReports/'.A::id('first').'/screenshot', 'PNGBYTES', 'image/png', 'screenshot.png');
        $this->api->answerFile('GET', '/api/v1/feedbackReports/'.A::id('first').'/video', '<html></html>', 'text/html', 'recording.html');

        $this->get('/admin/feedback/reports/'.A::id('first').'/screenshot')->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")->assertSee('PNGBYTES', false);
        $this->get('/admin/feedback/reports/'.A::id('first').'/video')->assertNotFound();
    }
}
