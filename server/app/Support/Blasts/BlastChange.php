<?php

declare(strict_types=1);

namespace App\Support\Blasts;

use App\Enums\Blasts\BlastChannel;
use App\Support\Notifications\SharedPlace;

/**
 * A change of a blast's fields (docs/design.md MSG-4): only what was sent changes, and a version sent as
 * null is cleared.
 */
final readonly class BlastChange
{
    /**
     * @param  ?string  $name  The new name; null to leave it.
     * @param  bool  $changesLongVersion  Whether the long version was sent.
     * @param  ?BlastLongVersion  $longVersion  The long version sent; null to clear it.
     * @param  bool  $changesShortVersion  Whether the short version was sent.
     * @param  ?string  $shortBody  The short version sent; null to clear it.
     * @param  ?list<BlastChannel>  $channels  The channels, whole; null to leave them.
     * @param  ?list<string>  $listIds  The mailing lists' public ids, whole; null to leave them.
     * @param  ?list<SharedPlace>  $places  The shared places, whole; null to leave them.
     */
    public function __construct(
        public ?string $name = null,
        public bool $changesLongVersion = false,
        public ?BlastLongVersion $longVersion = null,
        public bool $changesShortVersion = false,
        public ?string $shortBody = null,
        public ?array $channels = null,
        public ?array $listIds = null,
        public ?array $places = null,
    ) {}
}
