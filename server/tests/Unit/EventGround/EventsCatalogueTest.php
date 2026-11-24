<?php

declare(strict_types=1);

namespace Tests\Unit\EventGround;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookArea;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\EventGround\AgeLine;
use App\Services\Contract\CatalogueBlock;
use App\Support\Api\RefusalResponse;
use App\Support\Contract\ContractFrame;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\LevelPermissions;
use Tests\TestCase;
use Tests\Unit\Api\Catalogue\EventsPermissions;

/**
 * The values the first slice of events adds to the catalogues (docs/design.md PRM-1, PRM-2, API-10,
 * section 6.3, AGE-4), each whole: where it sits, the status it answers with and what it means.
 */
final class EventsCatalogueTest extends TestCase
{
    /** @var array<string, Level> Each key of the events area, with its level. */
    private const array KEYS = [
        'events.category.manage' => Level::Manage,
        'events.course.view' => Level::View,
        'events.course.manage' => Level::Manage,
        'events.event.viewAll' => Level::View,
        'events.event.manage' => Level::Manage,
        'events.event.mine.view' => Level::None,
    ];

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

    public function test_every_events_key_is_in_its_area_at_its_level_with_its_row_and_no_mark(): void
    {
        $inArea = array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->area() === Area::Events && isset(self::KEYS[$permission->value])));
        $this->assertSame(array_keys(self::KEYS), array_map(static fn (Permission $permission): string => $permission->value, $inArea));
        $this->assertSame(array_keys(self::KEYS), array_values(array_intersect(array_keys(EventsPermissions::ROWS), array_keys(self::KEYS))));

        foreach ($inArea as $permission) {
            $this->assertSame(self::KEYS[$permission->value], $permission->level(), $permission->value);
            $this->assertFalse($permission->readsPersonalData(), $permission->value);
            $this->assertFalse($permission->heldInGoodStanding(), $permission->value);
            $this->assertSame([], $permission->mayBeLimitedTo(), $permission->value);
            $this->assertNotFalse((new \ReflectionEnumBackedCase(Permission::class, $permission->name))->getDocComment(), $permission->value);
        }
    }

    public function test_reading_an_event_is_given_by_its_audience_alone_and_by_no_role(): void
    {
        $this->assertSame([Relationship::Audience], Permission::EventsEventMineView->relationships());
        $this->assertSame([Relationship::Audience], Permission::EventsCourseView, Permission::EventsCourseMineView->relationships(), 'A person reads the courses they can come to.');
        $this->assertNotContains(Permission::EventsEventMineView, LevelPermissions::givenBy(AreaLevels::everywhere(Level::Manage), []));
        foreach (Permission::cases() as $permission) {
            if ($permission->area() === Area::Events && isset(self::KEYS[$permission->value]) && ! in_array($permission, [Permission::EventsEventMineView, Permission::EventsCourseView], true)) {
                $this->assertSame([], $permission->relationships(), $permission->value);
            }
        }
        $this->assertSame(
            [Permission::EventsCourseView, Permission::EventsEventView, Permission::EventsEventPublisherView],
            array_values(array_filter(LevelPermissions::includedBy(Area::Events, Level::View), static fn (Permission $permission): bool => isset(self::KEYS[$permission->value]))),
        );
    }

    public function test_each_events_refusal_code_has_the_status_of_its_type_and_a_meaning(): void
    {
        foreach (self::REFUSALS as $value => $status) {
            $code = RefusalCode::from($value);
            $this->assertSame($status, RefusalResponse::statusOf($code->type()), $value);
            $this->assertNotFalse((new \ReflectionEnumBackedCase(RefusalCode::class, $code->name))->getDocComment(), $value);
        }
    }

    public function test_the_five_events_hooks_are_in_the_area_events_and_each_says_what_it_marks(): void
    {
        $this->assertSame(
            [HookName::EventPublished, HookName::EventChanged, HookName::EventCanceled, HookName::EventAttendanceDue, HookName::EventTeacherNeeded],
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
        $block = $this->app->make(CatalogueBlock::class)->block();
        $this->assertIsArray($block['permissions']);
        $this->assertIsArray($block['refusalCodes']);
        $this->assertIsArray($block['hooks']);

        foreach (array_keys(self::KEYS) as $key) {
            $this->assertArrayHasKey($key, $block['permissions']);
        }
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
