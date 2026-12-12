<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/limits/blocked/{blockedAddressId}`: lift a block (`unblockAddress`, docs/design.md SEC-7).
 */
final readonly class UnblockAddress
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  Back to the blocked addresses.
     * @param  UrlGenerator  $urls  The blocked addresses' page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Lift the block.
     *
     * @param  Request  $request  The form.
     * @param  string  $blockedAddressId  The block's id.
     */
    public function __invoke(Request $request, string $blockedAddressId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.limits.blocked');
        $lifted = $this->api->unblockAddress($blockedAddressId);
        if ($lifted instanceof Refusal) {
            return $this->responses->actionRefused($lifted, 'unblockAddress', ['blockedAddressId' => $blockedAddressId], $request, $backTo, ListBlockedAddresses::unblockForm($blockedAddressId));
        }

        return $this->responses->shown($this->urls->route('admin.limits.blocked'), 'blockedList');
    }
}
