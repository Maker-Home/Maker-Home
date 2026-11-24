<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Http\Requests\Places\SetAgeLinesRequest;
use App\Models\Areas\Area as Place;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Courses\Courses;
use App\Services\Events\EventBook;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\RegistrationAddressConfirmations;
use App\Support\EventGround\EventAccess;
use App\Support\Events\EventPlaceInput;
use App\Support\Registrations\ClassPassText;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCheckFixture;
use Database\Fixtures\CourseFixture;
use Database\Fixtures\EventCategoryFixture;
use Database\Fixtures\EventFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Badges\PhoneKey;

/**
 * Who is let in once an area is retired with what uses it moved (docs/design.md ACC-29, EVT-34, AGE-4,
 * ACC-2), asked of the one decider through a reader: the reader at the retired area now stands at the area
 * that takes it, and the pass of a coming class and a member's registration that opened the retired area's
 * door open it there; and a person the retired area's age line shut out is still shut out at a tool that
 * moved, since the area that takes it took the line. A class that kept the retired area's door unlocked
 * keeps no door of the area that takes it unlocked: the move turns it off.
 */
final class RetireAreaUsesAccessTest extends AreasTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(BadgeEnrollments::class);
    }

    /**
     * Call an operation, forgetting this test's form request after it.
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
        $this->app->forgetInstance(SetAgeLinesRequest::class);

        return $response;
    }

    public function test_a_coming_class_pass_and_a_members_registration_that_opened_the_retired_door_open_the_same_reader_at_the_area_that_takes_it(): void
    {
        $this->travelTo(CarbonImmutable::now()->utc()->startOfDay()->addDay()->addHours(12));
        $admin = $this->admin([Area::Access->value => Level::Manage, Area::Events->value => Level::Manage, Area::Members->value => Level::View]);
        $shop = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $door = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $door['id'], 'area', $shop)->assertStatus(200);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        $access = new EventAccess([$this->stored(Place::class)->where('public_id', $shop)->firstOrFail()->id], [], 900, 900, false);
        $text = $this->classWithPass($access, $start);
        $member = $this->app->make(AccessCheckFixture::class)->lapsed();
        $this->classWithPass($access, $start, $member);
        $phone = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($member, $phone->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);

        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$shop.'?moveTo='.$target, headers: $admin['headers'])->assertStatus(200);
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/hardware/'.$door['id'], headers: $admin['headers'])->json('location.id'));

        $this->travelTo($start);
        $this->assertTrue($this->scan($text, $door['key'])->json('allowed'), 'The pass opens the reader at the area that takes it.');
        $this->assertTrue($this->scan($phone->code($member->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1), $door['key'])->json('allowed'), 'So does the member\'s registration.');
    }

    public function test_a_person_under_an_age_line_of_the_retired_area_is_still_refused_at_a_tool_that_moved(): void
    {
        $admin = $this->admin([Area::Access->value => Level::Manage]);
        $shop = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $shop);
        $atTool = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $atTool['id'], 'tool', $tool)->assertStatus(200);
        foreach ([$shop => 'notAtAll', $target => 'alone'] as $area => $line) {
            $this->callOperation('PUT', '/api/v1/areas/'.$area.'/ageLines', ['ageLines' => [['fromAge' => 18, 'line' => $line]]], $this->withTagOf('/api/v1/areas/'.$area, $admin['headers']))->assertStatus(200);
        }
        $member = $this->app->make(AccessCheckFixture::class)->inGoodStanding();
        $this->app->make(SignedAgreementFixture::class)->current($member);
        $phone = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($member, $phone->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        $badge = fn (): string => $phone->code($member->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1);
        $this->assertSame('ageLimit', $this->scan($badge(), $atTool['key'])->json('reason'));

        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$shop.'?moveTo='.$target, headers: $admin['headers'])->assertStatus(200);
        $this->travel(2)->seconds();

        $this->assertSame([$target, 'ageLimit'], [$this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'), $this->scan($badge(), $atTool['key'])->json('reason')], 'The tool moved, and the line went with it.');
    }

    public function test_a_class_that_kept_the_retired_rooms_door_unlocked_unlocks_no_door_of_the_area_that_takes_it(): void
    {
        $admin = $this->admin([Area::Access->value => Level::Manage, Area::Events->value => Level::Manage]);
        $room = $this->area($admin['headers']);
        $building = $this->area($admin['headers']);
        $roomDoor = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $roomDoor['id'], 'area', $room)->assertStatus(200);
        $frontDoor = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $frontDoor['id'], 'area', $building)->assertStatus(200);
        $start = CarbonImmutable::now()->utc()->addDays(2)->startOfMinute();
        $roomKey = $this->stored(Place::class)->where('public_id', $room)->firstOrFail()->id;
        $class = $this->app->make(EventFixture::class)->event('Sample class', [$this->app->make(EventCategoryFixture::class)->category()], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'Sample bench'), $start->toDateTimeImmutable(), ['registration' => EventRegistration::None]);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->setAccess($class, new EventAccess([$roomKey], [], 900, 900, false, [$roomKey => 7200])));
        $this->travelTo($start->subMinutes(15));
        $this->assertNotNull($this->current($roomDoor['key'])->json('hardware.unlockedUntil'), 'Before, the room\'s door is kept unlocked for the class.');
        $this->travelBack();

        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$room.'?moveTo='.$building, headers: $admin['headers'])->assertStatus(200);

        $this->travelTo($start->subMinutes(15));
        $this->assertSame([null, null], [$this->current($frontDoor['key'])->json('hardware.unlockedUntil'), $this->current($roomDoor['key'])->json('hardware.unlockedUntil')], 'Neither the front door nor the room\'s reader, now at the building, is kept unlocked.');
    }

    /**
     * A free class held elsewhere, with one meeting of two hours, given its access, and a person registered
     * for it by an admin, current in the agreements, their address proven; a nonmember is given a pass.
     *
     * @param  EventAccess  $access  What its registrations open.
     * @param  CarbonImmutable  $start  Its meeting's start.
     * @param  ?Person  $person  Who is registered; a new nonmember where none is given.
     * @return string The pass's text; empty for a member's registration.
     */
    private function classWithPass(EventAccess $access, CarbonImmutable $start, ?Person $person = null): string
    {
        $course = $this->app->make(CourseFixture::class)->withTwoPrices(0, 0, 0, 8);
        $courseId = ($this->app->make(Courses::class)->find($course->public_id) ?? throw new \LogicException('The course is on record.'))->id;
        $event = $this->app->make(EventFixture::class)->event('Sample class', [$this->app->make(EventCategoryFixture::class)->category()], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'Sample bench'), $start->toDateTimeImmutable(), ['courseId' => $courseId, 'agreementsAsked' => false]);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->setAccess($event, $access));
        $people = $this->app->make(PersonFixture::class);
        $registrant = $person ?? $people->person();
        $this->app->make(SignedAgreementFixture::class)->current($registrant);
        $registration = $this->app->make(RegistrationFixture::class)->byAdmin($event, $registrant, $people->person(), withoutCharge: true);
        $this->app->make(RegistrationAddressConfirmations::class)->press($registration);
        if (! ClassPasses::isFor($registration)) {
            return '';
        }
        $text = ClassPassText::parse('mhp_'.substr($this->ids->next()->value.$this->ids->next()->value, 0, 43)) ?? throw new \LogicException('The text has the shape of a pass.');
        $this->app->make(ClassPasses::class)->issueKnown($registration, $text);

        return $text->text();
    }

    /**
     * Check a text with start, as a reader does, ending at once a session it opens at a tool.
     *
     * @param  string  $text  What was scanned.
     * @param  string  $key  The reader's key.
     * @return TestResponse<Response>
     */
    private function scan(string $text, string $key): TestResponse
    {
        $answer = $this->callOperation('POST', '/api/v1/access/check', ['credential' => $text, 'action' => 'start'], $this->withKey($key))->assertStatus(200);
        if ($answer->json('sessionId') !== '') {
            $this->callOperationFromRead('POST', '/api/v1/toolSessions/'.$answer->json('sessionId').'/end', [], $this->withKey($key))->assertStatus(204);
        }

        return $answer;
    }
}
