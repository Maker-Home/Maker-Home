<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/recurring/{recurringItemId}`: one recurring item (docs/design.md SVC-4, SVC-8,
 * readRecurringItem): who holds it and who pays, the item and how often it is charged, its unit,
 * where it stands, the day it began, its last paid day, what comes next, whether its first term was given
 * without charge and why. One call. A recurring item that still runs offers End, where the person may end
 * holdings; one that has ended or expired with its unit not yet emptied offers "It is empty", where they
 * may manage units, with an idempotency key ({@see IdempotencyKeys}).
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

        return new Response($this->views->make('admin.store.recurringItem', [
            'holding' => $holding,
            'mayEnd' => $this->access->holds(PermissionKey::MembersRecurringItemTake),
            'mayEmpty' => $this->access->holds(PermissionKey::MembersItemUnitManage),
            'emptyKey' => $this->keys->forForm($request, ConfirmUnitEmpty::FORM),
        ])->render());
    }
}
