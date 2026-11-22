<?php

declare(strict_types=1);

namespace App\Support\Announcements;

use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use Carbon\CarbonImmutable;

/**
 * A change of an announcement (docs/design.md MSG-12): only what was sent changes, and a field left out is
 * kept.
 */
final readonly class AnnouncementChange
{
    /**
     * @param  ?string  $title  The new title; null to keep it.
     * @param  ?string  $body  The new body, every line ended by a line feed; null to keep it.
     * @param  ?AnnouncementWebsiteVisibility  $websiteVisibility  The new website choice; null to keep it.
     * @param  ?CarbonImmutable  $startsAt  The new start; null to keep it.
     * @param  ?CarbonImmutable  $endsAt  The new end; null to keep it.
     */
    public function __construct(
        public ?string $title,
        public ?string $body,
        public ?AnnouncementWebsiteVisibility $websiteVisibility,
        public ?CarbonImmutable $startsAt,
        public ?CarbonImmutable $endsAt,
    ) {}
}
