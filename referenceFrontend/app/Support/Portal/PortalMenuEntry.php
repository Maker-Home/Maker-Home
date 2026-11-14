<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Services\Portal\PortalPerson;

/**
 * One entry of the portal's menu: what it says, the route it opens, where it stands, and, for a page that
 * is for some people only, the question that offers it (docs/design.md section 12, POR-15). The question
 * reads the signed-in person as the API answers them ({@see PortalPerson}) and decides nothing the API
 * does not: the page itself still asks the API, which refuses what the person may not.
 */
final readonly class PortalMenuEntry
{
    /**
     * @param  string  $label  What the menu says, in the project's words.
     * @param  string  $routeName  The named route it opens, which takes no parameters. The entry is
     *                             marked as the page shown on that route and on every route named under it
     *                             (`portal.profile` and `portal.profile.child`).
     * @param  int  $position  Where it stands: lower first, and entries at one position by label.
     * @param  ?\Closure(PortalPerson): bool  $offeredWhen  Whether the page is for the person; null for a
     *                                                      page offered to everyone signed in.
     */
    public function __construct(
        public string $label,
        public string $routeName,
        public int $position,
        public ?\Closure $offeredWhen = null,
    ) {}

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
     * The route names the entry is marked on, as Laravel's `routeIs()` takes them.
     *
     * @return list<string>
     */
    public function marksRoutes(): array
    {
        return [$this->routeName, $this->routeName.'.*'];
    }
}
