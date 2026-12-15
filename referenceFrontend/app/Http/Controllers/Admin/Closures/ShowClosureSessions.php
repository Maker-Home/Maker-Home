<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\Enums\PageReason;
use App\Services\Admin\Closures\ClosurePages;
use App\Support\Admin\Closures\ClosureDraft;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/closures/new/sessions`: the second of the pages that declare a closure (docs/design.md
 * EVT-27), the sessions of the period with a choice for each, drawn from the period's form, from a set-all
 * button, which draws it again with every row set, or from Back on the check. Nothing is sent to the
 * server but the reads ({@see ClosurePages}).
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class ShowClosureSessions
{
    /**
     * @param  ClosurePages  $pages  The pages that declare a closure.
     */
    public function __construct(private ClosurePages $pages) {}

    /**
     * The page.
     *
     * @param  Request  $request  The form, with what the pages before took.
     */
    public function __invoke(Request $request): Response
    {
        return $this->pages->sessions(ClosureDraft::from($request), ClosureDraft::allChosen($request));
    }
}
