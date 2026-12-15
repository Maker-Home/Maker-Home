<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Portal\StandardRosterScreen;
use App\Services\Portal\TeachingSessions;
use App\Support\Portal\RosterScreens;
use Illuminate\Support\ServiceProvider;

/**
 * Teaching (docs/design.md POR-12), whose pages stand at `/portal/teaching` (routes/web/portalTeaching.php)
 * under the page of classes, which holds what a person teaches and whose entry of the member's menu they
 * mark ({@see PortalClassesServiceProvider}): Roster among the home's Utilities, which opens a class's roster
 * (POR-22; resources/views/portal/home/utilities.blade.php); and the standard roster. The home holds no card
 * of the class a person teaches. A class's roster is reached from the page of classes and by Roster, and has
 * no entry; the standard roster is its screen for the roster type
 * `standard`, and for every type that has none ({@see RosterScreens}).
 */
final class PortalTeachingServiceProvider extends ServiceProvider
{
    /**
     * Bind the reader of what the person teaches for the request, so the home's Utilities reads today's
     * classes from the call the home asked, and add the standard roster's screen.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->scoped(TeachingSessions::class);
        $this->callAfterResolving(RosterScreens::class, static function (RosterScreens $screens): void {
            $screens->add(RosterScreens::STANDARD, StandardRosterScreen::class);
        });
    }
}
