<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/people`: the people of the roll whose name or email address holds the words searched
 * for, for the line of pills that names who teaches a new session (docs/design.md EVT-11): the first of them as
 * listPeople answers its search, each by name.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchPeople
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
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
        return $this->search->page($request, 'Add an instructor', ['listPeople'], function (string $words): array|Refusal {
            $found = $this->pool->listPeople($words === '' ? null : $words, limit: PickSearch::MOST)->answer();
            if ($found instanceof Refusal) {
                return $found;
            }
            $people = [];
            foreach ($found->items as $person) {
                $people[] = ['id' => $person->id, 'name' => $person->displayName, 'type' => null];
            }

            return $people;
        }, 'listPeople');
    }
}
