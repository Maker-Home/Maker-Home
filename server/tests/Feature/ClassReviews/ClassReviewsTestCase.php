<?php

declare(strict_types=1);

namespace Tests\Feature\ClassReviews;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Requests\ClassReviews\ChangeClassReviewRequest;
use App\Http\Requests\ClassReviews\SubmitClassReviewRequest;
use App\Jobs\Notifications\SendDueSequenceSteps;
use App\Listeners\ClassReviews\AskForClassReviews;
use App\Models\ClassReviews\ClassReview;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\Registration;
use App\Services\ClassReviews\ClassReviewLinks;
use App\Services\ClassReviews\ClassReviewNotices;
use App\Services\Courses\Courses;
use App\Services\Hooks\HookOutbox;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Courses\CourseChange;
use App\Support\Permissions\StartingRoles;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\FakeActorContext;

/**
 * The base of the tests of class reviews (docs/design.md EVT-47): the frontend's address set, so a notice
 * carries the link that answers a review; a class of a course that asks for reviews, its attendance handed in
 * and the hook delivered to the listener as the worker delivers it; the steps of the sequence sent as the
 * schedule sends them; and the calls of each operation.
 */
abstract class ClassReviewsTestCase extends AttendanceTestCase
{
    /** The frontend's address. */
    protected const string FRONTEND = 'https://members.example.org';

    /** The answers a review is sent with. */
    protected const array ANSWERS = [['key' => 'overall', 'rating' => 4], ['key' => 'recommend', 'yes' => true], ['key' => 'comments', 'words' => 'Clear and patient.']];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::FRONTEND_URL, self::FRONTEND);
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
        foreach ([SubmitClassReviewRequest::class, ChangeClassReviewRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A class of a new course that asks for reviews, as a new course does, or of one turned off, starting some
     * days from now.
     *
     * @param  bool  $asks  Whether its course asks for reviews.
     * @param  int  $days  How many days from now its meeting starts.
     */
    protected function reviewedClass(bool $asks = true, int $days = 3): Event
    {
        $class = $this->aClass($days);
        if (! $asks) {
            $course = $this->courseOf($class);
            $changed = DB::transaction(fn (): Course|\App\Support\Refusal => $this->app->make(Courses::class)->change($course, new CourseChange(null, null, null, false, null, false, null, null, classReviewsAsked: false, classReviewsAskedSent: true)));
            $this->assertInstanceOf(Course::class, $changed);
        }

        return $class;
    }

    /**
     * People registered for a class, those named checked in at its meeting, and its attendance handed in at
     * the start of that meeting by an admin who takes attendance.
     *
     * @param  Event  $class  The class.
     * @param  int  $came  How many come.
     * @param  int  $missed  How many are registered and do not come.
     * @param  ?\Closure(list<Registration>): void  $marks  What is marked on those who came before attendance is handed in; nothing when null.
     * @return array{came: list<Registration>, missed: list<Registration>}
     */
    protected function handedIn(Event $class, int $came, int $missed = 0, ?\Closure $marks = null): array
    {
        $meeting = $this->meetings($class)[0];
        $registrations = ['came' => [], 'missed' => []];
        for ($index = 0; $index < $came + $missed; $index++) {
            $registrations[$index < $came ? 'came' : 'missed'][] = $this->registered($class);
        }
        $this->travelTo($meeting->starts_at);
        $admin = $this->attendanceAdmin();
        foreach ($registrations['came'] as $registration) {
            $this->answered($this->checkIn($class, $registration, $meeting, $admin), 201, 'Check in');
        }
        if ($marks !== null) {
            $marks($registrations['came']);
        }
        $this->answered($this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/submitAttendance', headers: $admin), 200, 'Submit attendance');

        return $registrations;
    }

    /**
     * Deliver the hook that attendance was handed in, for a class, to the reviews' listener, as the worker
     * delivers it, some times.
     *
     * @param  Event  $class  The class.
     * @param  int  $times  How many times it is delivered.
     */
    protected function deliver(Event $class, int $times = 1): void
    {
        $row = DB::table('hook_outbox')->where('name', HookName::EventAttendanceSubmitted->value)->whereRaw("ids->>'eventId' = ?", [$class->public_id])->sole();
        $outbox = $this->app->make(HookOutbox::class);
        $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut((string) $row->public_id));
        $this->assertIsArray($found);
        $listener = $this->app->make(AskForClassReviews::class);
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
    protected function reviewOf(Registration $registration): ClassReview
    {
        return $this->stored(ClassReview::class)->where('event_registration_id', $registration->id)->sole();
    }

    /**
     * The asks handed to the notifier for a review, each with every value it was filled with.
     *
     * @param  ClassReview  $review  The review.
     * @return list<array<string, string>>
     */
    protected function asksOf(ClassReview $review): array
    {
        $found = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === ClassReviewNotices::ASKED && ($sent['target']->parameters['classReviewId'] ?? null) === $review->public_id) {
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
        $this->assertSame(1, preg_match('#'.preg_quote(self::FRONTEND.ClassReviewLinks::PATH, '#').'\?secret=([A-Za-z0-9_%-]+)#', $ask['link'] ?? '', $found), 'The ask carries the link.');

        return rawurldecode($found[1] ?? '');
    }

    /**
     * A new link's secret for a review, issued as the worker issues one.
     *
     * @param  ClassReview  $review  The review.
     */
    protected function issued(ClassReview $review): string
    {
        $secret = $this->actors->actingAs(FakeActorContext::job('queuedJob:classReviews'), fn (): mixed => $this->app->make(SinglePurposeLinkRepository::class)->issue(SinglePurposeLinkType::ClassReview, $review->public_id));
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
     * @param  ClassReview|string  $review  The review, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function read(ClassReview|string $review, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/classReviews/'.(is_string($review) ? $review : $review->public_id), headers: $as);
    }

    /**
     * Answer a review.
     *
     * @param  ClassReview|string  $review  The review, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?bool  $quotable  Whether the words may be quoted; left out when null.
     * @param  list<array<string, mixed>>  $answers  The answers.
     * @return TestResponse<Response>
     */
    protected function submitReview(ClassReview|string $review, array $as, ?bool $quotable = true, array $answers = self::ANSWERS): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/classReviews/'.(is_string($review) ? $review : $review->public_id).'/submit', ['answers' => $answers, ...($quotable === null ? [] : ['quotable' => $quotable])], $as);
    }

    /**
     * Withdraw the permission to quote a review.
     *
     * @param  ClassReview|string  $review  The review, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function withdrawQuote(ClassReview|string $review, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/classReviews/'.(is_string($review) ? $review : $review->public_id), ['quotable' => false], $as);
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
        return $this->signedIn([Permission::EventsClassReviewView, Permission::EventsClassReviewSummaryView, Permission::MembersPersonView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView])[1];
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
        return $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInCreate, Permission::EventsEventCheckInEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventView, Permission::EventsEventRosterView, Permission::EventsEventRegistrationView, Permission::MembersPersonView])[1];
    }
}
