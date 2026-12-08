<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\EnvironmentName;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Developer group, one definition feeding two menus (docs/design.md ADM-20, section 5.4): the admin
 * menu's secondary group at its foot with every entry, those a permission offers drawn disabled without
 * it; the account menu's collapsed disclosure with only the entries that name no operation; and
 * Components only where the site serves the component page.
 */
final class DeveloperMenuTest extends AdminScreenTestCase
{
    public function test_the_admin_menu_draws_the_developer_group_last_grey_with_its_entries_in_order(): void
    {
        $this->signInHolding([]);

        $page = $this->get('/admin/apiDocumentation');

        self::assertAdminPage($page);
        $groups = self::document($page)->querySelectorAll('[data-testid="adminNavigation"] details.mh-menu__group');
        $last = $groups->item($groups->length - 1);
        $this->assertInstanceOf(Element::class, $last);
        $this->assertSame('menuGroup-developer', $last->getAttribute('data-testid'), 'Developer is the last group of the menu.');
        $this->assertSame('Developer', $last->querySelector('.mh-menu__heading')?->textContent);
        $this->assertTrue($last->classList->contains('mh-menu__group--secondary'), 'It is drawn as a secondary group, grey.');
        $this->assertTrue($last->hasAttribute('open'), 'It holds the page shown, so it is open.');
        $this->assertSame(['API documentation', 'API keys', 'Apps', 'Webhooks', 'Personal access tokens', 'Components'], self::labels($last));
        foreach (['API keys', 'Apps', 'Webhooks'] as $label) {
            self::assertMenuDisables($page, $label);
        }
        $this->assertNotNull($last->querySelector('a[href="'.route('portal.security').'#tokensTitle"]'), 'Personal access tokens opens the card of the person\'s tokens.');
        $this->assertNotNull($last->querySelector('a[href="'.route('kit.components').'"]'));
    }

    public function test_the_account_menu_on_the_public_side_holds_the_developer_disclosure_collapsed_with_three_entries(): void
    {
        $this->signInHolding([]);

        $page = $this->get('/noSuchPage/at/all');

        $page->assertNotFound()->assertSee('data-testid="publicNavigation"', false);
        $menu = self::document($page)->querySelector('[data-testid="accountMenu"]');
        $this->assertInstanceOf(Element::class, $menu);
        $group = $menu->querySelector('details[data-testid="accountDeveloper"]');
        $this->assertInstanceOf(Element::class, $group);
        $this->assertTrue($group->hasAttribute('data-mh-closes-on-load'), 'With script it closes as the page loads, and opens only on a press.');
        $this->assertTrue($group->hasAttribute('open'), 'With script off it is open.');
        $this->assertSame('Developer', trim((string) $group->querySelector('summary')?->textContent));
        $this->assertSame(['API documentation', 'Personal access tokens', 'Components'], self::labels($group));
        foreach (['API keys', 'Apps', 'Webhooks'] as $label) {
            $this->assertStringNotContainsString($label, (string) $menu->textContent, 'The account menu draws no entry a permission offers.');
        }
    }

    public function test_where_the_site_does_not_serve_the_component_page_neither_menu_has_components(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Production);
        $this->app->forgetInstance(AdminMenu::class);

        $entries = array_map(static fn (AdminMenuEntry $entry): string => $entry->label, array_values(array_filter(
            $this->app->make(AdminMenu::class)->entries(),
            static fn (AdminMenuEntry $entry): bool => $entry->shownIn() === AdminMenuGroup::Developer,
        )));
        $account = $this->blade('<x-account-menu />');

        $this->assertSame(['API documentation', 'API keys', 'Apps', 'Webhooks', 'Personal access tokens'], $entries);
        $account->assertSee('Personal access tokens')->assertDontSee('Components');
    }

    /**
     * A page read as the browser reads it.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    private static function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }

    /**
     * The words of each entry under an element, in order.
     *
     * @param  Element  $under  The group.
     * @return list<string>
     */
    private static function labels(Element $under): array
    {
        $labels = [];
        foreach ($under->querySelectorAll('.nav-link-title') as $title) {
            $labels[] = (string) $title->textContent;
        }

        return $labels;
    }
}
