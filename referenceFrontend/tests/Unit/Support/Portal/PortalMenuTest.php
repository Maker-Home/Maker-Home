<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\ApiClient\ApiClient;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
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
