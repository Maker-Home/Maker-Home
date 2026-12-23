<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\ItemUnitHolding;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ItemWords;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/recurring/{recurringItemId}`: a recurring item's page, under the record head with no
 * field of its own (SVC-4, SVC-8, ADM-1).
 *
 * Opened from its item's list, the head steps through that list as it was filtered
 * ({@see ItemRecurringList}), which the server answers only to a caller who sees every holder's account and
 * name; opened from another page, Back alone leads there ({@see OpenedFrom}), and otherwise to its item.
 * Where Save would stand: End, or Stop for a donation, working where the item says the person may end it; or,
 * once it has ended or expired with its unit still to be emptied, "Unit is empty", which sends the unit's own
 * version tag ({@see RecordTags}).
 */
final readonly class ShowRecurringItem
{
    /** The page's title, where its item's name is not given. */
    public const string TITLE = 'Recurring item';

    /** The head of the page, a part of it. */
    public const string HEAD = 'recurringHead';

    /** The parts an act redraws (public/assets/parts.js): the head, whose act it changes, and the facts. */
    public const string WHOLE = self::HEAD.' recurringFacts';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key the form that frees the unit sends.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The item's page, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private IdempotencyKeys $keys,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page it was opened from and what the last sending of a form left.
     */
    public function __invoke(Request $request, string $recurringItemId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $holding = $this->pool->readRecurringItem($recurringItemId)->answer();
        if ($holding instanceof Refusal) {
            return $this->pages->refusedPage($holding, 'readRecurringItem', self::TITLE);
        }
        // The neighbors are read once the recurring item is given, and only where its item's list opened it.
        $steps = $this->stepping->steps($request, ItemRecurringList::ROUTE, ItemRecurringList::OPERATION, $recurringItemId, 'admin.store.recurring', 'recurringItemId')
            ?? OpenedFrom::backAlone($request, $this->urls->route('admin.store.show', ['itemId' => $holding->item->id]), $holding->item->name);
        $unit = $holding->unit !== null && ItemWords::waitsToBeEmptied($holding) ? $this->pool->readItemUnit($holding->unit->id)->answer() : null;

        return new Response($this->views->make('admin.store.recurringItem', [
            'holding' => $holding,
            'steps' => $steps,
            'kept' => OpenedFrom::kept($request),
            'emptyKey' => $this->keys->forForm($request, ConfirmUnitEmpty::FORM),
            'unitTag' => $unit instanceof ItemUnitHolding ? $unit->etag : null,
        ])->render());
    }
}
