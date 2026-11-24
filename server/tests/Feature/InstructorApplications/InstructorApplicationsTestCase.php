<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\InstructorApplications\AcceptInstructorApplicationRequest;
use App\Http\Requests\InstructorApplications\ApplyToTeachRequest;
use App\Http\Requests\InstructorApplications\DeclineInstructorApplicationRequest;
use App\Http\Requests\InstructorApplications\ListInstructorApplicationsRequest;
use App\Http\Requests\InstructorApplications\WithdrawInstructorApplicationRequest;
use App\Http\Requests\Queues\ListQueueItemsRequest;
use App\Models\Courses\Course;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Courses\CoursesTestCase;

/**
 * What the tests of instructor applications share (docs/design.md EVT-41): a member signed in, a course
 * that needs more instructors and one that does not, applying, accepting, declining and withdrawing
 * through the operations, an admin who runs events and certifies instructors, a key, a course as its
 * reader is given it, and a hook as the notifications part is given it.
 */
abstract class InstructorApplicationsTestCase extends CoursesTestCase
{
    /** What deciding an application asks, beside seeing the person's name. */
    protected const array DECIDING = [
        Permission::EventsInstructorApplicationView,
        Permission::EventsInstructorApplicationAccept, Permission::EventsInstructorApplicationDecline,
        Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete,
        Permission::EventsCourseView,
        Permission::CertificationsCertificationView,
        Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate,
        Permission::CertificationsCertificationHoldingCreate,
    ];

    /** The form requests the operations called here bind, forgotten after each call. */
    private const array FORM_REQUESTS = [ApplyToTeachRequest::class, ListInstructorApplicationsRequest::class, AcceptInstructorApplicationRequest::class, DeclineInstructorApplicationRequest::class, WithdrawInstructorApplicationRequest::class, ListQueueItemsRequest::class];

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
     * A member in good standing, signed in with no second factor proven, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function member(): array
    {
        $person = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $person);

        return [$person, $this->callers->signedIn($person)['headers']];
    }

    /**
     * A course for everyone that needs more instructors: it has none.
     */
    protected function neededCourse(): Course
    {
        return $this->courses->withTwoPrices();
    }

    /**
     * Put a person on a course's list of instructors through the service, active at once.
     *
     * @param  Course  $course  The course.
     * @param  ?Person  $person  Who; a new person with a sign-in when null.
     */
    protected function instructor(Course $course, ?Person $person = null): Person
    {
        $person ??= $this->people->withSignIn();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));
        $course->refresh();

        return $person;
    }

    /**
     * Apply through the operation, with an idempotency key of its own unless one is given.
     *
     * @param  Person  $person  Whose path it is.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $as  Who calls.
     * @param  ?string  $key  The idempotency key; null for a new one.
     * @return TestResponse<Response>
     */
    protected function apply(Person $person, array $body, array $as, ?string $key = null): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/instructorApplications', $body, [...$as, 'Idempotency-Key' => $key ?? 'apply-'.$this->unknownId()->value]);
    }

    /**
     * An open application of a new member for a new course that needs more instructors.
     *
     * @return array{0: string, 1: Person, 2: array<string, string>, 3: Course} Its id, the member, their header and the course.
     */
    protected function opened(): array
    {
        $course = $this->neededCourse();
        [$person, $as] = $this->member();
        $id = (string) $this->apply($person, ['courseId' => $course->public_id, 'note' => 'I have used it for years.'], $as)->assertStatus(201)->json('id');

        return [$id, $person, $as, $course];
    }

    /**
     * Accept through the operation, with an idempotency key of its own unless one is given.
     *
     * @param  string  $id  The application's public id.
     * @param  array<string, string>  $as  Who calls.
     * @param  ?string  $key  The idempotency key; null for a new one.
     * @return TestResponse<Response>
     */
    protected function accept(string $id, array $as, ?string $key = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/instructorApplications/'.$id.'/accept', null, [...$as, 'Idempotency-Key' => $key ?? 'accept-'.$this->unknownId()->value]);
    }

    /**
     * Decline through the operation, with an idempotency key of its own.
     *
     * @param  string  $id  The application's public id.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    protected function decline(string $id, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/instructorApplications/'.$id.'/decline', $body, [...$as, 'Idempotency-Key' => 'decline-'.$this->unknownId()->value]);
    }

    /**
     * Withdraw through the operation.
     *
     * @param  string  $id  The application's public id.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    protected function withdraw(string $id, array $as): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/instructorApplications/'.$id, headers: $as);
    }

    /**
     * An admin who runs events: reads and decides every application, manages courses, defines and grants
     * certifications, and sees people's names; and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function eventsAdmin(): array
    {
        return $this->signedIn([...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * An application as stored, by its id.
     *
     * @param  string  $id  Its public id.
     */
    protected function applicationRecord(string $id): InstructorApplication
    {
        $application = $this->stored(InstructorApplication::class)->where('public_id', $id)->sole();
        $this->assertInstanceOf(InstructorApplication::class, $application);

        return $application;
    }

    /**
     * What a course is to the caller's own person, as they read it by its id.
     *
     * @param  Course  $course  The course.
     * @param  array<string, string>  $as  Who calls.
     * @return array<string, mixed>
     */
    protected function yours(Course $course, array $as): array
    {
        $yours = $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $as)->assertStatus(200)->json('yours');
        $this->assertIsArray($yours);

        /** @var array<string, mixed> $yours */
        return $yours;
    }

    /**
     * The hooks of a name announced so far about one application, each as what it carries.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $id  The application's public id.
     * @return list<array<string, string|int|bool|null>>
     */
    protected function hooksOf(HookName $name, string $id): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$hook, $facts]) {
            if ($hook === $name && ($facts['instructorApplicationId'] ?? null) === $id) {
                $about[] = $facts;
            }
        }

        return $about;
    }

    /**
     * A hook as the notifications part is given it.
     *
     * @param  HookName  $name  The hook.
     * @param  array<string, string>  $ids  What it is about.
     */
    protected function hook(HookName $name, array $ids): HookAnnouncement
    {
        return new HookAnnouncement($this->unknownId(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), $ids, [], [], null, null, null);
    }

    /**
     * A notice of the catalogue by its key.
     *
     * @param  string  $key  Its key.
     */
    protected function notice(string $key): NotificationEntry
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertInstanceOf(NotificationEntry::class, $entry);

        return $entry;
    }

    /**
     * A key that calls alone, given some permissions, and the header that names it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string>
     */
    protected function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}
