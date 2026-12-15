<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\ApiPool;
use App\ApiClient\Document;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/agreements`: the agreements, the documents that must be signed, whose title holds the
 * words searched for, for a line of pills that adds one (a program's Agreements required, docs/design.md
 * EVT-1, CNT-7): one page of listDocuments that sign, the largest the API gives, without the deleted ones,
 * searched by title here, since the list takes no words ({@see PickSearch}).
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchAgreements
{
    /** The most documents read: the largest page the API gives. */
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
        return $this->search->page($request, 'Add an agreement', ['listDocuments'], function (string $words): array|Refusal {
            $listed = $this->pool->listDocuments(signing: true, limit: self::PAGE)->answer();
            if ($listed instanceof Refusal) {
                return $listed;
            }
            $agreements = array_values(array_filter($listed->items, static fn (Document $document): bool => $document->retiredAt === null && $document->signing !== null));

            return PickSearch::matching(array_map(static fn (Document $document): array => ['id' => $document->id, 'name' => $document->title, 'type' => null], $agreements), $words);
        }, 'listDocuments');
    }
}
