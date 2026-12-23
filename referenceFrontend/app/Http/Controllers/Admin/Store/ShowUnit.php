<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\Item;
use App\ApiClient\Refusal;
use App\ApiClient\UnitState;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/units/{itemUnitId}`: a unit's page, which is its form, and what answers "whose tote is
 * this?" (SVC-12, SVC-14, SVC-15, ADM-1).
 *
 * Opened from its item's Units card, the head steps through the item's units ({@see UnitList}); opened from
 * another page, Back alone leads there ({@see OpenedFrom}), and otherwise to its item, named by the item's
 * own read where no holding names it. Its number and location are the form, which the head's Save sends;
 * where it stands, its holder and its days are text; a held unit adds the card Notices, the messages sent to
 * the holder about the holding; More holds Confirm empty, for a unit to be cleared, and Delete, for a unit
 * nobody holds. A retired unit has no Save and no More.
 */
final readonly class ShowUnit
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'unitForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'unitHead';

    /**
     * The parts Save, Discard and every act in More redraw (public/assets/parts.js): the head, whose title and
     * More they change, and the part that holds the form, drawn again from the unit as it stands with its new
     * version tag; where it holds changes not saved, the page asks first.
     */
    public const string UNIT = self::HEAD.' unitDetails';

    /** How many of the holding's messages the card Notices shows. */
    public const int NOTICES = 10;

    /** The page's title, before the unit's number. */
    public const string TITLE = 'Unit';

    /** What Back says, where the page leads back to its item and the item's name could not be read. */
    private const string ITEM = 'the item';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key the form that frees the unit sends.
     * @param  CurrentPerson  $access  Whether the person may change units.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The unit's item, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private IdempotencyKeys $keys,
        private CurrentPerson $access,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page it was opened from and what the last sending of a form left.
     */
    public function __invoke(Request $request, string $itemUnitId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $read = $this->pool->readItemUnit($itemUnitId)->answer();
        if ($read instanceof Refusal) {
            return $this->pages->refusedPage($read, 'readItemUnit', self::TITLE);
        }
        $retired = $read->unit->retiredAt !== null;
        $fieldsOpen = ! $retired && $this->access->mayCall('changeItemUnit');
        // The holding's messages go in the round the neighbors go in, once the unit names its holding.
        $notices = $read->holding !== null && $this->access->mayCall('listRecurringItemMessages') ? $this->pool->listRecurringItemMessages($read->holding->id, limit: self::NOTICES) : null;
        // The neighbors are read once the unit is given, and only where its item's units opened it.
        $steps = $this->stepping->steps($request, UnitList::ROUTE, UnitList::OPERATION, $itemUnitId, 'admin.store.unit', 'itemUnitId');
        if ($steps === null) {
            $item = $read->holding === null ? $this->pool->readItem($read->unit->itemId)->answer() : null;
            $name = $read->holding?->item->name ?? ($item instanceof Item ? $item->name : self::ITEM);
            $steps = OpenedFrom::backAlone($request, $this->urls->route('admin.store.show', ['itemId' => $read->unit->itemId]), $name);
        }

        return new Response($this->views->make('admin.store.unit', [
            'read' => $read,
            'steps' => $steps,
            'kept' => OpenedFrom::kept($request),
            'retired' => $retired,
            'etag' => RecordTags::forForm($request, SaveUnit::FORM, $read->etag),
            'fieldsOpen' => $fieldsOpen,
            'saveWhyOff' => $fieldsOpen || $retired ? null : NoPermission::WORDS,
            'emptyKey' => $this->keys->forForm($request, ConfirmUnitEmpty::FORM),
            'toClear' => $read->unit->state === UnitState::ToClear,
            'notices' => $notices?->answer(),
        ])->render());
    }
}
