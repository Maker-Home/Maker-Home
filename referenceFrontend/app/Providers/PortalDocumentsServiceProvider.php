<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\PortalMenuPlace;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The documents for members (docs/design.md POR-15, CNT-7), at `/portal/documents`
 * (routes/web/portalDocuments.php), as an entry of the bar's group of what members share. It is offered to
 * everyone signed in: which documents each person may read is the API's to say, document by document, and
 * the list shows them.
 */
final class PortalDocumentsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the group. */
    public const int COMMUNITY_POSITION = 20;

    /**
     * Add the list to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add((new PortalMenuEntry('Documents and links', 'portal.documents', self::COMMUNITY_POSITION))->in(PortalMenuPlace::Community));
        });
    }
}
