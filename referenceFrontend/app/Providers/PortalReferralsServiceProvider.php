<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The member's Referrals page (docs/design.md REF-1, REF-4), at `/portal/referrals`
 * (routes/web/portalReferrals.php), as an entry of the member's menu along the bar, at Billing's position,
 * where its name sorts after Billing and the family account. It is offered only while the organization
 * offers referrals, as readOrganization answers it, which every page reads once; while it does not, the
 * entry does not apply and is left out. For a person the read of who is calling does not give the
 * permission for their own referrals, the entry is drawn disabled with the kit's sentence.
 */
final class PortalReferralsServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: beside Billing and the family account, which sort before it. */
    public const int PORTAL_POSITION = PaymentsServiceProvider::PORTAL_POSITION;

    /**
     * Add the page to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Referrals', 'portal.referrals', self::PORTAL_POSITION, $this->offered(...), permission: PermissionKey::MembersReferralOwn));
        });
    }

    /**
     * Whether the page applies: the organization offers referrals now, as readOrganization answers it.
     *
     * @param  PortalPerson  $person  Who is signed in; the answer is the organization's, the same for everyone.
     */
    public function offered(PortalPerson $person): bool
    {
        return $this->app->make(OrganizationTime::class)->organization()?->referralsOn === true;
    }
}
