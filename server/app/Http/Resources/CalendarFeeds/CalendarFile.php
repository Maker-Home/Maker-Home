<?php

declare(strict_types=1);

namespace App\Http\Resources\CalendarFeeds;

use App\Contracts\TextResource;
use App\Support\CalendarFeeds\CalendarFileWriter;

/**
 * A calendar feed as an iCalendar file (docs/design.md EVT-14, API-23), which any calendar program reads
 * and fetches again: one `VEVENT` a session, written as {@see CalendarFileWriter} says.
 */
final readonly class CalendarFile implements TextResource
{
    /** The media type of an iCalendar file (RFC 5545 section 8.1). */
    public const string MEDIA_TYPE = 'text/calendar';

    /**
     * @param  string  $text  The whole file.
     */
    public function __construct(private string $text) {}

    /**
     * An iCalendar file.
     */
    #[\Override]
    public static function mediaType(): string
    {
        return self::MEDIA_TYPE;
    }

    /**
     * The whole file.
     */
    #[\Override]
    public function text(): string
    {
        return $this->text;
    }
}
