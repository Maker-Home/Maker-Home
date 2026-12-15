<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\Enums\PageReason;
use App\Services\Admin\Closures\ClosurePages;
use App\Support\Admin\Closures\ClosureDraft;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/closures/new/review`: the last of the pages that declare a closure (docs/design.md
 * EVT-27), the check of what is about to happen, whose one form carries a new idempotency key and
 * sends the declaration ({@see ClosurePages}). Nothing is declared here.
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class ReviewClosure
{
    /**
     * @param  ClosurePages  $pages  The pages that declare a closure.
     * @param  IdempotencyKeys  $keys  The form's key.
     */
    public function __construct(private ClosurePages $pages, private IdempotencyKeys $keys) {}

    /**
     * The page.
     *
     * @param  Request  $request  The sessions' form, with what the pages took.
     */
    public function __invoke(Request $request): Response
    {
        return $this->pages->review(ClosureDraft::from($request), $this->keys->forForm($request, ClosurePages::FORM));
    }
}
