<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Messages\MessagesList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens of the messages sent (docs/design.md MSG-8, ADM-1): the Messages page and a message's window,
 * in routes/web/adminMessages.php. The menu offers the Messages page in the Communications group, right after the
 * notifications, drawn disabled for a person who may not list every message, and the list registers its
 * declaration.
 */
final class AdminMessagesServiceProvider extends ServiceProvider
{
    /** Where the Messages page stands in its group: right after the notifications. */
    public const int POSITION = 81;

    /**
     * Add the Messages page to the menu, and register its list.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Messages', MessagesList::ROUTE, self::POSITION, MessagesList::OPERATION))->in(AdminMenuGroup::Communications));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(MessagesList::declaration());
        });
    }
}
