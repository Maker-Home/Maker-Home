<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/services/units/{serviceUnitId}/releases`: confirm that a unit whose holding has ended or
 * expired was emptied (docs/design.md SVC-8, W-22, confirmUnitEmpty), so it is free from then on. The form
 * carries the idempotency key its page drew, so a second press, or one after an unsure answer, frees it
 * once. Back to the page it was pressed on, the unit's or the holding's, which the form names; a refusal,
 * such as a holding that still runs, goes back there in the API's words.
 */
final readonly class ConfirmUnitEmpty
{
    /** The form's name on its page. */
    public const string FORM = 'unitEmpty';

    /** The form's field that names the holding whose page it was pressed on; absent from the unit's page. */
    public const string FROM_HOLDING = 'fromHolding';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The unit's page and the holding's.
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
     * @param  Request  $request  The form, with its idempotency key and the holding whose page it is on.
     * @param  string  $serviceUnitId  The unit's id, from the path.
     */
    public function __invoke(Request $request, string $serviceUnitId): RedirectResponse
    {
        $holdingId = FormInput::filled($request, self::FROM_HOLDING);
        $page = $holdingId !== null && preg_match('/^[A-Za-z0-9]{22}$/', $holdingId) === 1
            ? $this->urls->route('admin.services.holding', ['serviceHoldingId' => $holdingId])
            : $this->urls->route('admin.services.unit', ['serviceUnitId' => $serviceUnitId]);
        $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, self::FORM);
        $released = $this->api->confirmUnitEmpty($serviceUnitId, $key);
        if ($released instanceof Refusal) {
            return $this->outcome->refused($request, $released, 'confirmUnitEmpty', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Unit '.$released->unit->number.' is free again.');
    }
}
