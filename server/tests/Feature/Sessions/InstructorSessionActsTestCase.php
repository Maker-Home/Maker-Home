<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Notifications\LinkedBy;
use App\Http\Requests\Programs\ChangeProgramTextRequest;
use App\Http\Requests\Programs\SetProgramPictureRequest;
use App\Http\Requests\Sessions\SendSessionMessageRequest;
use App\Http\Requests\Sessions\SetSessionLinksRequest;
use App\Jobs\Sessions\SendSessionMessageNotices;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\MessageTransports;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Sessions\SessionMessageTold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Files\LocalStorageInTest;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The base of the tests of what an instructor of a session does to it beside its roster (docs/design.md
 * EVT-11, EVT-38, MSG-4): set a session's links, change a program's description and picture, and message the
 * people registered for a session, each through the API. Two message transports of the test's own carry email and
 * chat direct messages and keep what it carried in an outbox, so nothing leaves the machine; the frontend's
 * address is set, as the notices' links need it. Pictures are kept on a local disk store of the test's own.
 */
abstract class InstructorSessionActsTestCase extends AttendanceTestCase
{
    use LocalStorageInTest;

    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [SendSessionMessageRequest::class, ChangeProgramTextRequest::class, SetProgramPictureRequest::class, SetSessionLinksRequest::class];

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
        $this->app->make(MarkedFrontends::class)->onFile('https://members.example.org');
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
     * A session of an event for everyone, free and registered for here, published some days from now, and a
     * person who teaches it.
     *
     * @param  int  $days  How many days from now it starts.
     * @return array{0: Session, 1: Person}
     */
    protected function taughtSession(int $days = 10): array
    {
        $session = $this->sessionWithAgeLines([], $this->at($days));
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);

        return [$session, $teacher];
    }

    /**
     * A class of a new program some days from now and a person who teaches it.
     *
     * @param  int  $days  How many days from now it starts.
     * @param  ?string  $programId  The id of its program; a new one when null.
     * @return array{0: Session, 1: Person}
     */
    protected function taughtClass(int $days = 3, ?string $programId = null): array
    {
        $session = $this->aClass($days, programId: $programId);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);

        return [$session, $teacher];
    }

    /**
     * Press Save on a session's links.
     *
     * @param  Session  $session  The session.
     * @param  list<array{title: string, url: string}>  $links  The links, whole.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $range  Which sessions of its run; null to send none.
     * @return TestResponse<Response>
     */
    protected function setLinks(Session $session, array $links, array $as, ?string $range = null): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$session->public_id.'/links', ['links' => $links, ...($range === null ? [] : ['range' => $range])], $as);
    }

    /**
     * Press Save on a program's text.
     *
     * @param  Program  $program  The program.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function changeProgramText(Program $program, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id.'/text', $body, $as);
    }

    /**
     * Set a program's picture, a small PNG unless other bytes are given.
     *
     * @param  Program  $program  The program.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $bytes  The picture's bytes; null for a PNG of two pixels by two.
     * @return TestResponse<Response>
     */
    protected function setProgramPicture(Program $program, array $as, ?string $bytes = null): TestResponse
    {
        return $this->callOperationWithBody('PUT', '/api/v1/programs/'.$program->public_id.'/picture', $bytes ?? self::png(), 'image/png', $this->withTagOfWritten('PUT', '/api/v1/programs/'.$program->public_id.'/picture', null, $as));
    }

    /**
     * Remove a program's picture.
     *
     * @param  Program  $program  The program.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function removeProgramPicture(Program $program, array $as): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/programs/'.$program->public_id.'/picture', headers: $as);
    }

    /**
     * Press Send on Message the class.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @param  string  $subject  Its subject.
     * @return TestResponse<Response>
     */
    protected function message(Session $session, array $as, ?string $key = null, string $subject = 'Bring safety glasses'): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/message', ['subject' => $subject, 'body' => 'We start at ten sharp.'], [...$as, 'Idempotency-Key' => $key ?? 'message-'.$this->unknownId()->value]);
    }

    /**
     * Run each job of Message the class this test pushed, as a worker would, and take it off the queue.
     *
     * @return int How many were run.
     */
    protected function sendNotices(): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('id', '>', $this->jobsBefore)->where('payload', 'like', '%SendSessionMessageNotices%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendSessionMessageNotices::class, SessionMessageTold::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            if (! $job instanceof SendSessionMessageNotices) {
                continue;
            }
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendSessionMessageNotices'), function () use ($job): bool {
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
     * A session as it is stored now, its start and end among it.
     *
     * @param  Session  $session  The session.
     */
    protected function fresh(Session $session): Session
    {
        return $this->stored(Session::class)->whereKey($session->id)->firstOrFail();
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
