<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

use App\Support\Events\PricingLevelFacts;
use App\Support\PublicId;

/**
 * The pricing level a registration is of, as the API names it (docs/design.md EVT-43): its id and its name,
 * which a page shows where the event offers several levels, so that an instructor knows what to prepare.
 */
final readonly class PricingLevelSummary
{
    /**
     * @param  PublicId  $id  The level's id.
     * @param  ?string  $name  What it is called; null where its event has it alone and gave it none.
     */
    public function __construct(
        public PublicId $id,
        public ?string $name,
    ) {}

    /**
     * The summary of a level.
     *
     * @param  PricingLevelFacts  $level  The level.
     */
    public static function of(PricingLevelFacts $level): self
    {
        return new self($level->publicId(), $level->name);
    }
}
