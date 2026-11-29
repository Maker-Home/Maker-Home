<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/store/units/{itemUnitId}/releases`: confirm that a unit whose holding has ended or
 * expired was emptied (docs/design.md SVC-8, W-22, confirmUnitEmpty), so it is free from then on. The form
 * carries the idempotency key its page drew, so a second press, or one after an unsure answer, frees it
 * once. Back to the page it was pressed on, the unit's or the recurring item's, which the form names, keeping
 * where that page was opened from; a refusal, such as a recurring item that still runs, goes back there in the
 * API's words.
 */
final readonly class ConfirmUnitEmpty
{
    /** The form's name on its page. */
    public const string FORM = 'unitEmpty';

    /** The form's field that names the recurring item whose page it was pressed on; absent from the unit's page. */
    public const string FROM_HOLDING = 'fromHolding';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The unit's page and the recurring item's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with its idempotency key the recurring item whose page it is on, and the unit's tag it was drawn with.
     * @param  string  $itemUnitId  The unit's id, from the path.
     */
    public function __invoke(Request $request, string $itemUnitId): RedirectResponse
    {
        $holdingId = FormInput::filled($request, self::FROM_HOLDING);
        $page = $holdingId !== null && preg_match('/^[A-Za-z0-9]{22}$/', $holdingId) === 1
            ? $this->urls->route('admin.store.recurring', ['recurringItemId' => $holdingId, ...OpenedFrom::kept($request)])
            : $this->urls->route('admin.store.unit', ['itemUnitId' => $itemUnitId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'confirmUnitEmpty', self::FORM, $page);
        }
        $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, self::FORM);
        $released = $this->api->confirmUnitEmpty($itemUnitId, $key, $etag);
        if ($released instanceof Refusal) {
            return $this->outcome->refused($request, $released, 'confirmUnitEmpty', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Unit '.$released->unit->number.' is free again.');
    }
}
