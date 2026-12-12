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
 * `GET /admin/store/recurring/{recurringItemId}`: one recurring item, a page under the record head with no
 * field of its own (docs/design.md SVC-4, SVC-8, ADM-1, D317, readRecurringItem): who holds it and who pays,
 * the item and how often it is charged, its unit, where it stands, the day it began, its last paid day, what
 * comes next, whether its first term was given without charge and why. Opened from its item's list of
 * recurring items, its head steps through that list as it was filtered ({@see ItemRecurringList}, with
 * readRecurringItemNeighbors asked once the recurring item is given), which the server answers only to a
 * caller who sees every holder's account and name, anyone else being given Back alone; opened from another page
 * of the admin screens, as a person's or a payer's, Back alone leads there ({@see OpenedFrom}); opened any
 * other way, Back alone leads to its item. One call, a second where its unit waits to be emptied: the unit's
 * read (readItemUnit), whose version tag "Unit is empty" sends back ({@see RecordTags}), and the neighbors.
 *
 * A recurring item that still runs has End, or Stop for a donation, where Save would stand, working where the
 * item says the person may end it and drawn disabled where not; one that has ended or expired with its unit
 * not yet emptied has "Unit is empty" there instead, drawn disabled where they may not manage units, with an
 * idempotency key ({@see IdempotencyKeys}).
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
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of a form left.
     * @param  string  $recurringItemId  The recurring item's id, from the path.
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
