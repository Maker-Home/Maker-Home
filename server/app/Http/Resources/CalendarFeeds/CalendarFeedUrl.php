<?php

declare(strict_types=1);

namespace App\Http\Resources\CalendarFeeds;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Format;

/**
 * The secret URL of a person's own calendar feed, just made (docs/design.md EVT-14, API-23, LOG-3):
 * the one answer that ever carries it. The server keeps a fingerprint of its secret alone, so it is shown
 * this once, and a new one stops it.
 */
final readonly class CalendarFeedUrl
{
    /**
     * @param  string  $url  The URL a calendar program subscribes to, which holds the secret: anyone who has it reads the feed. Shown this once and never again.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     */
    public function __construct(
        #[\SensitiveParameter] #[Format(StringFormat::Uri)] public string $url,
        public \DateTimeInterface $createdAt,
    ) {}
}
