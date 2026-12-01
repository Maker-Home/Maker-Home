<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\Item;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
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
 * `GET /admin/store/units/{itemUnitId}`: one unit and who holds it, a page that is its form (docs/design.md
 * SVC-1, SVC-12, W-24, ADM-1, D317, readItemUnit), what answers "whose tote is this?". Opened from its item's
 * Units card, its head steps through the item's units ({@see UnitList}, with readItemUnitNeighbors asked once
 * the unit is given) and Back leads to the item; opened from another page of the admin screens, as a
 * recurring item's, Back alone leads there ({@see OpenedFrom}); opened any other way, Back alone leads to its
 * item, named by the item's own read where no holding names it. Every link and form of the page that comes
 * back to it carries where it was opened from.
 *
 * Its one section holds its own fields, its number and where it is, open and filled in, which the head's Save
 * sends ({@see SaveUnit::change()}), drawn disabled with the kit's sentence for a person who may not call
 * changeItemUnit; then, as text, whether it is free, held or retired, and for a held one its holder, whether
 * it is paid through today and the recurring item. More holds "It is empty", for a unit whose holding has
 * ended or expired, which carries an idempotency key ({@see IdempotencyKeys}) so a second press frees it once,
 * and Delete, for a unit nobody holds; each is drawn disabled where the person may not make its call. A
 * retired unit has no Save and no More, its fields disabled. One call, and the neighbors where its item's
 * units opened it, or the item's read for its name.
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

    /** The page's title, before the unit's number. */
    public const string TITLE = 'Unit';

    /** What Back says, where the page leads back to its item and the item's name could not be read. */
    private const string ITEM = 'the item';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key the form that frees the unit sends.
     * @param  CurrentPerson  $access  Whether the person may change units.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The unit's item, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
        private CurrentPerson $access,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of a form left.
     * @param  string  $itemUnitId  The unit's id, from the path.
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
        ])->render());
    }
}
