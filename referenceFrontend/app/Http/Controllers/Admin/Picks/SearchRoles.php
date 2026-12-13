<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\Enums\PageReason;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/roles`: the roles whose name holds the words searched for, for a line of pills that
 * adds one (a task list's Roles that handle it, docs/design.md QUE-3): one page of listRoles, the largest
 * the API gives, as the task list's settings read it, searched by name here, since the list takes no words
 * ({@see PickSearch}).
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchRoles
{
    /** The most roles read: the largest page the API gives. */
    private const int PAGE = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together, with the organization the shell draws.
     * @param  PickSearch  $search  The page.
     */
    public function __construct(
        private ApiPool $pool,
        private PickSearch $search,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words in its query.
     */
    public function __invoke(Request $request): Response
    {
        return $this->search->page($request, 'Add a role', ['listRoles'], function (string $words): array|Refusal {
            $listed = $this->pool->listRoles(null, self::PAGE)->answer();
            if ($listed instanceof Refusal) {
                return $listed;
            }

            return PickSearch::matching(array_map(static fn (Role $role): array => ['id' => $role->id, 'name' => $role->name, 'type' => null], $listed->items), $words);
        }, 'listRoles');
    }
}
