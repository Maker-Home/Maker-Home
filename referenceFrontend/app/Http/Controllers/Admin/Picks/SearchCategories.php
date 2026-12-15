<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\ApiPool;
use App\ApiClient\CategoryHeading;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/categories`: the session categories whose name holds the words searched for, for a line
 * of pills that adds one (a program's Categories, docs/design.md EVT-1): one page of listCategories,
 * the largest the API gives, searched by name here, since the list takes no words ({@see PickSearch}).
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchCategories
{
    /** The most categories read: the largest page the API gives. */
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
        return $this->search->page($request, 'Add a category', ['listCategories'], function (string $words): array|Refusal {
            $listed = $this->pool->listCategories(limit: self::PAGE)->answer();
            if ($listed instanceof Refusal) {
                return $listed;
            }

            return PickSearch::matching(array_map(static fn (CategoryHeading $category): array => ['id' => $category->id, 'name' => $category->name, 'type' => null], $listed->items), $words);
        }, 'listCategories');
    }
}
