<?php

declare(strict_types=1);

namespace Tests\Feature\Feedback;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Feedback\CloseFeedbackReportRequest;
use App\Http\Requests\Feedback\ListFeedbackReportsRequest;
use App\Http\Requests\Feedback\SendFeedbackReportRequest;
use App\Http\Requests\Queues\ListQueueItemsRequest;
use App\Models\Feedback\FeedbackReport;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Files\LocalStorageInTest;

/**
 * What the tests of feedback share (docs/design.md ADM-19): a report as the Feedback widget writes it, a
 * picture and a recording of the types a report takes, sending through the operation, and an admin who reads,
 * closes, reopens and deletes reports. Each test keeps files through a copy of the local disk plugin of its own.
 */
abstract class FeedbackTestCase extends MembershipsTestCase
{
    use LocalStorageInTest;

    /** What an admin who works feedback holds. */
    protected const array WORKING = [Permission::SystemFeedbackReportView, Permission::SystemFeedbackReportClose, Permission::SystemFeedbackReportReopen, Permission::SystemFeedbackReportDelete, Permission::MembersPersonView];

    /** The form requests the operations called here bind, forgotten after each call. */
    private const array FORM_REQUESTS = [SendFeedbackReportRequest::class, ListFeedbackReportsRequest::class, CloseFeedbackReportRequest::class, ListQueueItemsRequest::class];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
    }

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A report as the widget writes it, with a new id unless one is given.
     *
     * @param  array<string, mixed>  $fields  Fields that replace or add to the report's own.
     * @return array<string, mixed>
     */
    protected function report(array $fields = []): array
    {
        return [
            'schemaVersion' => 1,
            'id' => $this->uuid(),
            'widgetVersion' => '1.2.0',
            'type' => 'bug',
            'message' => 'Save does nothing on the event page.',
            'url' => 'https://frontend.example.org/admin/events?tab=open',
            'title' => 'Events',
            'openedAt' => '2026-01-01T15:02:41.000Z',
            'sentAt' => '2026-01-01T15:04:05.000Z',
            'release' => 'abc1234',
            'client' => ['userAgent' => 'Mozilla/5.0 Test', 'language' => 'en-US', 'timeZone' => 'America/New_York', 'viewport' => [1440, 812], 'screen' => [1920, 1080], 'pixelRatio' => 1, 'online' => true, 'touch' => false],
            'errors' => [["\x6Bind" => 'console.error', 'message' => 'TypeError: x is undefined', 'source' => 'https://frontend.example.org/assets/app.js', 'line' => 12, 'column' => 4, 'at' => '2026-01-01T15:03:12.000Z', 'count' => 2]],
            'requests' => [['url' => 'https://frontend.example.org/admin/events', 'status' => 500, 'ms' => 412, 'at' => '2026-01-01T15:03:11.000Z']],
            'attachments' => ['screenshot' => ['type' => 'image/png', 'bytes' => 100, 'size' => [2, 1], 'surface' => 'browser'], 'video' => ['type' => 'video/webm', 'bytes' => 100, 'ms' => 4100]],
            ...$fields,
        ];
    }

    /**
     * Send a report through the operation.
     *
     * @param  array<string, mixed>  $report  The report.
     * @param  array<string, string>  $as  Who sends it.
     * @param  ?string  $screenshot  The screenshot's bytes; null for none.
     * @param  ?string  $video  The recording's bytes; null for none.
     * @return TestResponse<Response>
     */
    protected function send(array $report, array $as, ?string $screenshot = null, ?string $video = null): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/feedbackReports', [
            'report' => json_encode($report, JSON_THROW_ON_ERROR),
            ...($screenshot === null ? [] : ['screenshotBase64' => base64_encode($screenshot)]),
            ...($video === null ? [] : ['videoBase64' => base64_encode($video)]),
        ], $as);
    }

    /**
     * A report sent by a new person, and its id.
     *
     * @param  array<string, mixed>  $fields  Fields of the report.
     * @param  bool  $withFiles  Whether it carries a screenshot and a recording.
     */
    protected function sent(array $fields = [], bool $withFiles = false): string
    {
        [, $as] = $this->signedIn();

        return (string) $this->send($this->report($fields), $as, $withFiles ? self::png(2, 1) : null, $withFiles ? self::webm() : null)->assertStatus(201)->json('id');
    }

    /**
     * The stored report of an id.
     *
     * @param  string  $id  Its public id.
     */
    protected function record(string $id): FeedbackReport
    {
        $report = $this->stored(FeedbackReport::class)->where('public_id', $id)->first();
        $this->assertNotNull($report);

        return $report;
    }

    /**
     * A PNG picture's bytes whose header gives a width and a height; its pixels are not read.
     *
     * @param  int  $width  Its width.
     * @param  int  $height  Its height.
     */
    protected static function png(int $width, int $height): string
    {
        $header = pack('N', $width).pack('N', $height)."\x08\x02\x00\x00\x00";
        $chunk = pack('N', strlen($header)).'IHDR'.$header.pack('N', crc32('IHDR'.$header));

        return "\x89PNG\r\n\x1A\n".$chunk.pack('N', 0).'IEND'.pack('N', crc32('IEND'));
    }

    /**
     * A WebM recording's bytes: its header, then bytes the server does not read.
     */
    protected static function webm(): string
    {
        return "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81".str_repeat("\x01", 500);
    }

    /**
     * A new UUID in lower case.
     */
    protected function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }
}
