<?php

declare(strict_types=1);

namespace App\Http\Resources\Activity;

use App\Enums\Activity\ActivityType;
use App\Support\Activity\ActivityEntry;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One line of a person's activity, as the API gives it (ADM-2): read from a record
 * its part already keeps, never stored as a line.
 */
#[Example(['type' => 'scan', 'what' => 'allowed', 'at' => '2030-05-04T18:30:00Z', 'recordId' => 'Qe6tH2vZ', 'details' => ['credentialType' => 'accessCard'], 'place' => 'Wd8fJ5kE', 'byKey' => 'Hn6bT2sW'])]
final readonly class PersonActivityLine
{
    /**
     * @param  ActivityType  $type  The type of line.
     * @param  string  $what  What happened, as a value of the type's own list, which a client puts into plain words: a scan let in or turned away, an invoice raised. A client shows a value it does not know in words of its own, never raw.
     * @param  \DateTimeInterface  $at  The moment as its record holds it.
     * @param  PublicId  $recordId  The record the line is read from, of the type the line's type and what say.
     * @param  array<string, string>  $details  A few plain details, by names of the type's own: a reason, a type of credential, a channel. Never a secret and never a value of a field of the person's record.
     * @param  ?PublicId  $place  Where it happened, the area, where its record knows it. Null otherwise.
     * @param  ?PublicId  $byKey  The integration key that asked, where its record keeps one, as a scan keeps its reader's. Null otherwise.
     */
    public function __construct(
        public ActivityType $type,
        public string $what,
        public \DateTimeInterface $at,
        public PublicId $recordId,
        public array $details,
        public ?PublicId $place,
        public ?PublicId $byKey,
    ) {}

    /** The answer for one line of a page. */
    public static function of(ActivityEntry $entry): self
    {
        $line = $entry->line;

        return new self($entry->type, (string) $line->what->value, $line->at, $line->recordId, $line->details, $line->place, $line->byKey);
    }
}
