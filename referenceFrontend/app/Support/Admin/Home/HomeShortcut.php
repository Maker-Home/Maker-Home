<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

use App\ApiClient\PermissionKey;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * One shortcut of the admin's home (docs/design.md QUE-1, D262): what it says, the icon beside it, the
 * route it opens, where it stands, and the permission it works for: a person without it is drawn it
 * disabled. A shortcut to a form opens it in a modal, as the form's own list does. It is a link and asks the API nothing. A shortcut to a list kept to today is given today's day, in the organization's time zone, for
 * the route's query.
 *
 *     new HomeShortcut('Find a person', 'admin.people.index', 10, PermissionKey::MembersPersonList, 'search')
 */
final readonly class HomeShortcut
{
    /**
     * @param  string  $label  What it says.
     * @param  string  $routeName  The named route it opens.
     * @param  int  $position  Where it stands: lower first, and shortcuts at one position by label.
     * @param  PermissionKey  $permission  It works for a person the API says holds this, and is disabled for any other.
     * @param  string  $icon  An icon of resources/icons, beside the words.
     * @param  ?\Closure(string): array<string, string>  $query  The route's query, from today's day (`Y-m-d`); null for none.
     * @param  bool  $modal  Whether the route is a form's own page, which the shortcut opens in a modal over the home, as the list it belongs to does; its save goes where the form sends it.
     */
    public function __construct(
        public string $label,
        public string $routeName,
        public int $position,
        public PermissionKey $permission,
        public string $icon,
        public ?\Closure $query = null,
        public bool $modal = false,
    ) {}

    /**
     * Where it leads, on a day.
     *
     * @param  UrlGenerator  $urls  Makes the address.
     * @param  string  $today  Today, `Y-m-d`, in the organization's time zone.
     */
    public function href(UrlGenerator $urls, string $today): string
    {
        return $urls->route($this->routeName, $this->query === null ? [] : ($this->query)($today));
    }
}
