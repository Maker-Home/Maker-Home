<?php

declare(strict_types=1);

namespace App\Http\Resources\RateLimits;

use App\Http\Resources\Reference;
use App\Models\RateLimits\BlockedAddress as BlockedAddressRecord;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A blocked address or range, as the API gives it (SEC-7).
 */
#[Example(['id' => 'Bs5kD8tL', 'range' => '198.51.100.0/24', 'reason' => 'Many failed sign-ins in one night.', 'blockedByPersonId' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'endsAt' => '2030-05-11T18:30:00Z'])]
final readonly class BlockedAddress
{
    /**
     * @param  PublicId  $id  The block's id.
     * @param  string  $range  An address, or a range in CIDR form.
     * @param  string  $reason  Why it was blocked.
     * @param  ?PublicId  $blockedByPersonId  The person who blocked it; null where an integration key did.
     * @param  \DateTimeInterface  $createdAt  When it was blocked.
     * @param  ?\DateTimeInterface  $endsAt  When it lifts by itself; null while it holds until lifted.
     * @param  ?Reference  $blockedByIntegrationKey  The integration key that blocked it, where a key did; null where a person did.
     */
    public function __construct(
        public PublicId $id,
        public string $range,
        public string $reason,
        public ?PublicId $blockedByPersonId,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endsAt,
        #[References('integrationKey')] public ?Reference $blockedByIntegrationKey = null,
    ) {}

    /**
     * The answer for a block.
     *
     * @param  BlockedAddressRecord  $block  The block, saved.
     * @param  ?Reference  $blockedByKey  The integration key that made it; null where a person did.
     *
     * @throws \LogicException When the stored person is not a public id, which only a broken row can be.
     */
    public static function of(BlockedAddressRecord $block, ?Reference $blockedByKey = null): self
    {
        $personId = $block->blocked_by_person === null ? null : PublicId::fromText($block->blocked_by_person);
        if ($personId !== null && ! $personId instanceof PublicId) {
            throw new \LogicException('A block names the person who made it by their public id.');
        }

        return new self($block->publicId(), $block->range, $block->reason, $personId, $block->created_at, $block->ends_at, $blockedByKey);
    }
}
