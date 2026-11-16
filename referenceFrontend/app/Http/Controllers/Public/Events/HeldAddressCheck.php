<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The tick on the held step of the nonmember's side that says the email address shown is right
 * (docs/design.md EVT-4, SEC-32): a press that pays or finishes a purchase whose buyer typed an address
 * is refused here, before any call, until it is ticked, and the side then says to check the address.
 */
final readonly class HeldAddressCheck
{
    /**
     * @param  HeldPurchases  $held  The address kept with the purchase.
     * @param  AdminFeedback  $feedback  The refusal, for the side.
     */
    public function __construct(
        private HeldPurchases $held,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Whether the press may go on: the purchase kept for the event holds no address typed, or the tick was
     * sent. Where it may not, the refusal is kept for the side.
     *
     * @param  Request  $request  The press.
     * @param  string  $eventId  The event.
     */
    public function passes(Request $request, string $eventId): bool
    {
        if (($this->held->find($eventId)['email'] ?? null) === null || $request->input(NonmemberSide::ADDRESS_RIGHT) === '1') {
            return true;
        }
        $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, NonmemberSide::CHECK_ADDRESS, [NonmemberSide::ADDRESS_RIGHT => NonmemberSide::CHECK_ADDRESS]), NonmemberSide::HELD_FORM);

        return false;
    }
}
