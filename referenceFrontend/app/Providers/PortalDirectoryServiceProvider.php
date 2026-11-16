<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\CurrentToken;
use App\ApiClient\PermissionKey;
use App\Enums\PortalMenuPlace;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The member directory (docs/design.md POR-14, DIR-1 to DIR-3), at `/portal/directory`
 * (routes/web/portalDirectory.php), as an entry of the bar's group of what members share, offered only to
 * a person the read of who is calling says may search it: a member in good standing or grace holds that
 * by their standing (DIR-2). The page asks the API again, which refuses anyone else.
 */
final class PortalDirectoryServiceProvider extends ServiceProvider
{
    /** Where the page stands in the group: first. */
    public const int COMMUNITY_POSITION = 10;

    /**
     * Add the page to the member's menu, for a person who may search it.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add((new PortalMenuEntry('Directory', 'portal.directory', self::COMMUNITY_POSITION, self::maySearch(...)))->in(PortalMenuPlace::Community));
        });
    }

    /**
     * Whether the signed-in person may search the directory, as the read of who is calling says.
     *
     * @param  PortalPerson  $person  Who is signed in.
     */
    public static function maySearch(PortalPerson $person): bool
    {
        $token = $person->token();

        return $token instanceof CurrentToken && in_array(PermissionKey::MembersDirectorySearch->value, $token->permissionsHeld, true);
    }
}
