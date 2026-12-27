<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Pricing\TaxClass;
use App\Models\Pricing\TaxClass as TaxClassRecord;
use App\Services\Pricing\TaxTable;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the tax classes (PAY-66, PAY-72): each class, by its key, with whether its lines are taxed, on whose
 * advice it was set and every rate of its taxes. The admin's page of the tax table and the forms that choose
 * a class read it when they open. Whoever reads the tax table reads it. The rates of a page are read in one
 * statement however many classes it holds.
 */
final readonly class ListTaxClasses
{
    /**
     * @param  TaxTable  $table  The tax table.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private TaxTable $table,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the classes.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<TaxClass>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        /** @var Page<TaxClassRecord>|Refusal $page */
        $page = $this->pager->page($this->table->classQuery(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $rates = $this->table->ratesOfEach($page->items);

        return $page->withItems(array_map(static fn (TaxClassRecord $class): TaxClass => TaxClass::of($class, $rates[$class->id] ?? []), $page->items));
    }
}
