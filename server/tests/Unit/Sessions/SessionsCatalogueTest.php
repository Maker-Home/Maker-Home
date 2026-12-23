<?php

declare(strict_types=1);

namespace Tests\Unit\Sessions;

use App\Enums\Catalogue\HookArea;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Sessions\AgeLine;
use App\Services\Contract\CatalogueBlock;
use App\Support\Api\RefusalResponse;
use App\Support\Contract\ContractFrame;
use App\Support\Permissions\GrantedPermissions;
use Tests\TestCase;

/**
 * The values the first slice of sessions adds to the catalogues (PRM-1, PRM-2, API-10,
 * `docs/reference/pluginsAndHooks.md`, AGE-4), each whole: where it sits, the status it answers with and what it means.
 */
final class SessionsCatalogueTest extends TestCase
{
    /** @var array<string, int> Each refusal code the slice adds, with its status. */
    private const array REFUSALS = [
        'areaClash' => 409,
        'sessionCanceled' => 409,
        'sessionEnded' => 409,
        'sessionIncomplete' => 422,
        'ageBandUnknown' => 422,
        'privateNotPublished' => 422,
    ];

    /** @var list<string> The tags the slice adds, in the contract's order. */
    private const array TAGS = ['categories', 'programs', 'sessions', 'calendar'];

    public function test_reading_an_event_or_a_program_through_its_audience_is_a_mine_key_no_role_holds(): void
    {
        $this->assertSame([Relationship::Audience], Permission::EventsSessionMineView->builtInRelationships());
        $this->assertSame([Relationship::Audience], Permission::EventsProgramMineView->builtInRelationships(), 'A person reads the programs they can come to.');
        $this->assertFalse(Permission::EventsSessionMineView->isGrantable());
        $this->assertNotContains(Permission::EventsSessionMineView, GrantedPermissions::listGrantableToRoles());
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
            [HookName::SessionPublished, HookName::SessionChanged, HookName::SessionCanceled, HookName::SessionAttendanceDue, HookName::SessionAttendanceSubmitted, HookName::SessionTeacherNeeded],
            array_values(array_filter(HookName::cases(), static fn (HookName $hook): bool => $hook->area() === HookArea::Events && str_starts_with($hook->value, 'session.'))),
        );
        $this->assertSame(['session.published', 'session.changed', 'session.canceled', 'session.attendanceDue'], [HookName::SessionPublished->value, HookName::SessionChanged->value, HookName::SessionCanceled->value, HookName::SessionAttendanceDue->value]);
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
        $this->assertSame(['area' => 'events'], array_intersect_key((array) ($block['hooks']['session.changed'] ?? []), ['area' => true]));
    }

    public function test_every_age_line_says_what_it_allows(): void
    {
        $this->assertSame(['alone', 'withGuardian', 'notAtAll'], array_map(static fn (AgeLine $line): string => $line->value, AgeLine::cases()));
        foreach (AgeLine::cases() as $line) {
            $this->assertNotFalse((new \ReflectionEnumBackedCase(AgeLine::class, $line->name))->getDocComment(), $line->value);
        }
    }
}
