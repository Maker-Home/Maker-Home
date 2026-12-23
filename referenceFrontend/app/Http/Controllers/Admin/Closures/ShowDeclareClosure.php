<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\Services\Admin\Closures\ClosurePages;
use App\Support\Admin\Closures\ClosureDraft;
use Illuminate\Http\Response;

/**
 * `GET /admin/closures/new`: the first of the three pages that declare a closure, the period, the reason and
 * the announcement, empty (EVT-27).
 */
final readonly class ShowDeclareClosure
{
    /**
     * @param  ClosurePages  $pages  The pages that declare a closure.
     */
    public function __construct(private ClosurePages $pages) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return $this->pages->period(new ClosureDraft);
    }
}
