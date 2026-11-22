<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\CurrentToken;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The family account (docs/design.md MEM-2, PRM-15), at `/portal/household`
 * (routes/web/portalHousehold.php), as an entry of the member's menu along the bar, just before Billing, at
 * Billing's position, where its name sorts first. It is offered
 * only to a person who is on a family account, as the token in use says, which every page of the member's
 * pages reads once, so the menu reads nothing more; the page still tells a person on none, who opens its address, that they are on none. The page
 * of one person on the account is reached from it and has no entry.
 */
final class PortalHouseholdServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: beside Billing, which its name sorts before. */
    public const int PORTAL_POSITION = PaymentsServiceProvider::PORTAL_POSITION;

    /**
     * Add the page to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Family account', 'portal.household', self::PORTAL_POSITION, self::onFamilyAccount(...)));
        });
    }

    /**
     * Whether the signed-in person is on a family account, as the token in use says when the page loads:
     * a person on none, or a token that could not be read, is not offered the page.
     *
     * @param  PortalPerson  $person  Who is signed in.
     */
    public static function onFamilyAccount(PortalPerson $person): bool
    {
        $token = $person->token();

        return $token instanceof CurrentToken && $token->onFamilyAccount;
    }
}
