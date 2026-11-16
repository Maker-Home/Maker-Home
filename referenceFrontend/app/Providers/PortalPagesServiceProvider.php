<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\PortalMenuPlace;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The pages for members (docs/design.md POR-15), at `/portal/pages` (routes/web/portalPages.php), as an
 * entry of the bar's group of what members share, after the directory. It is offered to everyone signed
 * in: which pages each person may read is the API's to say, page by page, and the list shows them.
 */
final class PortalPagesServiceProvider extends ServiceProvider
{
    /** Where the page stands in the group: after the directory. */
    public const int COMMUNITY_POSITION = 20;

    /**
     * Add the list to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add((new PortalMenuEntry('Pages', 'portal.pages', self::COMMUNITY_POSITION))->in(PortalMenuPlace::Community));
        });
    }
}
