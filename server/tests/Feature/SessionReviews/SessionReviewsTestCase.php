<?php

declare(strict_types=1);

namespace Tests\Feature\SessionReviews;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Requests\SessionReviews\ChangeSessionReviewRequest;
use App\Http\Requests\SessionReviews\SubmitSessionReviewRequest;
use App\Jobs\Notifications\SendDueSequenceSteps;
use App\Listeners\SessionReviews\AskForSessionReviews;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\SessionReviews\SessionReview;
use App\Models\Sessions\Session;
use App\Services\Hooks\HookOutbox;
use App\Services\Permissions\RoleGrantService;
use App\Services\Programs\Programs;
use App\Services\SessionReviews\SessionReviewLinks;
use App\Services\SessionReviews\SessionReviewNotices;
use App\Support\ActedBy;
use App\Support\Permissions\StartingRoles;
use App\Support\Programs\ProgramChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\Notifications\RecordingTransport;

/**
 * The base of the tests of session reviews (EVT-47).
 *
 * It gives each test the frontend's address set, so a notice carries the link that answers a review, a transport that
 * carries email, a session of a program that asks for reviews with its attendance handed in and the hook delivered to
 * the listener as the worker delivers it, the steps of the sequence sent as the schedule sends them, and the calls of
 * each operation.
 */
abstract class SessionReviewsTestCase extends AttendanceTestCase
{
    /** The frontend's address. */
    protected const string FRONTEND = 'https://members.example.org';

    /** The answers a review is sent with. */
    protected const array ANSWERS = [['key' => 'overall', 'rating' => 4], ['key' => 'recommend', 'yes' => true], ['key' => 'comments', 'words' => 'Clear and patient.']];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(MarkedFrontends::class)->onFile(self::FRONTEND);
        // A transport that carries email is on, as a channel no transport carries is never offered (NTF-6).
        $transport = $this->folders->place([...RecordingTransport::placedWith(['carriesEmail']), 'abilities' => ['carriesEmail'], 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->readFolders();
        $this->enable($transport);
    }

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The body; none when null.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([SubmitSessionReviewRequest::class, ChangeSessionReviewRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A class of a new program that asks for reviews, as a new program does, or of one turned off, starting some
     * days from now.
     *
     * @param  bool  $asks  Whether its program asks for reviews.
     * @param  int  $days  How many days from now it starts.
     */
    protected function reviewedClass(bool $asks = true, int $days = 3): Session
    {
        $session = $this->aClass($days);
        if (! $asks) {
            $program = $this->programOf($session);
            $changed = DB::transaction(fn (): Program|\App\Support\Refusal => $this->app->make(Programs::class)->change($program, new ProgramChange(null, null, null, false, null, false, null, null, reviewsAsked: false, reviewsAskedSent: true)));
            $this->assertInstanceOf(Program::class, $changed);
        }

        return $session;
    }

    /**
     * People registered for a class, those named checked in at it, and its attendance handed in at its
     * start by an admin who takes attendance.
     *
     * @param  Session  $session  The class.
     * @param  int  $came  How many come.
     * @param  int  $missed  How many are registered and do not come.
     * @param  ?\Closure(list<Registration>): void  $marks  What is marked on those who came before attendance is handed in; nothing when null.
     * @return array{came: list<Registration>, missed: list<Registration>}
     */
    protected function handedIn(Session $session, int $came, int $missed = 0, ?\Closure $marks = null): array
    {
        $registrations = ['came' => [], 'missed' => []];
        for ($index = 0; $index < $came + $missed; $index++) {
            $registrations[$index < $came ? 'came' : 'missed'][] = $this->registered($session);
        }
        $this->travelTo($session->starts_at);
        $admin = $this->attendanceAdmin();
        foreach ($registrations['came'] as $registration) {
            $this->answered($this->checkIn($session, $registration, $admin), 201, 'Check in');
        }
        if ($marks !== null) {
            $marks($registrations['came']);
        }
        $this->answered($this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $admin), 200, 'Submit attendance');

        return $registrations;
    }

    /**
     * Deliver the hook that attendance was handed in, for a class, to the reviews' listener, as the worker
     * delivers it, some times.
     *
     * @param  Session  $session  The class.
     * @param  int  $times  How many times it is delivered.
     */
    protected function deliver(Session $session, int $times = 1): void
    {
        $row = DB::table('hook_outbox')->where('name', HookName::SessionAttendanceSubmitted->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->sole();
        $outbox = $this->app->make(HookOutbox::class);
        $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut((string) $row->public_id));
        $this->assertIsArray($found);
        $listener = $this->app->make(AskForSessionReviews::class);
        for ($time = 0; $time < $times; $time++) {
            $this->actors->actingAs(FakeActorContext::job('queuedJob:hookListener'), static function () use ($listener, $found): bool {
                $listener->handle($found['hook']);

                return true;
            });
        }
    }

    /**
     * Run the job that sends the steps of sequences that are due, as the schedule runs it.
     */
    protected function sendSteps(): void
    {
        $this->actors->actingAs(FakeActorContext::job(SendDueSequenceSteps::key()), fn (): mixed => $this->app->call([new SendDueSequenceSteps, 'handle']));
    }

    /**
     * The review of a registration, as stored now.
     *
     * @param  Registration  $registration  The registration.
     */
    protected function reviewOf(Registration $registration): SessionReview
    {
        return $this->stored(SessionReview::class)->where('registration_id', $registration->id)->sole();
    }

    /**
     * The asks handed to the notifier for a review, each with every value it was filled with.
     *
     * @param  SessionReview  $review  The review.
     * @return list<array<string, string>>
     */
    protected function asksOf(SessionReview $review): array
    {
        $found = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === SessionReviewNotices::ASKED && ($sent['target']->parameters['sessionReviewId'] ?? null) === $review->public_id) {
                $found[] = $sent['target']->values();
            }
        }

        return $found;
    }

    /**
     * The secret of the link an ask carried.
     *
     * @param  array<string, string>  $ask  The ask's values.
     */
    protected function secretIn(array $ask): string
    {
        $this->assertSame(1, preg_match('#'.preg_quote(self::FRONTEND.SessionReviewLinks::PATH, '#').'\?secret=([A-Za-z0-9_%-]+)#', $ask['link'] ?? '', $found), 'The ask carries the link.');

        return rawurldecode($found[1] ?? '');
    }

    /**
     * A new link's secret for a review, issued as the worker issues one.
     *
     * @param  SessionReview  $review  The review.
     */
    protected function issued(SessionReview $review): string
    {
        $secret = $this->actors->actingAs(FakeActorContext::job('queuedJob:sessionReviews'), fn (): mixed => $this->app->make(SinglePurposeLinkRepository::class)->issue(SinglePurposeLinkType::SessionReview, $review->public_id));
        $this->assertIsString($secret);

        return $secret;
    }

    /**
     * The headers of the token a link's secret is exchanged for, through the operation.
     *
     * @param  string  $secret  The secret.
     * @return array<string, string>
     */
    protected function exchanged(string $secret): array
    {
        $response = $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }

    /**
     * Read a review.
     *
     * @param  SessionReview|string  $review  The review, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function read(SessionReview|string $review, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessionReviews/'.(is_string($review) ? $review : $review->public_id), headers: $as);
    }

    /**
     * Answer a review.
     *
     * @param  SessionReview|string  $review  The review, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?bool  $quotable  Whether the words may be quoted; left out when null.
     * @param  list<array<string, mixed>>  $answers  The answers.
     * @return TestResponse<Response>
     */
    protected function submitReview(SessionReview|string $review, array $as, ?bool $quotable = true, array $answers = self::ANSWERS): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessionReviews/'.(is_string($review) ? $review : $review->public_id).'/submit', ['answers' => $answers, ...($quotable === null ? [] : ['quotable' => $quotable])], $as);
    }

    /**
     * Withdraw the permission to quote a review.
     *
     * @param  SessionReview|string  $review  The review, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function withdrawQuote(SessionReview|string $review, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/sessionReviews/'.(is_string($review) ? $review : $review->public_id), ['quotable' => false], $as);
    }

    /**
     * The headers of the person a registration is for, signed in now.
     *
     * @param  Registration  $registration  The registration.
     * @return array<string, string>
     */
    protected function asPersonOf(Registration $registration): array
    {
        return $this->signedIn(person: $this->stored(Person::class)->whereKey($registration->person_id)->sole())[1];
    }

    /**
     * The headers of an admin who views every review and every person and runs reports, signed in now.
     *
     * @return array<string, string>
     */
    protected function reviewsAdmin(): array
    {
        return $this->signedIn([Permission::EventsSessionReviewView, Permission::EventsSessionReviewSummaryView, Permission::MembersPersonView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView])[1];
    }

    /**
     * A person who holds a starting role, with a live second factor, and the header that names them.
     *
     * @param  string  $name  The role's starting name.
     * @return array<string, string>
     */
    protected function holdingRole(string $name): array
    {
        $person = $this->people->withSignIn();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf($name))->sole();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system()));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * The headers of an admin who takes attendance, signed in now.
     *
     * @return array<string, string>
     */
    protected function attendanceAdmin(): array
    {
        return $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInCreate, Permission::EventsCheckInEdit, Permission::EventsCheckInDelete, Permission::EventsSessionView, Permission::EventsRosterView, Permission::EventsRegistrationView, Permission::MembersPersonView])[1];
    }
}
