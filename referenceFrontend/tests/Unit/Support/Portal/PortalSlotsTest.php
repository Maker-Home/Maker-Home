<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\Support\Portal\PortalSlots;
use PHPUnit\Framework\TestCase;

/**
 * The portal's slots: cards and banners stand by position then name, none may be added twice, and first cards are kept
 * apart from the other cards and in order.
 */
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

    public function test_first_cards_are_kept_apart_from_the_other_cards_and_in_order(): void
    {
        $slots = new PortalSlots;
        $slots->addCard('portal.registrations.card', 20);
        $slots->addFirstCard('portal.teaching.homeCard', 19);
        $slots->addFirstCard('portal.home.utilities', 18);

        $this->assertSame(['portal.home.utilities', 'portal.teaching.homeCard'], $slots->firstCards());
        $this->assertSame(['portal.registrations.card'], $slots->cards());
    }

    public function test_a_view_is_not_both_a_first_card_and_a_card(): void
    {
        $slots = new PortalSlots;
        $slots->addFirstCard('portal.home.utilities', 18);

        $this->expectException(\LogicException::class);
        $slots->addCard('portal.home.utilities', 30);
    }
}
