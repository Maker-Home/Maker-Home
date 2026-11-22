<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\PermissionKey;
use App\Enums\PortalMenuPlace;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalPerson;

/**
 * One entry of the member's menu: what it says, the route it opens, where it stands, its place (the bar,
 * a group of the bar, or the account menu), and, for a page that is for some people only, the question
 * that offers it (docs/design.md section 12, POR-15). The question reads the signed-in person as the API
 * answers them ({@see PortalPerson}) and decides nothing the API does not: the page itself still asks the
 * API, which refuses what the person may not.
 *
 * An entry whose page asks a permission names it, and a person who does not hold it, as the read of who is
 * calling says, finds the entry drawn disabled with the kit's sentence, never left out
 * (docs/codingStandards.md, Pages).
 */
final readonly class PortalMenuEntry
{
    /**
     * @param  string  $label  What the menu says, in the project's words.
     * @param  string  $routeName  The named route it opens, which takes no parameters. The entry is
     *                             marked as the page shown on that route and on every route named under it
     *                             (`portal.profile` and `portal.profile.child`).
     * @param  int  $position  Where it stands in its place: lower first, and entries at one position by label.
     * @param  ?\Closure(PortalPerson): bool  $offeredWhen  Whether the page is for the person; null for a
     *                                                      page offered to everyone signed in.
     * @param  PortalMenuPlace  $place  Where it stands: the bar by itself unless it says otherwise ({@see in()}).
     * @param  PermissionKey|list<PermissionKey>|null  $permission  The permission its page asks, without which it is drawn
     *                                                              disabled, or several, any one of which opens it, however
     *                                                              limited; null for none.
     * @param  list<string>  $alsoMarks  The names of other routes, each with every route named under it, whose
     *                                   pages stand under this entry's page and mark it too (`portal.teaching`
     *                                   under Classes).
     */
    public function __construct(
        public string $label,
        public string $routeName,
        public int $position,
        public ?\Closure $offeredWhen = null,
        public PortalMenuPlace $place = PortalMenuPlace::Bar,
        public PermissionKey|array|null $permission = null,
        public array $alsoMarks = [],
    ) {}

    /**
     * The same entry, in another place: a group of the bar or the account menu.
     *
     * @param  PortalMenuPlace  $place  Its place.
     */
    public function in(PortalMenuPlace $place): self
    {
        return new self($this->label, $this->routeName, $this->position, $this->offeredWhen, $place, $this->permission, $this->alsoMarks);
    }

    /**
     * Whether the entry is drawn disabled for the signed-in person: its page asks a permission the read of
     * who is calling does not list for them, or several, none of which it lists.
     *
     * @param  CurrentPerson  $caller  Who is signed in, and what the API says they may do.
     */
    public function isDisabledFor(CurrentPerson $caller): bool
    {
        if ($this->permission === null) {
            return false;
        }
        foreach (is_array($this->permission) ? $this->permission : [$this->permission] as $permission) {
            if ($caller->holds($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the entry is offered to the signed-in person.
     *
     * @param  PortalPerson  $person  Who is signed in, as the API answers.
     */
    public function isOfferedTo(PortalPerson $person): bool
    {
        return $this->offeredWhen === null || ($this->offeredWhen)($person) === true;
    }

    /**
     * Whether the entry is offered to anyone signed in, so the offline page, which asks the API nothing,
     * may draw it.
     */
    public function isForEveryone(): bool
    {
        return $this->offeredWhen === null;
    }

    /**
     * The route names the entry is marked on, as Laravel's `routeIs()` takes them.
     *
     * @return list<string>
     */
    public function marksRoutes(): array
    {
        $marks = [];
        foreach ([$this->routeName, ...$this->alsoMarks] as $routeName) {
            $marks[] = $routeName;
            $marks[] = $routeName.'.*';
        }

        return $marks;
    }
}
