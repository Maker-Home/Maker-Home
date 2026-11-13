<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RateLimits;

use App\Http\Requests\RateLimits\BlockAddressRequest;
use App\Http\Resources\RateLimits\BlockedAddress;
use App\Services\RateLimits\BlockedAddresses;
use App\Support\Api\Caller;

/**
 * Block an address or a range, in one step (docs/design.md SEC-7, SEC-29, SEC-63): every request from it
 * is refused from then on, until its end if it has one. A block names the person who made it.
 *
 * Who may block is the permission function's answer alone (PRM-11), asked by the permission step before
 * this runs. A block names a person, so `system.address.block` is for a person only (PRM-14) and the
 * permission function refuses it to a key alone; this controller decides nothing of its own about the
 * credential.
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
     * @param  BlockAddressRequest  $request  The range, the reason and the end.
     *
     * @throws \LogicException When the permission function let a caller with no person through, which a
     *                         permission for a person only never does.
     */
    public function __invoke(BlockAddressRequest $request): BlockedAddress
    {
        $personId = Caller::of($request)->personId;
        if ($personId === null) {
            throw new \LogicException('system.address.block is for a person only: the permission step refuses it to a key alone.');
        }

        return BlockedAddress::of($this->blocks->block($request->range(), $request->reason(), $request->endsAt(), $personId));
    }
}
