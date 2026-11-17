<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\Support\Portal\PortalSlots;
use PHPUnit\Framework\TestCase;

final class PortalSlotsTest extends TestCase
{
    public function test_cards_and_banners_stand_by_position_and_then_by_name(): void
    {
        $slots = new PortalSlots;
        $slots->addCard('portal.items.card', 30);
        $slots->addCard('portal.registrations.card', 20);
        $slots->addCard('portal.donations.card', 30);
        $slots->addBanner('portal.payments.banner', 10);

        $this->assertSame(['portal.registrations.card', 'portal.donations.card', 'portal.items.card'], $slots->cards());
        $this->assertSame(['portal.payments.banner'], $slots->banners());
    }

    public function test_nothing_added_draws_nothing(): void
    {
        $this->assertSame([], (new PortalSlots)->cards());
        $this->assertSame([], (new PortalSlots)->banners());
    }

    public function test_a_card_may_not_be_added_twice(): void
    {
        $slots = new PortalSlots;
        $slots->addCard('portal.registrations.card', 20);

        $this->expectException(\LogicException::class);
        $slots->addCard('portal.registrations.card', 30);
    }

    public function test_a_banner_may_not_be_added_twice(): void
    {
        $slots = new PortalSlots;
        $slots->addBanner('portal.payments.banner', 10);

        $this->expectException(\LogicException::class);
        $slots->addBanner('portal.payments.banner', 20);
    }
}
