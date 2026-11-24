<?php

declare(strict_types=1);

namespace Tests\Unit\Activity;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Services\Activity\ActivitySources;
use PHPUnit\Framework\TestCase;
use Tests\Support\Activity\FakeActivitySource;

/**
 * The registry of the types of activity (docs/design.md ADM-2, R525): one source a type, refused twice;
 * the types in the order of the enum, whatever order the parts added them in; a source made once, the
 * first time its type is asked, and refused when it gives another type than it was added under.
 */
final class ActivitySourcesTest extends TestCase
{
    public function test_the_types_come_in_the_order_of_the_enum_whatever_order_they_were_added_in(): void
    {
        $sources = new ActivitySources;
        $sources->add(ActivityType::Change, static fn (): ActivitySource => new FakeActivitySource(ActivityType::Change, Permission::SystemAuditEntryView));
        $sources->add(ActivityType::Scan, static fn (): ActivitySource => new FakeActivitySource(ActivityType::Scan, Permission::AccessRecordView, true));

        $this->assertSame([ActivityType::Scan, ActivityType::Change], $sources->types());
    }

    public function test_none_are_offered_while_no_part_has_added_one(): void
    {
        $this->assertSame([], (new ActivitySources)->types());
    }

    public function test_a_type_added_twice_is_refused(): void
    {
        $sources = new ActivitySources;
        $sources->add(ActivityType::Message, static fn (): ActivitySource => new FakeActivitySource(ActivityType::Message, Permission::MessagesMessageView, Permission::MessagesMessageMineView));

        $this->expectException(\LogicException::class);
        $sources->add(ActivityType::Message, static fn (): ActivitySource => new FakeActivitySource(ActivityType::Message, Permission::MessagesMessageView, Permission::MessagesMessageMineView));
    }

    public function test_a_source_is_made_once_and_only_when_its_type_is_asked(): void
    {
        $made = 0;
        $sources = new ActivitySources;
        $sources->add(ActivityType::Payment, static function () use (&$made): ActivitySource {
            $made++;

            return new FakeActivitySource(ActivityType::Payment, Permission::MoneyPaymentView);
        });
        $this->assertSame(0, $made, 'Nothing is made when a part adds its source.');

        $first = $sources->sourceOf(ActivityType::Payment);
        $second = $sources->sourceOf(ActivityType::Payment);

        $this->assertSame(1, $made);
        $this->assertSame($first, $second);
        $this->assertSame(ActivityType::Payment, $first->type());
    }

    public function test_a_source_that_gives_another_type_than_it_was_added_under_is_refused(): void
    {
        $sources = new ActivitySources;
        $sources->add(ActivityType::Invoice, static fn (): ActivitySource => new FakeActivitySource(ActivityType::Payment, Permission::MoneyPaymentView));

        $this->expectException(\LogicException::class);
        $sources->sourceOf(ActivityType::Invoice);
    }

    public function test_a_type_with_no_source_is_refused_when_asked(): void
    {
        $this->expectException(\LogicException::class);
        (new ActivitySources)->sourceOf(ActivityType::Agreement);
    }
}
