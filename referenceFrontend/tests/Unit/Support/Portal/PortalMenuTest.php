<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\ApiClient\ApiClient;
use App\Enums\PortalMenuPlace;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use App\Support\Portal\PortalMenuGroup;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedClock;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;
use Tests\Support\ScriptedApiTransport;

final class PortalMenuTest extends TestCase
{
    public function test_entries_stand_by_position_and_then_by_label(): void
    {
        $menu = new PortalMenu;
        $menu->add(new PortalMenuEntry('Security', 'portal.security', 90));
        $menu->add(new PortalMenuEntry('Profile', 'portal.profile', 10));
        $menu->add(new PortalMenuEntry('Children', 'portal.children', 10));
        $menu->add(new PortalMenuEntry('Home', 'portal.home', 0));

        $this->assertSame(['Home', 'Children', 'Profile', 'Security'], array_map(static fn (PortalMenuEntry $entry): string => $entry->label, $menu->entries()));
    }

    public function test_two_entries_may_not_open_one_route(): void
    {
        $menu = new PortalMenu;
        $menu->add(new PortalMenuEntry('Profile', 'portal.profile', 10));

        $this->expectException(\LogicException::class);
        $menu->add(new PortalMenuEntry('Profile again', 'portal.profile', 20));
    }

    public function test_an_entry_with_a_question_is_offered_only_when_it_answers_yes(): void
    {
        $menu = new PortalMenu;
        $menu->add(new PortalMenuEntry('Home', 'portal.home', 0));
        $menu->add(new PortalMenuEntry('Children', 'portal.children', 15, static fn (PortalPerson $person): bool => $person->children() !== []));
        $menu->add(new PortalMenuEntry('Everyone', 'portal.everyone', 20, static fn (PortalPerson $person): bool => true));

        $this->assertSame(['Home', 'Everyone'], array_map(static fn (PortalMenuEntry $entry): string => $entry->label, $menu->entriesFor(self::nobody())));
    }

    public function test_an_entry_is_marked_on_its_route_and_every_route_under_it(): void
    {
        $this->assertSame(['portal.profile', 'portal.profile.*'], (new PortalMenuEntry('Profile', 'portal.profile', 10))->marksRoutes());
    }

    public function test_an_entry_stands_along_the_bar_unless_it_names_another_place(): void
    {
        $entry = new PortalMenuEntry('Profile', 'portal.profile', 10);

        $this->assertSame(PortalMenuPlace::Bar, $entry->place);
        $placed = $entry->in(PortalMenuPlace::Account);
        $this->assertSame(PortalMenuPlace::Account, $placed->place);
        $this->assertSame(['Profile', 'portal.profile', 10], [$placed->label, $placed->routeName, $placed->position]);
        $this->assertSame(PortalMenuPlace::Bar, $entry->place, 'Placing an entry leaves the first as it was.');
    }

    public function test_the_bar_holds_its_entries_and_its_groups_at_their_positions_and_the_account_menu_its_own(): void
    {
        $menu = new PortalMenu;
        $menu->add(new PortalMenuEntry('Home', 'portal.home', 0));
        $menu->add(new PortalMenuEntry('Badge', 'portal.badge', 40));
        $menu->add(new PortalMenuEntry('Classes and events', 'events', 20));
        $menu->add((new PortalMenuEntry('Account', 'portal.account', 20))->in(PortalMenuPlace::Membership));
        $menu->add((new PortalMenuEntry('Membership', 'portal.membership', 10))->in(PortalMenuPlace::Membership));
        $menu->add((new PortalMenuEntry('Directory', 'portal.directory', 10))->in(PortalMenuPlace::Community));
        $menu->add((new PortalMenuEntry('Pages', 'portal.pages', 20))->in(PortalMenuPlace::Community));
        $menu->add((new PortalMenuEntry('Preferences', 'portal.preferences', 30))->in(PortalMenuPlace::Account));
        $menu->add((new PortalMenuEntry('Profile', 'portal.profile', 10))->in(PortalMenuPlace::Account));

        $person = self::nobody();

        $this->assertSame(
            ['Home', 'Classes and events', 'Membership: Membership, Account', 'Badge', 'Community: Directory, Pages'],
            array_map(self::shown(...), $menu->barFor($person)),
        );
        $this->assertSame(['Profile', 'Preferences'], array_map(static fn (PortalMenuEntry $entry): string => $entry->label, $menu->accountFor($person)));
    }

    public function test_a_group_that_offers_one_entry_is_that_entry_alone_and_one_that_offers_none_is_left_out(): void
    {
        $menu = new PortalMenu;
        $menu->add(new PortalMenuEntry('Home', 'portal.home', 0));
        $menu->add((new PortalMenuEntry('Membership', 'portal.membership', 10))->in(PortalMenuPlace::Membership));
        $menu->add((new PortalMenuEntry('Household', 'portal.household', 20, static fn (PortalPerson $person): bool => $person->children() !== []))->in(PortalMenuPlace::Membership));
        $menu->add((new PortalMenuEntry('Directory', 'portal.directory', 10, static fn (PortalPerson $person): bool => false))->in(PortalMenuPlace::Community));

        $bar = $menu->barFor(self::nobody());

        $this->assertSame(['Home', 'Membership'], array_map(self::shown(...), $bar));
        $this->assertInstanceOf(PortalMenuEntry::class, $bar[1]);
    }

    public function test_the_offline_page_is_given_only_the_entries_offered_to_everyone_and_no_question_is_asked(): void
    {
        $menu = new PortalMenu;
        $menu->add(new PortalMenuEntry('Home', 'portal.home', 0));
        $menu->add(new PortalMenuEntry('Children', 'portal.children', 15, static fn (PortalPerson $person): bool => throw new \LogicException('The offline page asks nothing.')));
        $menu->add((new PortalMenuEntry('Profile', 'portal.profile', 10))->in(PortalMenuPlace::Account));

        $this->assertSame(['Home'], array_map(self::shown(...), $menu->barFor(null)));
        $this->assertSame(['Home', 'Profile'], array_map(static fn (PortalMenuEntry $entry): string => $entry->label, $menu->entriesFor(null)));
    }

    public function test_a_group_has_a_heading_and_a_position_and_no_other_place_does(): void
    {
        $this->assertSame(['Membership', 30], [PortalMenuPlace::Membership->heading(), PortalMenuPlace::Membership->position()]);
        $this->assertSame(['Community', 60], [PortalMenuPlace::Community->heading(), PortalMenuPlace::Community->position()]);
        $this->assertFalse(PortalMenuPlace::Bar->isGroup());
        $this->assertFalse(PortalMenuPlace::Account->isGroup());
        $this->expectException(\LogicException::class);
        PortalMenuPlace::Account->heading();
    }

    public function test_a_group_is_marked_on_the_routes_of_each_of_its_entries(): void
    {
        $group = new PortalMenuGroup(PortalMenuPlace::Membership, [new PortalMenuEntry('Membership', 'portal.membership', 10), new PortalMenuEntry('Account', 'portal.account', 20)]);

        $this->assertSame(['portal.membership', 'portal.membership.*', 'portal.account', 'portal.account.*'], $group->marksRoutes());
        $this->assertSame('Membership', $group->heading());
    }

    /**
     * What one item of the bar shows, for a test to compare: an entry's words, or a group's heading and
     * its entries' words.
     *
     * @param  PortalMenuEntry|PortalMenuGroup  $item  The item.
     */
    private static function shown(PortalMenuEntry|PortalMenuGroup $item): string
    {
        if ($item instanceof PortalMenuEntry) {
            return $item->label;
        }

        return $item->heading().': '.implode(', ', array_map(static fn (PortalMenuEntry $entry): string => $entry->label, $item->entries));
    }

    /**
     * Nobody signed in, as the portal reads them: no record and no children.
     */
    private static function nobody(): PortalPerson
    {
        $session = new SignedInSession(new MemorySignInStore, new FakeAuthorizationServer, new FixedClock(CarbonImmutable::now()));
        $api = new ApiClient(new ScriptedApiTransport);

        return new PortalPerson($api, new CurrentPerson($api, $session, new MemoryLogger), $session, new MemoryLogger);
    }
}
