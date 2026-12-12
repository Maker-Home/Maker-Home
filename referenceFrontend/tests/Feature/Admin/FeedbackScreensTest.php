<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Feedback\ShowFeedbackReport;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListBar;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's feedback reports (docs/design.md ADM-19, ADM-1), with the client faked: the menu's Feedback in
 * the system group, which opens the list on its view New and is drawn disabled for a person who may not list
 * reports; the list with its bar, each row leading to its report's page with the list's address; a report's
 * page under the record head with no Save, stepping through the list under its filters, every text of it
 * drawn as text and its page a link only where it is a page of this frontend; Declined, Done and Reopen
 * where Save would stand, acting in place, and Delete in More, on to where the page was opened from, each
 * keeping that place and drawn disabled for a person who may not make its call; and the screenshot passed on
 * as inert bytes.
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

    /**
     * A report's place in the list as the API answers it: second of three.
     *
     * @return array<string, mixed>
     */
    private static function neighbors(): array
    {
        return [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('newer'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'A newer report'],
            'next' => ['id' => A::id('older'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'An older report'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ];
    }

    public function test_the_menu_opens_the_list_on_the_new_reports_and_the_list_draws_each_row(): void
    {
        $this->signInHolding(self::WORKING);
        $this->api->respond('GET', '/api/v1/feedbackReports', 200, A::list([self::report('first')]));

        $this->get('/admin/feedback')->assertRedirect(url('/admin/feedback/reports').'?status=new&view=built-in-new');
        $page = $this->get('/admin/feedback/reports?status=new&view=built-in-new');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Feedback', 'Sys Settings');
        $page->assertSeeInOrder(['Message', 'Type', 'Status', 'Page', 'Sender', 'Received', 'Save does &lt;b&gt;nothing&lt;/b&gt;. Second line.', 'Bug', 'New', 'Events', 'Sample Sender'], false);
        $this->assertSame(['status' => 'new', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/feedbackReports')[0]['query']);
        $this->assertStringContainsString('href="'.url('/admin/feedback/reports/'.A::id('first')).'?'.ListAddress::FIELD.'='.rawurlencode('/admin/feedback/reports?status=new'), (string) $page->getContent(), 'A row leads to its report with the list\'s address.');
        $bar = InPlace::part((string) $page->getContent(), ListBar::PART);
        foreach (['type', 'status', 'page', 'senderId'] as $field) {
            $this->assertStringContainsString('data-testid="pill-'.$field.'"', $bar);
        }
    }

    /**
     * What the signed-in person holds, and whether they may open a person's page.
     *
     * @return array<string, array{0: list<string>, 1: bool}>
     */
    public static function senderSight(): array
    {
        return [
            'a person who may only read feedback' => [self::WORKING, false],
            'a person who may also open a person\'s page' => [[...self::WORKING, 'members.person.view'], true],
        ];
    }

    /**
     * @param  list<string>  $holding  What the signed-in person holds.
     * @param  bool  $opens  Whether they may open a person's page.
     */
    #[DataProvider('senderSight')]
    public function test_the_sender_is_named_on_every_row_and_report_and_leads_to_their_page_only_for_a_person_who_may_open_it(array $holding, bool $opens): void
    {
        $this->signInHolding($holding);
        $this->api->respond('GET', '/api/v1/feedbackReports', 200, A::list([self::report('first')]));
        $this->api->respond('GET', '/api/v1/feedbackReports/'.A::id('first'), 200, self::report('first'));
        $link = 'href="'.url('/admin/people/'.A::id('sender')).'"';

        $row = (string) $this->get('/admin/feedback/reports')->getContent();
        $row = explode('</td>', explode('data-testid="feedbackSender"', $row, 2)[1] ?? '', 2)[0];
        $summary = (string) $this->get('/admin/feedback/reports/'.A::id('first'))->getContent();
        $summary = explode('</dd>', explode('data-testid="reportSender"', $summary, 2)[1] ?? '', 2)[0];
        foreach (['row' => $row, 'summary' => $summary] as $where => $html) {
            $this->assertStringContainsString('Sample Sender', $html, "The {$where} names the sender.");
            $this->assertSame($opens, str_contains($html, $link), "The {$where} leads to the sender's page only where the person may open it.");
        }
    }

    public function test_a_reports_page_draws_every_text_as_text_and_links_only_a_page_of_this_frontend(): void
    {
        $this->signInHolding(self::WORKING);
        $this->api->respond('GET', '/api/v1/feedbackReports/'.A::id('first'), 200, self::report('first'));
        $this->api->respond('GET', '/api/v1/feedbackReports/'.A::id('away'), 200, self::report('away', ['url' => 'javascript:alert(1)', 'title' => null, 'screenshot' => null]));
        $this->api->respond('GET', '/api/v1/feedbackReports/'.A::id('other'), 200, self::report('other', ['url' => 'https://elsewhere.example.org/admin/events']));

        $page = $this->get('/admin/feedback/reports/'.A::id('first'));
        $away = (string) $this->get('/admin/feedback/reports/'.A::id('away'))->getContent();
        $other = (string) $this->get('/admin/feedback/reports/'.A::id('other'))->getContent();

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $head = InPlace::part($html, 'reportHead');
        $this->assertStringContainsString('data-testid="recordHead"', $head);
        $this->assertStringContainsString('Feedback: Bug', $head);
        $this->assertStringContainsString('data-testid="reportStatus"', $head);
        $this->assertStringContainsString('href="'.url('/admin/feedback/reports').'" title="Back to Feedback" data-testid="back"', $head);
        $this->assertStringContainsString('data-testid="declineReport"', $head);
        $this->assertStringContainsString('data-testid="doneReport"', $head);
        $this->assertMatchesRegularExpression('/data-testid="more".*data-testid="deleteReport"/s', $head, 'Delete stands in More.');
        $this->assertStringNotContainsString('data-testid="save"', $head, 'A report has no field of its own, so no Save.');
        $this->assertStringNotContainsString('data-testid="sectionLinks"', $head, 'One section, so no links.');
        $this->assertStringNotContainsString('Status', InPlace::part($html, 'reportSummary'), 'The status is drawn once, in the head.');
        $this->assertStringContainsString("Save does &lt;b&gt;nothing&lt;/b&gt;.\nSecond line.", $html);
        $this->assertStringContainsString('TypeError: &lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringContainsString('href="/admin/events?tab=open" data-testid="reportPageLink"', $html);
        $this->assertStringContainsString('src="'.url('/admin/feedback/reports/'.A::id('first').'/screenshot').'"', $html);
        $this->assertStringContainsString('data-testid="noVideo"', $html);
        $this->assertStringNotContainsString('reportPageLink', $away);
        $this->assertStringContainsString('javascript:alert(1)', $away);
        $this->assertStringNotContainsString('reportPageLink', $other);
    }

    public function test_a_report_opened_from_the_list_steps_through_it_under_its_filters_and_its_presses_keep_where_it_was_opened_from(): void
    {
        $this->signInHolding(self::WORKING);
        $this->api->respond('GET', '/api/v1/feedbackReports/'.A::id('first'), 200, self::report('first'));
        $this->api->respond('GET', '/api/v1/feedbackReports/'.A::id('first').'/neighbors', 200, self::neighbors());
        $sender = A::id('sender');
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/feedback/reports?type=bug&status=new&page=events&senderId='.$sender);

        $head = InPlace::part((string) $this->get('/admin/feedback/reports/'.A::id('first').'?'.$kept)->assertOk()->getContent(), 'reportHead');

        $this->assertSame(['type' => 'bug', 'status' => 'new', 'page' => 'events', 'senderId' => $sender], $this->api->callsTo('GET', '/api/v1/feedbackReports/'.A::id('first').'/neighbors')[0]['query'], 'The read is asked under the list\'s filters.');
        $this->assertStringContainsString('href="'.url('/admin/feedback/reports/'.A::id('newer')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/feedback/reports/'.A::id('older')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertStringContainsString('action="'.url('/admin/feedback/reports/'.A::id('first').'/close').'?'.$kept.'"', $head, 'Done and Declined keep where the page was opened from.');
        $this->assertStringContainsString('action="'.url('/admin/feedback/reports/'.A::id('first')).'?'.$kept.'"', $head, 'Delete keeps where the page was opened from.');
    }

    public function test_done_declined_and_reopen_act_in_place_and_delete_goes_on_to_where_the_page_was_opened_from(): void
    {
        $this->signInHolding(self::WORKING);
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/feedback/reports?status=new');
        $page = url('/admin/feedback/reports/'.A::id('first'));
        $this->api->respond('POST', '/api/v1/feedbackReports/'.A::id('first').'/close', 200, self::report('first', ['status' => 'done', 'closedAt' => A::MOMENT]));
        $this->api->respond('GET', '/api/v1/feedbackReports/'.A::id('first'), 200, self::report('first', ['status' => 'done', 'closedAt' => A::MOMENT]));
        $this->api->respond('POST', '/api/v1/feedbackReports/'.A::id('first').'/reopen', 200, self::report('first'));
        $this->api->respond('DELETE', '/api/v1/feedbackReports/'.A::id('first'), 204);
        $this->api->respond('GET', '/api/v1/feedbackReports/'.A::id('first').'/neighbors', 200, self::neighbors());

        $this->call('POST', $page.'/close?'.$kept, ['etag' => '"rFeedback0000000000000000000000000"', 'status' => 'done', 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowFeedbackReport::PARTS, $page.'?'.$kept))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page.'?'.$kept);
        $closed = (string) $this->get($page.'?'.$kept, InPlace::read(ShowFeedbackReport::PARTS))->assertOk()->getContent();
        $this->call('POST', $page.'/reopen?'.$kept, ['etag' => '"rFeedback0000000000000000000000000"', 'idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::pressed(ShowFeedbackReport::PARTS, $page.'?'.$kept))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page.'?'.$kept);
        $this->call('DELETE', $page.'?'.$kept, ['etag' => '"rFeedback0000000000000000000000000"'])->assertRedirect(url('/admin/feedback/reports?status=new'));
        $this->call('DELETE', $page.'?'.ListAddress::FIELD.'='.rawurlencode('https://elsewhere.example/admin/people'), ['etag' => '"rFeedback0000000000000000000000000"'])->assertRedirect(url('/admin/feedback/reports'));

        $close = $this->api->callsTo('POST', '/api/v1/feedbackReports/'.A::id('first').'/close')[0];
        $this->assertSame(['status' => 'done'], $close['body']);
        $this->assertSame('"rFeedback0000000000000000000000000"', $close['headers']['If-Match']);
        $this->assertSame(str_repeat('a', 32), $close['headers']['Idempotency-Key']);
        $head = InPlace::part($closed, 'reportHead');
        $this->assertStringContainsString('data-testid="reopenReport"', $head);
        $this->assertStringContainsString('action="'.$page.'/reopen?'.$kept.'"', $head, 'Reopen keeps where the page was opened from.');
        $this->assertStringNotContainsString('data-testid="doneReport"', $head);
        $this->assertStringContainsString('data-testid="reportClosed"', InPlace::part($closed, 'reportSummary'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/feedbackReports/'.A::id('first').'/reopen'));
        $this->assertCount(2, $this->api->callsTo('DELETE', '/api/v1/feedbackReports/'.A::id('first')));
    }

    public function test_a_refused_delete_goes_back_to_the_report_keeping_where_it_was_opened_from(): void
    {
        $this->signInHolding(self::WORKING);
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/feedback/reports?status=new');
        $page = url('/admin/feedback/reports/'.A::id('first'));
        $this->api->respond('DELETE', '/api/v1/feedbackReports/'.A::id('first'), 412, A::refusal('changedSinceRead', 'Someone changed this report since you opened it.'));

        $this->call('DELETE', $page.'?'.$kept, ['etag' => '"rFeedback0000000000000000000000000"'])->assertRedirect($page.'?'.$kept);
    }

    public function test_each_act_is_drawn_disabled_for_a_person_who_may_not_make_its_call(): void
    {
        $this->signInHolding(['system.feedbackReport.view']);
        $this->api->respond('GET', '/api/v1/feedbackReports/'.A::id('first'), 200, self::report('first'));

        $html = (string) $this->get('/admin/feedback/reports/'.A::id('first'))->assertOk()->getContent();

        foreach (['doneReport', 'declineReport', 'deleteReport'] as $control) {
            InPlace::assertDisabledIn(InPlace::part($html, 'reportHead'), $control);
        }

    }

    public function test_the_menu_entry_is_drawn_disabled_for_a_person_who_may_not_list_reports(): void
    {
        $this->signInHolding(['members.person.view']);
        $this->api->respond('GET', '/api/v1/feedbackReports', 403, A::refusal('permissionMissing', 'You do not have permission to do that.', [], 'system.feedbackReport.view'));
        self::assertMenuDisables($this->get('/admin/feedback/reports'), 'Feedback');
    }

    public function test_the_screenshot_is_passed_on_as_inert_bytes_and_any_other_type_is_not_found(): void
    {
        $this->signInHolding(self::WORKING);
        $this->api->respondWithFile('GET', '/api/v1/feedbackReports/'.A::id('first').'/screenshot', 'PNGBYTES', 'image/png', 'screenshot.png');
        $this->api->respondWithFile('GET', '/api/v1/feedbackReports/'.A::id('first').'/video', '<html></html>', 'text/html', 'recording.html');

        $this->get('/admin/feedback/reports/'.A::id('first').'/screenshot')->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")->assertSee('PNGBYTES', false);
        $this->get('/admin/feedback/reports/'.A::id('first').'/video')->assertNotFound();
    }
}
