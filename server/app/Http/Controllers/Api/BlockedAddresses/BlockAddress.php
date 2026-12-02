<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\BlockedAddresses;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\BlockedAddresses\BlockAddressRequest;
use App\Http\Resources\RateLimits\BlockedAddress;
use App\Http\Resources\Reference;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\RateLimits\BlockedAddresses;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Block an address or a range, in one step (docs/design.md SEC-7, SEC-29, SEC-63): every request from it
 * is refused from then on, until its end if it has one. A block names the person who made it.
 *
 * An integration key given the permission blocks an address too, and the block records the key as who
 * made it (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 *
 * A range that holds the caller's own address, or the connection's, is refused with `ownAddress` unless
 * the caller sends `confirmOwnAddress`, so that nobody shuts themselves out by a slip.
 */
final readonly class BlockAddress
{
    /**
     * @param  BlockedAddresses  $blocks  The blocks.
     * @param  ActedByCaller  $actors  Who blocks it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a block keeps the key yet.
     */
    public function __construct(
        private BlockedAddresses $blocks,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Block it.
     *
     * @param  BlockAddressRequest  $request  The range, the reason, the end and the confirmation.
     * @return BlockedAddress|Refusal A refusal with code `ownAddress` for an unconfirmed block of the caller's
     *                                own address, or `unavailable` for a key while the update that
     *                                keeps it has not run.
     */
    public function __invoke(BlockAddressRequest $request): BlockedAddress|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'block addresses', ['blocked_addresses.blocked_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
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

        return BlockedAddress::of($this->blocks->block($range, $request->reason(), $request->endsAt(), $by), Reference::ofAny($by->key));
    }
}
