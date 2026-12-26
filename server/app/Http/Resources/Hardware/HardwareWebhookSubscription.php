<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A piece of hardware's own subscription, by which the server tells it of a change (HW-7,
 * INT-8): where its hooks are delivered and when one was last taken. Its deliveries are in the one delivery
 * log, by its id. It is made with the piece's key and removed when that key is revoked; no admin changes
 * it.
 */
#[Example(['id' => 'Bs5kD8tL', 'url' => 'http://front-door.example.org:8080/hook', 'lastDeliveredAt' => '2030-05-04T18:20:00Z'])]
final readonly class HardwareWebhookSubscription
{
    /**
     * @param  PublicId  $id  The subscription's id, by which the delivery log is filtered.
     * @param  ?string  $url  Where its hooks are delivered: `http://{URL}:{port}/hook`, the URL the piece's own report came from and the port it reported; null until it reports a port.
     * @param  ?\DateTimeInterface  $lastDeliveredAt  When a delivery to it was last taken; null where none ever was.
     */
    public function __construct(
        public PublicId $id,
        public ?string $url,
        public ?\DateTimeInterface $lastDeliveredAt,
    ) {}
}
