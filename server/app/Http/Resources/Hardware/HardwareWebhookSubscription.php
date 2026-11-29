<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\PublicId;

/**
 * A piece of hardware's own subscription, by which the server tells it of a change (docs/design.md HW-7,
 * INT-8): where its hooks are delivered and when one was last taken. Its deliveries are in the one delivery
 * log, by its id. It is made with the piece's key and removed when that key is revoked; no admin changes
 * it.
 */
final readonly class HardwareWebhookSubscription
{
    /**
     * @param  PublicId  $id  The subscription's id, by which the delivery log is filtered.
     * @param  ?string  $address  Where its hooks are delivered: `http://{address}:{port}/hook`, the address the piece's own report came from and the port it reported; null until it reports a port.
     * @param  ?\DateTimeInterface  $lastDeliveredAt  When a delivery to it was last taken; null where none ever was.
     */
    public function __construct(
        public PublicId $id,
        public ?string $address,
        public ?\DateTimeInterface $lastDeliveredAt,
    ) {}
}
