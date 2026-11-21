<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\ItemUnitHolding;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ItemWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/recurring/{recurringItemId}`: one recurring item (docs/design.md SVC-4, SVC-8,
 * readRecurringItem): who holds it and who pays, the item and how often it is charged, its unit,
 * where it stands, the day it began, its last paid day, what comes next, whether its first term was given
 * without charge and why. One call, and a second where its unit waits to be emptied: the unit's read
 * (readItemUnit), whose version tag "It is empty" sends back ({@see RecordTags}). A recurring item that still runs offers End, where the item says the
 * person may end it, and draws it disabled where not; one that has ended or expired with its unit not yet emptied offers "It is empty", drawn
 * disabled where they may not manage units, with an idempotency key ({@see IdempotencyKeys}).
 */
final readonly class ShowRecurringItem
{
    /** The page's title. */
    public const string TITLE = 'Recurring item';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key the form that frees the unit sends.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of a form left.
     * @param  string  $recurringItemId  The recurring item's id, from the path.
     */
    public function __invoke(Request $request, string $recurringItemId): Response
    {
        $holding = $this->api->readRecurringItem($recurringItemId);
        if ($holding instanceof Refusal) {
            return $this->pages->refusedPage($holding, 'readRecurringItem', self::TITLE);
        }
        $unit = $holding->unit !== null && ItemWords::waitsToBeEmptied($holding) ? $this->api->readItemUnit($holding->unit->id) : null;

        return new Response($this->views->make('admin.store.recurringItem', [
            'holding' => $holding,
            'mayEmpty' => $this->access->holds(PermissionKey::MembersItemUnitManage),
            'emptyKey' => $this->keys->forForm($request, ConfirmUnitEmpty::FORM),
            'unitTag' => $unit instanceof ItemUnitHolding ? $unit->etag : null,
        ])->render());
    }
}
