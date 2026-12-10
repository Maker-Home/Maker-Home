<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\SignIn\SignInFlow;
use App\Support\Admin\AdminMenu;
use App\Support\Portal\PortalMenu;
use Illuminate\Routing\Router;
use Tests\TestCase;

/**
 * Where the admin shell, the member shell, the public shell and the two home pages meet, as the
 * application builds them from every part's service provider: each entry of both menus opens a route that
 * exists, a sign-in with no page asked for lands on the member's home, and the switch's two sides are the
 * two homes.
 */
final class MenusMeetTest extends TestCase
{
    public function test_every_entry_of_the_admin_menu_opens_a_route_that_exists(): void
    {
        $router = $this->app->make(Router::class);
        $entries = $this->app->make(AdminMenu::class)->entries();

        $this->assertNotEmpty($entries);
        foreach ($entries as $entry) {
            $this->assertTrue($router->has($entry->routeName), "The admin menu entry {$entry->label} opens {$entry->routeName}, a route that exists.");
        }
    }

    public function test_every_entry_of_the_members_menu_opens_a_route_that_exists(): void
    {
        $router = $this->app->make(Router::class);
        $entries = $this->app->make(PortalMenu::class)->entries();

        $labels = [];
        foreach ($entries as $entry) {
            $this->assertTrue($router->has($entry->routeName), "The member's menu entry {$entry->label} opens {$entry->routeName}, a route that exists.");
            $labels[] = $entry->label;
        }
        $this->assertSame(1, array_count_values($labels)['Home'], 'The home, which has the calendar, is in the member\'s menu once.');
        $this->assertNotContains('Classes and events', $labels, 'The home covers classes and events.');
    }

    public function test_a_sign_in_with_no_page_asked_for_lands_on_the_members_home_and_the_switch_leads_to_both_homes(): void
    {
        $this->assertSame(route('portal.home', [], false), SignInFlow::HOME);

        $switch = $this->blade('<x-feature::shell.area-switch area="member" />');
        $switch->assertSee('href="'.route('portal.home').'"', false);
        $switch->assertSee('href="'.route('admin.home').'"', false);
    }
}
