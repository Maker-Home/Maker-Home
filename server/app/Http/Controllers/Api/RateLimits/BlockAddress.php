<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RateLimits;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\RateLimits\BlockAddressRequest;
use App\Http\Resources\RateLimits\BlockedAddress;
use App\Services\RateLimits\BlockedAddresses;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Block an address or a range, in one step (docs/design.md SEC-7, SEC-29, SEC-63): every request from it
 * is refused from then on, until its end if it has one. A block names the person who made it.
 *
 * Who may block is the permission function's answer alone (PRM-11), asked by the permission step before
 * this runs. A block names a person, so `system.address.block` is for a person only (PRM-14) and the
 * permission function refuses it to a key alone; this controller decides nothing of its own about the
 * credential.
 *
 * A range that holds the caller's own address, or the connection's, is refused with `ownAddress` unless
 * the caller sends `confirmOwnAddress`, so that nobody shuts themselves out by a slip.
 */
final readonly class BlockAddress
{
    /**
     * @param  BlockedAddresses  $blocks  The blocks.
     */
    public function __construct(private BlockedAddresses $blocks) {}

    /**
     * Block it.
     *
     * @param  BlockAddressRequest  $request  The range, the reason, the end and the confirmation.
     * @return BlockedAddress|Refusal A refusal with code `ownAddress` for an unconfirmed block of the caller's
     *                                own address.
     *
     * @throws \LogicException When the permission function let a caller with no person through, which a
     *                         permission for a person only never does.
     */
    public function __invoke(BlockAddressRequest $request): BlockedAddress|Refusal
    {
        $personId = Caller::of($request)->personId;
        if ($personId === null) {
            throw new \LogicException('system.address.block is for a person only: the permission step refuses it to a key alone.');
        }
        $range = $request->range();
        if (! $request->confirmsOwnAddress() && $request->holdsOwnAddress($range)) {
            return new Refusal(
                RefusalCode::OwnAddress,
                'This blocks the address you are calling from. Confirm that it is meant to block it anyway.',
                'The range holds the caller\'s own address or the connection\'s; send confirmOwnAddress: true to block it anyway.',
                ['range' => 'This holds the address you are calling from.'],
            );
        }

        return BlockedAddress::of($this->blocks->block($range, $request->reason(), $request->endsAt(), $personId));
    }
}
