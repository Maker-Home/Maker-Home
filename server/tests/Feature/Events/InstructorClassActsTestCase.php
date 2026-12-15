<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Notifications\LinkedBy;
use App\Http\Requests\Courses\ChangeCourseTextRequest;
use App\Http\Requests\Courses\SetCoursePictureRequest;
use App\Http\Requests\Events\ChangeEventTextRequest;
use App\Http\Requests\Events\SendEventMessageRequest;
use App\Http\Requests\Events\SetEventLinksRequest;
use App\Http\Requests\Events\SetEventPictureRequest;
use App\Jobs\Events\SendEventMessageNotices;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\MessageTransports;
use App\Support\Events\EventMessageTold;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Files\LocalStorageInTest;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The base of the tests of what an instructor of an event does to it beside its roster (docs/design.md
 * EVT-11, EVT-38, MSG-4): change a general event's text and its picture, set an event's links, change a course's description and
 * picture, and message the people registered for an event, each through the API. Two message transports of the test's own carry email and
 * chat direct messages and keep what it carried in an outbox, so nothing leaves the machine; the frontend's
 * address is set, as the notices' links need it. Pictures are kept on a local disk store of the test's own.
 */
abstract class InstructorClassActsTestCase extends AttendanceTestCase
{
    use LocalStorageInTest;

    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [ChangeEventTextRequest::class, SendEventMessageRequest::class, SetEventPictureRequest::class, ChangeCourseTextRequest::class, SetCoursePictureRequest::class, SetEventLinksRequest::class];

    protected TransportOutbox $outbox;

    /** The message transport of the test's own that carries chat direct messages. */
    protected InstalledPlugin $chat;

    /** The last job on the queue before the test. */
    private int $jobsBefore = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->settings->set(SystemSettings::FRONTEND_URL, 'https://members.example.org');
        $this->outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $this->outbox);
        $email = $this->folders->place([...RecordingTransport::placedWith(['carriesEmail']), 'abilities' => ['carriesEmail'], 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $chat = $this->folders->place([...RecordingTransport::placedWith(['carriesChat']), 'abilities' => ['carriesChat'], 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        // The store of files, the payment plugin and the transports are each in a folder of the test's own.
        $this->swap(PluginFolders::class, new PluginFolders([$this->localStorageRoot, $this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->forgetInstance(MessageTransports::class);
        $this->placeLocalStorage();
        $this->enable($email);
        $this->chat = $this->enable($chat);
        $this->jobsBefore = (int) DB::table('jobs')->max('id');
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
        $this->forgetRequests();

        return $response;
    }

    /**
     * Call an operation with a body that is not JSON, forgetting the form requests the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  string  $body  The body as it is sent.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperationWithBody(string $method, string $uri, string $body, string $contentType, array $headers = []): TestResponse
    {
        Once::flush();
        $response = parent::callOperationWithBody($method, $uri, $body, $contentType, $headers);
        $this->forgetRequests();

        return $response;
    }

    /**
     * A general event for everyone, free and registered for here, published some days from now, and a
     * person who teaches it.
     *
     * @param  int  $days  How many days from now it starts.
     * @return array{0: Event, 1: Person}
     */
    protected function taughtEvent(int $days = 10): array
    {
        $event = $this->eventWithAgeLines([], $this->at($days));
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);

        return [$event, $teacher];
    }

    /**
     * A class of a new course some days from now and a person who teaches it.
     *
     * @param  int  $days  How many days from now it starts.
     * @param  ?string  $courseId  The id of its course; a new one when null.
     * @return array{0: Event, 1: Person}
     */
    protected function taughtClass(int $days = 3, ?string $courseId = null): array
    {
        $event = $this->aClass($days, courseId: $courseId);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);

        return [$event, $teacher];
    }

    /**
     * Press Save on an event's text.
     *
     * @param  Event  $event  The event.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function changeText(Event $event, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id.'/text', $body, $as);
    }

    /**
     * Press Save on an event's links.
     *
     * @param  Event  $event  The event.
     * @param  list<array{title: string, url: string}>  $links  The links, whole.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $range  Which events of its run; null to send none.
     * @return TestResponse<Response>
     */
    protected function setLinks(Event $event, array $links, array $as, ?string $range = null): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/links', ['links' => $links, ...($range === null ? [] : ['range' => $range])], $as);
    }

    /**
     * Set an event's picture, a small PNG.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function setPicture(Event $event, array $as): TestResponse
    {
        return $this->callOperationWithBody('PUT', '/api/v1/events/'.$event->public_id.'/picture', self::png(), 'image/png', $this->withTagOfWritten('PUT', '/api/v1/events/'.$event->public_id.'/picture', null, $as));
    }

    /**
     * Remove an event's picture.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function removePicture(Event $event, array $as): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/events/'.$event->public_id.'/picture', headers: $as);
    }

    /**
     * Press Save on a course's text.
     *
     * @param  Course  $course  The course.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function changeCourseText(Course $course, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->public_id.'/text', $body, $as);
    }

    /**
     * Set a course's picture, a small PNG unless other bytes are given.
     *
     * @param  Course  $course  The course.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $bytes  The picture's bytes; null for a PNG of two pixels by two.
     * @return TestResponse<Response>
     */
    protected function setCoursePicture(Course $course, array $as, ?string $bytes = null): TestResponse
    {
        return $this->callOperationWithBody('PUT', '/api/v1/courses/'.$course->public_id.'/picture', $bytes ?? self::png(), 'image/png', $this->withTagOfWritten('PUT', '/api/v1/courses/'.$course->public_id.'/picture', null, $as));
    }

    /**
     * Remove a course's picture.
     *
     * @param  Course  $course  The course.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function removeCoursePicture(Course $course, array $as): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$course->public_id.'/picture', headers: $as);
    }

    /**
     * Press Send on Message the class.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @param  string  $subject  Its subject.
     * @return TestResponse<Response>
     */
    protected function message(Event $event, array $as, ?string $key = null, string $subject = 'Bring safety glasses'): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/message', ['subject' => $subject, 'body' => 'We start at ten sharp.'], [...$as, 'Idempotency-Key' => $key ?? 'message-'.$this->unknownId()->value]);
    }

    /**
     * Run each job of Message the class this test pushed, as a worker would, and take it off the queue.
     *
     * @return int How many were run.
     */
    protected function sendNotices(): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('id', '>', $this->jobsBefore)->where('payload', 'like', '%SendEventMessageNotices%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendEventMessageNotices::class, EventMessageTold::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            if (! $job instanceof SendEventMessageNotices) {
                continue;
            }
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendEventMessageNotices'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }

    /**
     * Tie a person to an account at the test's transport, so a chat direct message reaches them.
     *
     * @param  Person  $person  The person.
     * @return string The account.
     */
    protected function tieChat(Person $person): string
    {
        $account = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $tied = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->link($person, $this->chat, $account, LinkedBy::Hand)));
        $this->assertNotInstanceOf(Refusal::class, $tied);

        return $account;
    }

    /**
     * A PNG picture: its signature, its header, its pixels and its end.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    protected static function png(int $width = 2, int $height = 2): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $rows = str_repeat("\x00".str_repeat("\xff\x00\x00", $width), $height);

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress($rows)).$chunk('IEND', '');
    }

    /**
     * An event as it is stored now, its start and end among it.
     *
     * @param  Event  $event  The event.
     */
    protected function fresh(Event $event): Event
    {
        return $this->stored(Event::class)->whereKey($event->id)->firstOrFail();
    }

    /**
     * Forget the form requests a call bound, so the next call binds its own.
     */
    private function forgetRequests(): void
    {
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
    }
}
