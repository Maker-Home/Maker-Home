<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\Queues\ListQueueItemsRequest;
use App\Models\Courses\Course;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Queues\QueueSettings;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * The events role's queue of offers to teach (docs/design.md EVT-18, QUE-2, QUE-3, SEC-10): each open
 * offer is an item about its instructor, since it was made, saying what it is for (the course's name, the
 * class and its day, or how many starts an offer for a course gives) and no number of the demand; it
 * leaves when it is accepted, declined or withdrawn. A role given the queue lists it, one not given it does
 * not, and a holder who may not see the instructor's name is not given the item; a key and a personal
 * token list nothing. Being given the queue decides nothing about answering an offer. A page is read in
 * the same statements however many offers are open.
 */
final class TeachingOfferQueueTest extends TeachingOffersTestCase
{
    /**
     * Call an operation, as the base class does, forgetting the queue's form request too.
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
        $this->app->forgetInstance(ListQueueItemsRequest::class);

        return $response;
    }

    public function test_an_open_offer_is_an_item_saying_what_it_is_for_until_it_is_accepted_declined_or_withdrawn(): void
    {
        $declaration = $this->declaration();
        $this->assertSame(['Offers to teach', ['Events']], [$declaration->name, $declaration->startingRoles]);
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        [$second, $asSecond] = $this->teacherOf($course);
        [$third, $asThird] = $this->teacherOf($course);
        $forCourse = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        $withdrawn = (string) $this->offer($third, ['courseId' => $course->public_id, 'starts' => [$this->starts()[0]]], $asThird)->assertStatus(201)->json('id');
        $class = $this->classIn($course, 48);
        $forClass = (string) $this->offer($second, ['eventId' => $class->public_id], $asSecond)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->eventsAdmin();
        $headers = $this->holder([Area::Events->value => Level::Manage, Area::Members->value => Level::View], true);

        $items = $this->items($headers);
        $this->assertSame(['type' => 'teachingOffer', 'id' => $forCourse], ApiTestCase::withoutTags($items[$forCourse]['record']));
        $this->assertSame(['id' => $teacher->public_id, 'name' => $teacher->display_name], ApiTestCase::withoutTags($items[$forCourse]['person']));
        $this->assertSame(['courseName' => $course->name, 'eventId' => null, 'eventStartsAt' => null, 'startCount' => 2], ApiTestCase::withoutTags($items[$forCourse]['teachingOffer']));
        $this->assertSame($class->public_id, $items[$forClass]['teachingOffer']['eventId']);
        $this->assertSame(CarbonImmutable::parse((string) DB::table('event_meetings')->where('event_id', $class->id)->min('starts_at'))->getTimestamp(), CarbonImmutable::parse((string) $items[$forClass]['teachingOffer']['eventStartsAt'])->getTimestamp());
        $this->assertNull($items[$forClass]['teachingOffer']['startCount']);
        $this->assertSame([], array_diff(array_keys($items[$forCourse]['teachingOffer']), ['courseName', 'eventId', 'eventStartsAt', 'startCount']), 'No number of the demand and nobody who asked.');

        $this->accept($forCourse, ['startsAt' => $this->starts()[0]], $asAdmin)->assertStatus(200);
        $this->decline($forClass, ['reason' => 'Another instructor is teaching it.'], $asAdmin)->assertStatus(200);
        $this->withdraw($withdrawn, $asThird)->assertStatus(200);

        $left = $this->items($headers);
        foreach ([$forCourse, $forClass, $withdrawn] as $ended) {
            $this->assertArrayNotHasKey($ended, $left);
            $this->assertNull($declaration->reader()->find($this->offerRecord($ended)->publicId()));
        }
    }

    public function test_who_is_given_the_queue_and_what_a_holder_who_does_not_decide_offers_can_do(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        $notDeciding = $this->holder([Area::Members->value => Level::View], true);
        $notNaming = $this->holder([Area::Events->value => Level::Manage], true);
        $notGiven = $this->holder([Area::Events->value => Level::Manage, Area::Members->value => Level::View], false);

        $this->assertArrayHasKey($id, $this->items($notDeciding), 'A holder of the queue sees the offer.');
        $this->accept($id, ['startsAt' => $this->starts()[0]], $notDeciding)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->decline($id, ['reason' => 'Not this term.'], $notDeciding)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertArrayNotHasKey($id, $this->items($notNaming), 'A holder who may not see the instructor\'s name is not given the item.');
        $this->callOperation('GET', '/api/v1/queues/teachingOffers/items', headers: $notGiven)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/queues/teachingOffers/items', headers: ['MH-Integration-Key' => $this->key()])->assertStatus(403);
        $this->assertNull($this->offerRecord($id)->ended_as);
    }

    public function test_a_page_is_read_in_the_same_statements_however_many_offers_are_open(): void
    {
        $headers = $this->holder([Area::Events->value => Level::Manage, Area::Members->value => Level::View], true);
        $course = $this->neededCourse();
        $this->openOffers($course, 1);
        $this->openOffers($this->neededCourse(), 1, true);
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/queues/teachingOffers/items?limit=2', headers: $headers)->assertStatus(200);
        // The first read stamps the holder's role as used; it is not what is measured.
        $page();
        $few = $this->statementsOf($page);
        $before = count($this->items($headers));
        $this->openOffers($course, 3);
        $this->openOffers($this->neededCourse(), 3, true);

        $many = $this->statementsOf($page);

        $this->assertSame($few, $many, 'A page of two reads no more with more offers open.');
        $this->assertCount($before + 6, $this->items($headers));
    }

    /**
     * Some open offers of a course, each by an instructor of its own, for the course or for a class of it.
     *
     * @param  Course  $course  The course.
     * @param  int  $count  How many.
     * @param  bool  $forClasses  Whether each is for a class of the course.
     */
    private function openOffers(Course $course, int $count, bool $forClasses = false): void
    {
        for ($made = 0; $made < $count; $made++) {
            [$teacher, $as] = $this->teacherOf($course);
            $body = $forClasses ? ['eventId' => $this->classIn($course, 48 + $made)->public_id] : ['courseId' => $course->public_id, 'starts' => $this->starts()];
            $this->offer($teacher, $body, $as)->assertStatus(201);
        }
    }

    /**
     * Every item of the queue the caller lists, by its id.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, array<string, mixed>>
     */
    private function items(array $headers): array
    {
        $response = $this->callOperation('GET', '/api/v1/queues/teachingOffers/items?limit=200', headers: $headers)->assertStatus(200);
        $this->assertAnswersAsDeclared($response);
        $items = [];
        foreach ((array) $response->json('items') as $item) {
            $item = (array) $item;
            $items[(string) $item['id']] = $item;
        }

        return $items;
    }

    /**
     * The headers of a person signed in with a second factor just proven, holding a role of this test's own
     * at these levels, the queue given to that role or not.
     *
     * @param  array<string, Level>  $levels  Area value to level; every other area at none.
     * @param  bool  $given  Whether the queue is given to the role.
     * @return array<string, string>
     */
    private function holder(array $levels, bool $given): array
    {
        $all = [];
        foreach (Area::cases() as $area) {
            $all[$area->value] = $levels[$area->value] ?? Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->unknownId()->value, new AreaLevels($all), []));
        $person = $this->people->withSignIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);
        if ($given) {
            $this->giveTo($role);
        }

        return $made['headers'];
    }

    /**
     * Give the queue to one more role, beside those it is given to.
     *
     * @param  Role  $role  The role.
     */
    private function giveTo(Role $role): void
    {
        $settings = $this->app->make(QueueSettings::class);
        $queue = $settings->of($this->declaration());
        $roleIds = [...$queue->roleIds, $role->publicId()];
        $this->assertNotInstanceOf(Refusal::class, $settings->change($queue, $roleIds, null));
    }

    /**
     * The queue of offers to teach, as declared.
     */
    private function declaration(): QueueDeclaration
    {
        $queue = $this->app->make(QueueDeclarations::class)->find(QueueKey::TeachingOffers);
        $this->assertNotNull($queue);

        return $queue;
    }

    /**
     * The text of a key that holds what reading events and people asks.
     */
    private function key(): string
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        return (string) $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit->value, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView->value],
        ], $admin)->assertStatus(201)->json('key');
    }
}
