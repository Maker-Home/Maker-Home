<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\FeedbackWidget;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The Feedback button (docs/design.md ADM-19), with the client faked: every page for a signed-in person loads
 * the widget's stub from the frontend's own address with the endpoint, the project, the release and the
 * form's secret, and draws the very small button that opens it; a visitor's page loads neither, and while the
 * organization's setting `feedbackButton` is off no page does. The two script
 * files are served and nothing else of the package. The endpoint passes the widget's request on to the server
 * as the person, the report as it came and each file's bytes, and answers as the widget's protocol says.
 */
final class FeedbackWidgetTest extends AdminScreenTestCase
{
    public function test_a_signed_in_persons_page_loads_the_widget_and_a_visitors_does_not(): void
    {
        $visitor = (string) $this->get('/sign-in')->getContent();
        $this->signInHolding([]);
        $this->api->respond('GET', '/api/v1/feedbackReports', 403, A::refusal('permissionMissing', 'You do not have permission to do that.', [], 'system.feedbackReport.view'));

        $page = $this->get('/admin/feedback/reports');

        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<script src="/feedback-widget/feedback\.js\?v=\d+" defer data-endpoint="/feedback" data-project="referenceFrontend" data-release="[0-9a-f]*" data-fields="\{&quot;_token&quot;:&quot;[^&]+&quot;\}"#', $html);
        $this->assertStringContainsString('class="btn btn-primary mh-feedback-button" data-feedback', $html);
        $this->assertStringNotContainsString('feedbackWidget', $visitor);
        $this->assertStringNotContainsString('mh-feedback-button', $visitor);
    }

    public function test_while_the_organizations_setting_is_off_no_page_loads_the_widget(): void
    {
        $this->api->respond('GET', '/api/v1/organization', 200, ['feedbackButton' => false] + A::organization('UTC'));
        $this->signInHolding([]);
        $this->api->respond('GET', '/api/v1/feedbackReports', 403, A::refusal('permissionMissing', 'You do not have permission to do that.', [], 'system.feedbackReport.view'));

        $html = (string) $this->get('/admin/feedback/reports')->getContent();

        $this->assertStringNotContainsString('feedbackWidget', $html);
        $this->assertStringNotContainsString('mh-feedback-button', $html);
    }

    public function test_the_two_files_are_served_and_nothing_else_of_the_package(): void
    {
        foreach (FeedbackWidget::FILES as $file) {
            $this->get('/feedback-widget/'.$file)->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
        }
        $this->get('/feedback-widget/README.md')->assertNotFound();
        $this->get('/feedback-widget/examples/receiver.php')->assertNotFound();
    }

    public function test_the_endpoint_passes_the_report_on_as_the_person_and_answers_as_the_protocol_says(): void
    {
        $this->signInHolding([]);
        $report = '{"schemaVersion":1,"id":"0b9f6c1e-7d55-4a53-9a55-3f1c2f6f1a10"}';
        $this->api->respond('POST', '/api/v1/feedbackReports', 201, ['id' => A::id('stored'), 'etag' => '"rFeedback0000000000000000000000000"', 'type' => 'bug', 'status' => 'new', 'message' => 'Hi', 'receivedAt' => A::MOMENT,
            'release' => null, 'url' => 'http://localhost/', 'title' => null, 'referrer' => null, 'widgetVersion' => '1.2.0', 'openedAt' => A::MOMENT, 'sentAt' => A::MOMENT, 'pageRelease' => null,
            'client' => null, 'errors' => [], 'requests' => [], 'pages' => [], 'screenshot' => null, 'video' => null, 'closedAt' => null]);
        $this->api->respond('POST', '/api/v1/feedbackReports', 413, A::refusal('attachmentTooLarge', 'The screenshot is larger than a report takes.', ['screenshotBase64' => 'Too large.']));
        $this->api->respond('POST', '/api/v1/feedbackReports', 422, A::refusal('attachmentRefused', 'The recording can\'t be sent.', ['videoBase64' => 'Not taken.']));
        $this->api->respond('POST', '/api/v1/feedbackReports', 429, A::refusal('overLimit', 'Too many reports. Try again later.'));
        $this->api->respond('POST', '/api/v1/feedbackReports', 400, A::refusal('invalidArgument', 'Type what you want to tell us.', ['message' => 'Type what you want to tell us.']));
        $screenshot = UploadedFile::fake()->createWithContent('screenshot.png', 'PNGBYTES');

        $this->post('/feedback', ['report' => $report, 'screenshot' => $screenshot])->assertStatus(201)->assertExactJson(['id' => A::id('stored')]);
        $this->post('/feedback', ['report' => $report])->assertStatus(413)->assertExactJson(['error' => ['code' => 'tooLarge', 'message' => 'The screenshot is larger than a report takes.', 'field' => 'screenshot']]);
        $this->post('/feedback', ['report' => $report])->assertStatus(415)->assertJsonPath('error.code', 'unsupportedMedia')->assertJsonPath('error.field', 'video');
        $this->post('/feedback', ['report' => $report])->assertStatus(429)->assertJsonPath('error.code', 'rateLimited');
        $this->post('/feedback', ['report' => $report])->assertStatus(400)->assertJsonPath('error.code', 'invalid')->assertJsonPath('error.field', 'message');
        $this->post('/feedback', ['other' => 'x'])->assertStatus(400)->assertJsonPath('error.field', 'report');

        $sent = $this->api->callsTo('POST', '/api/v1/feedbackReports')[0]['body'];
        $this->assertSame(['report' => $report, 'screenshotBase64' => base64_encode('PNGBYTES')], $sent);
        $this->assertCount(5, $this->api->callsTo('POST', '/api/v1/feedbackReports'));
    }
}
