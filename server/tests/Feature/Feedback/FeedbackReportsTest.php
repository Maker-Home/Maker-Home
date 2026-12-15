<?php

declare(strict_types=1);

namespace Tests\Feature\Feedback;

use App\Enums\Catalogue\Permission;
use App\Models\Feedback\FeedbackReport;
use App\Models\People\Person;
use App\Services\Feedback\FeedbackFiles;
use App\Services\Files\StoredFiles;

/**
 * Sending a feedback report and reading it (docs/design.md ADM-19): any signed-in person sends one, with its
 * screenshot and recording, and the server stamps the sender and the time and keeps the rest as the page's
 * claim, held to the protocol's caps. The id the page gave a report is stored once for each sender. A report
 * the protocol refuses names the field at fault, a file of a type or a size a report does not take stores
 * nothing, and a person stores at most ten an hour. An admin who may view reports lists them newest first,
 * by type, status, page and sender, and reads one with its files: the permission to view reports gives each
 * report whole, its sender's name and id included, with nothing else asked of the sender.
 */
final class FeedbackReportsTest extends FeedbackTestCase
{
    public function test_a_signed_in_person_sends_a_report_with_its_files_and_an_admin_reads_it_whole(): void
    {
        [$sender, $as] = $this->signedIn();
        [, $admin] = $this->signedIn(self::WORKING);

        $sent = $this->send($this->report(['message' => '  Save does nothing.  ', 'title' => str_repeat('t', 250)]), $as, self::png(2, 1), self::webm())
            ->assertStatus(201)->assertHeader('Cache-Control', 'no-store');

        $this->assertRespondsAsDeclared($sent);
        $id = (string) $sent->json('id');
        $read = $this->callOperation('GET', '/api/v1/feedbackReports/'.$id, headers: $admin)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertRespondsAsDeclared($read);
        $read->assertJsonPath('type', 'bug')->assertJsonPath('status', 'new')->assertJsonPath('message', 'Save does nothing.')
            ->assertJsonPath('sender.id', $sender->public_id)->assertJsonPath('url', 'https://frontend.example.org/admin/sessions?tab=open')
            ->assertJsonPath('widgetVersion', '1.2.0')->assertJsonPath('pageRelease', 'abc1234')->assertJsonPath('sentAt', '2026-01-01T15:04:05Z')
            ->assertJsonPath('client.viewport.width', 1440)->assertJsonPath('client.timeZone', 'America/New_York')
            ->assertJsonPath('errors.0.type', 'consoleError')->assertJsonPath('errors.0.count', 2)->assertJsonPath('requests.0.status', 500)->assertJsonPath('requests.0.durationMs', 412)
            ->assertJsonPath('screenshot.mediaType', 'image/png')->assertJsonPath('screenshot.surface', 'browser')
            ->assertJsonPath('video.mediaType', 'video/webm')->assertJsonPath('video.durationMs', 4100)->assertJsonPath('closedAt', null);
        $this->assertSame(200, mb_strlen((string) $read->json('title')), 'A title past its cap is cut to it.');

        $screenshot = $this->callOperation('GET', '/api/v1/feedbackReports/'.$id.'/screenshot', headers: $admin)->assertStatus(200)
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")->assertHeader('Cache-Control', 'no-store');
        $this->assertSame(self::png(2, 1), $screenshot->streamedContent());
        $video = $this->callOperation('GET', '/api/v1/feedbackReports/'.$id.'/video', headers: $admin)->assertStatus(200)->assertHeader('Content-Type', 'video/webm');
        $this->assertSame(self::webm(), $video->streamedContent());
    }

    public function test_a_report_sent_again_under_its_id_stores_nothing_and_another_person_may_use_the_id(): void
    {
        [$sender, $as] = $this->signedIn();
        [$other, $asOther] = $this->signedIn();
        $report = $this->report();

        $first = (string) $this->send($report, $as)->assertStatus(201)->json('id');
        $again = (string) $this->send([...$report, 'message' => 'Changed.'], $as)->assertStatus(201)->assertJsonPath('message', 'Save does nothing on the event page.')->json('id');
        $theirs = (string) $this->send($report, $asOther)->assertStatus(201)->json('id');

        $this->assertSame($first, $again);
        $this->assertNotSame($first, $theirs);
        $this->assertSame(1, $this->stored(FeedbackReport::class)->where('person_id', $sender->id)->count());
        $this->assertSame(1, $this->stored(FeedbackReport::class)->where('person_id', $other->id)->count());
    }

    public function test_a_personal_token_sends_one_and_a_caller_with_no_sign_in_is_refused(): void
    {
        [$sender, $token] = $this->signedInWithPersonalToken();

        $this->send($this->report(), $token)->assertStatus(201)->assertJsonPath('sender.id', $sender->public_id);
        $this->send($this->report(), [])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_a_person_stores_ten_reports_an_hour_and_a_report_sent_again_is_not_counted(): void
    {
        [$sender, $as] = $this->signedIn();
        $first = $this->report();
        $this->send($first, $as)->assertStatus(201);
        $this->send($first, $as)->assertStatus(201);
        for ($sent = 1; $sent < 10; $sent++) {
            $this->send($this->report(), $as)->assertStatus(201);
        }

        $refused = $this->send($this->report(), $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $this->assertNotNull($refused->headers->get('Retry-After'));
        $this->assertSame(10, $this->stored(FeedbackReport::class)->where('person_id', $sender->id)->count());
    }

    public function test_a_report_the_protocol_refuses_names_the_field_at_fault_and_stores_nothing(): void
    {
        $refusals = [
            [$this->report(['message' => '   ']), 400, 'invalidArgument', 'message'],
            [$this->report(['id' => 'not-a-uuid']), 400, 'invalidArgument', 'id'],
            [$this->report(['type' => 'praise']), 400, 'invalidArgument', 'type'],
            [$this->report(['schemaVersion' => 2]), 400, 'reportVersionUnsupported', 'schemaVersion'],
            [$this->report(['message' => 'My card 4111 1111 1111 1111 was refused.']), 400, 'invalidArgument', 'message'],
        ];

        $senders = [];
        foreach ($refusals as [$report, $status, $code, $field]) {
            // A refusal counts as a failure against the sender's limit of failures a minute.
            [$senders[], $as] = $this->signedIn();
            $this->send($report, $as)->assertStatus($status)->assertJsonPath('error.code', $code)->assertJsonPath('error.fields.'.$field, fn (mixed $words): bool => is_string($words) && $words !== '');
        }
        $this->callOperation('POST', '/api/v1/feedbackReports', ['report' => 'not json'], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.report', fn (mixed $words): bool => is_string($words));
        $this->assertSame(0, $this->stored(FeedbackReport::class)->whereIn('person_id', array_map(static fn (Person $sender): int => $sender->id, $senders))->count());
    }

    public function test_a_file_of_a_type_or_a_size_a_report_does_not_take_stores_nothing(): void
    {
        [$sender, $as] = $this->signedIn();

        $this->send($this->report(), $as, 'plain text, not a picture')->assertStatus(422)->assertJsonPath('error.code', 'attachmentRefused')->assertJsonPath('error.fields.screenshot', fn (mixed $words): bool => is_string($words));
        $this->send($this->report(), $as, self::png(9000, 10))->assertStatus(413)->assertJsonPath('error.code', 'attachmentTooLarge')->assertJsonPath('error.fields.screenshot', fn (mixed $words): bool => is_string($words));
        $this->send($this->report(), $as, null, self::png(2, 1))->assertStatus(422)->assertJsonPath('error.code', 'attachmentRefused')->assertJsonPath('error.fields.video', fn (mixed $words): bool => is_string($words));

        $this->assertSame(0, $this->stored(FeedbackReport::class)->where('person_id', $sender->id)->count());
    }

    public function test_the_list_is_newest_first_and_filters_by_type_status_page_and_sender(): void
    {
        [$sender, $as] = $this->signedIn();
        [, $admin] = $this->signedIn(self::WORKING);
        $bug = (string) $this->send($this->report(['url' => 'https://frontend.example.org/portal/classes-'.$sender->public_id]), $as)->json('id');
        $idea = (string) $this->send($this->report(['type' => 'feature', 'url' => 'https://frontend.example.org/admin/people']), $as)->json('id');
        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$idea.'/close', ['status' => 'done'], $admin)->assertStatus(200);

        $ids = fn (string $query): array => array_column((array) $this->callOperation('GET', '/api/v1/feedbackReports?limit=50&'.$query, headers: $admin)->assertStatus(200)->json('items'), 'id');

        $this->assertSame([$idea, $bug], $ids('senderId='.$sender->public_id));
        $this->assertSame([$idea], $ids('senderId='.$sender->public_id.'&type=feature'));
        $this->assertSame([$bug], $ids('senderId='.$sender->public_id.'&status=new'));
        $this->assertSame([$bug], $ids('page='.strtoupper($sender->public_id)));
        $this->assertSame([], $ids('senderId='.$this->unknownId()->value));
    }

    public function test_the_permission_to_view_reports_gives_a_report_whole_with_its_sender_and_asks_nothing_of_the_sender(): void
    {
        [$sender, $as] = $this->signedIn();
        $id = (string) $this->send($this->report(['message' => 'The map is blank.']), $as, self::png(2, 1), self::webm())->assertStatus(201)->json('id');
        [, $viewer] = $this->signedIn([Permission::SystemFeedbackReportView]);
        $whole = ['id' => $sender->public_id, 'name' => $sender->display_name];

        $listed = $this->callOperation('GET', '/api/v1/feedbackReports?limit=1&senderId='.$sender->public_id, headers: $viewer)->assertStatus(200);
        $this->assertSame([[$id, 'The map is blank.', $whole]], array_map(static fn (array $item): array => [$item['id'], $item['message'], ['id' => $item['sender']['id'], 'name' => $item['sender']['name']]], (array) $listed->json('items')));
        $read = $this->callOperation('GET', '/api/v1/feedbackReports/'.$id, headers: $viewer)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([$whole, 'The map is blank.'], [['id' => $read->json('sender.id'), 'name' => $read->json('sender.name')], $read->json('message')]);
        $this->callOperation('GET', '/api/v1/feedbackReports/'.$id.'/neighbors', headers: $viewer)->assertStatus(200)->assertJsonPath('inList', true);
        $this->callOperation('GET', '/api/v1/feedbackReports/'.$id.'/screenshot', headers: $viewer)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/feedbackReports/'.$id.'/video', headers: $viewer)->assertStatus(200);
    }

    public function test_closing_reopening_and_deleting_a_report_ask_their_own_permission_and_nothing_of_the_sender(): void
    {
        [, $as] = $this->signedIn();
        $id = (string) $this->send($this->report(['message' => 'The map is blank.']), $as)->assertStatus(201)->json('id');
        [, $worker] = $this->signedIn([Permission::SystemFeedbackReportView, Permission::SystemFeedbackReportClose, Permission::SystemFeedbackReportReopen, Permission::SystemFeedbackReportDelete]);
        $path = '/api/v1/feedbackReports/'.$id;

        $this->callOperationFromRead('POST', $path.'/close', ['status' => 'done'], $worker)->assertStatus(200)->assertJsonPath('status', 'done');
        $this->callOperationFromRead('POST', $path.'/reopen', [], $worker)->assertStatus(200)->assertJsonPath('status', 'new');
        $this->callOperationFromRead('DELETE', $path, [], $worker)->assertSuccessful();
    }

    public function test_reading_needs_the_permission_to_view_reports_and_files_are_gone_with_a_deleted_report(): void
    {
        $id = $this->sent(withFiles: true);
        [, $nobody] = $this->signedIn([Permission::MembersPersonView]);
        [, $admin] = $this->signedIn(self::WORKING);

        foreach (['/api/v1/feedbackReports', '/api/v1/feedbackReports/'.$id, '/api/v1/feedbackReports/'.$id.'/screenshot', '/api/v1/feedbackReports/'.$id.'/video'] as $uri) {
            $this->callOperation('GET', $uri, headers: $nobody)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->callOperation('GET', '/api/v1/feedbackReports/'.$this->unknownId()->value, headers: $admin)->assertStatus(404);
        $record = $this->record($id);

        $this->callOperationFromRead('DELETE', '/api/v1/feedbackReports/'.$id, headers: $admin)->assertStatus(204);

        $this->callOperation('GET', '/api/v1/feedbackReports/'.$id, headers: $admin)->assertStatus(404);
        $files = $this->app->make(StoredFiles::class);
        $this->assertSame([[], []], [$files->of(FeedbackFiles::SCREENSHOT, $record), $files->of(FeedbackFiles::VIDEO, $record)]);
    }
}
