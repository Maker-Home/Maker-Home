<?php

declare(strict_types=1);

namespace Tests\Unit\Activity;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityKind;
use App\Enums\Catalogue\Permission;
use App\Services\Activity\ActivitySources;
use PHPUnit\Framework\TestCase;
use Tests\Support\Activity\FakeActivitySource;

/**
 * The registry of the kinds of activity (docs/design.md ADM-2, R525): one source a kind, refused twice;
 * the kinds in the order of the enum, whatever order the parts added them in; a source made once, the
 * first time its kind is asked, and refused when it gives another kind than it was added under.
 */
final class ActivitySourcesTest extends TestCase
{
    public function test_the_kinds_come_in_the_order_of_the_enum_whatever_order_they_were_added_in(): void
    {
        $sources = new ActivitySources;
        $sources->add(ActivityKind::Change, static fn (): ActivitySource => new FakeActivitySource(ActivityKind::Change, Permission::SystemAuditView));
        $sources->add(ActivityKind::Scan, static fn (): ActivitySource => new FakeActivitySource(ActivityKind::Scan, Permission::AccessRecordView, true));

        $this->assertSame([ActivityKind::Scan, ActivityKind::Change], $sources->kinds());
    }

    public function test_none_are_offered_while_no_part_has_added_one(): void
    {
        $this->assertSame([], (new ActivitySources)->kinds());
    }

    public function test_a_kind_added_twice_is_refused(): void
    {
        $sources = new ActivitySources;
        $sources->add(ActivityKind::Message, static fn (): ActivitySource => new FakeActivitySource(ActivityKind::Message, Permission::MessagesRecordView));

        $this->expectException(\LogicException::class);
        $sources->add(ActivityKind::Message, static fn (): ActivitySource => new FakeActivitySource(ActivityKind::Message, Permission::MessagesRecordView));
    }

    public function test_a_source_is_made_once_and_only_when_its_kind_is_asked(): void
    {
        $made = 0;
        $sources = new ActivitySources;
        $sources->add(ActivityKind::Payment, static function () use (&$made): ActivitySource {
            $made++;

            return new FakeActivitySource(ActivityKind::Payment, Permission::MoneyPaymentView);
        });
        $this->assertSame(0, $made, 'Nothing is made when a part adds its source.');

        $first = $sources->sourceOf(ActivityKind::Payment);
        $second = $sources->sourceOf(ActivityKind::Payment);

        $this->assertSame(1, $made);
        $this->assertSame($first, $second);
        $this->assertSame(ActivityKind::Payment, $first->kind());
    }

    public function test_a_source_that_gives_another_kind_than_it_was_added_under_is_refused(): void
    {
        $sources = new ActivitySources;
        $sources->add(ActivityKind::Invoice, static fn (): ActivitySource => new FakeActivitySource(ActivityKind::Payment, Permission::MoneyPaymentView));

        $this->expectException(\LogicException::class);
        $sources->sourceOf(ActivityKind::Invoice);
    }

    public function test_a_kind_with_no_source_is_refused_when_asked(): void
    {
        $this->expectException(\LogicException::class);
        (new ActivitySources)->sourceOf(ActivityKind::Agreement);
    }
}
