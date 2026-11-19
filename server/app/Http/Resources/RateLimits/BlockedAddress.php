<?php

declare(strict_types=1);

namespace App\Http\Resources\RateLimits;

use App\Enums\Catalogue\Permission;
use App\Models\RateLimits\BlockedAddress as BlockedAddressRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A blocked address or range, as the API gives it (docs/design.md SEC-7).
 */
final readonly class BlockedAddress
{
    /**
     * @param  PublicId  $id  The block's id.
     * @param  string  $range  An address, or a range in CIDR form.
     * @param  string  $reason  Why it was blocked.
     * @param  ?PublicId  $blockedByPersonId  The person who blocked it; null where an integration key did.
     * @param  \DateTimeInterface  $createdAt  When it was blocked.
     * @param  ?\DateTimeInterface  $endsAt  When it lifts by itself; null while it holds until lifted.
     * @param  ?PublicId  $blockedByIntegrationKeyId  The integration key that blocked it, where a key did; null where a person did. Given only to a caller who may see integration keys.
     */
    public function __construct(
        public PublicId $id,
        public string $range,
        public string $reason,
        public ?PublicId $blockedByPersonId,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endsAt,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $blockedByIntegrationKeyId = null,
    ) {}

    /**
     * The answer for a block.
     *
     * @param  BlockedAddressRecord  $block  The block, saved.
     * @param  ?PublicId  $blockedByKey  The integration key that made it; null where a person did.
     *
     * @throws \LogicException When the stored person is not a public id, which only a broken row can be.
     */
    public static function of(BlockedAddressRecord $block, ?PublicId $blockedByKey = null): self
    {
        $personId = $block->blocked_by_person === null ? null : PublicId::fromText($block->blocked_by_person);
        if ($personId !== null && ! $personId instanceof PublicId) {
            throw new \LogicException('A block names the person who made it by their public id.');
        }

        return new self($block->publicId(), $block->range, $block->reason, $personId, $block->created_at, $block->ends_at, $blockedByKey);
    }
}
