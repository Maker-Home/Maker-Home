<?php

declare(strict_types=1);

namespace Tests\Unit\EventGround;

use App\Enums\Catalogue\HookArea;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\EventGround\AgeLine;
use App\Services\Contract\CatalogueBlock;
use App\Support\Api\RefusalResponse;
use App\Support\Contract\ContractFrame;
use App\Support\Permissions\GivenPermissions;
use Tests\TestCase;

/**
 * The values the first slice of events adds to the catalogues (docs/design.md PRM-1, PRM-2, API-10,
 * section 6.3, AGE-4), each whole: where it sits, the status it answers with and what it means.
 */
final class EventsCatalogueTest extends TestCase
{
    /** @var array<string, int> Each refusal code the slice adds, with its status. */
    private const array REFUSALS = [
        'areaClash' => 409,
        'eventCanceled' => 409,
        'eventEnded' => 409,
        'eventIncomplete' => 422,
        'ageBandUnknown' => 422,
        'privateNotPublished' => 422,
    ];

    /** @var list<string> The tags the slice adds, in the contract's order. */
    private const array TAGS = ['eventCategories', 'courses', 'events', 'calendar'];

    public function test_reading_an_event_or_a_course_through_its_audience_is_a_mine_key_no_role_holds(): void
    {
        $this->assertSame([Relationship::Audience], Permission::EventsEventMineView->builtInRelationships());
        $this->assertSame([Relationship::Audience], Permission::EventsCourseMineView->builtInRelationships(), 'A person reads the courses they can come to.');
        $this->assertFalse(Permission::EventsEventMineView->roleMayHold());
        $this->assertNotContains(Permission::EventsEventMineView, GivenPermissions::givenByAnyRole());
    }

    public function test_each_events_refusal_code_has_the_status_of_its_type_and_a_meaning(): void
    {
        foreach (self::REFUSALS as $value => $status) {
            $code = RefusalCode::from($value);
            $this->assertSame($status, RefusalResponse::statusOf($code->type()), $value);
            $this->assertNotFalse((new \ReflectionEnumBackedCase(RefusalCode::class, $code->name))->getDocComment(), $value);
        }
    }

    public function test_the_six_events_hooks_are_in_the_area_events_and_each_says_what_it_marks(): void
    {
        $this->assertSame(
            [HookName::EventPublished, HookName::EventChanged, HookName::EventCanceled, HookName::EventAttendanceDue, HookName::EventAttendanceSubmitted, HookName::EventTeacherNeeded],
            array_values(array_filter(HookName::cases(), static fn (HookName $hook): bool => $hook->area() === HookArea::Events && str_starts_with($hook->value, 'event.'))),
        );
        $this->assertSame(['event.published', 'event.changed', 'event.canceled', 'event.attendanceDue'], [HookName::EventPublished->value, HookName::EventChanged->value, HookName::EventCanceled->value, HookName::EventAttendanceDue->value]);
        $this->assertNotFalse((new \ReflectionEnumBackedCase(HookArea::class, HookArea::Events->name))->getDocComment());
    }

    public function test_the_five_tags_are_in_the_frame_each_with_what_it_covers(): void
    {
        $this->assertSame(self::TAGS, array_values(array_intersect(array_keys(ContractFrame::TAGS), self::TAGS)));
        foreach (self::TAGS as $tag) {
            $this->assertNotSame('', trim(ContractFrame::TAGS[$tag]['description']), $tag);
        }
    }

    public function test_the_contracts_catalogues_carry_the_new_values(): void
    {
        $block = $this->app->make(CatalogueBlock::class)->block([]);
        $this->assertIsArray($block['refusalCodes']);
        $this->assertIsArray($block['hooks']);

        foreach (self::REFUSALS as $value => $status) {
            $this->assertIsArray($block['refusalCodes'][$value] ?? null, $value);
            $this->assertSame($status, $block['refusalCodes'][$value]['status'] ?? null, $value);
        }
        $this->assertSame(['area' => 'events'], array_intersect_key((array) ($block['hooks']['event.changed'] ?? []), ['area' => true]));
    }

    public function test_every_age_line_says_what_it_allows(): void
    {
        $this->assertSame(['alone', 'withGuardian', 'notAtAll'], array_map(static fn (AgeLine $line): string => $line->value, AgeLine::cases()));
        foreach (AgeLine::cases() as $line) {
            $this->assertNotFalse((new \ReflectionEnumBackedCase(AgeLine::class, $line->name))->getDocComment(), $line->value);
        }
    }
}
