<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Contract\References;
use App\Support\Queues\QueueResolutionFacts;

/**
 * The last resolution of an item that came back after it, as the API gives it (docs/design.md QUE-2): who
 * resolved it, a person or an integration key, and when.
 */
final readonly class QueueItemResolution
{
    /**
     * @param  ?Reference  $by  The person who resolved it; null where a key did, or the caller may not be given the person.
     * @param  ?Reference  $byIntegrationKey  The integration key that resolved it, where a key called alone; null where a person did.
     * @param  \DateTimeInterface  $at  When.
     */
    public function __construct(
        #[References('person')] public ?Reference $by,
        #[References('integrationKey')] public ?Reference $byIntegrationKey,
        public \DateTimeInterface $at,
    ) {}

    /**
     * The answer for a resolution.
     *
     * @param  QueueResolutionFacts  $resolution  The resolution.
     * @param  \Closure(Person): bool  $mentionGiven  Whether the caller is given a mention of the person who resolved it.
     */
    public static function of(QueueResolutionFacts $resolution, \Closure $mentionGiven): self
    {
        return new self(
            $resolution->person !== null && $mentionGiven($resolution->person) ? Reference::of($resolution->person) : null,
            $resolution->key === null ? null : Reference::of($resolution->key),
            $resolution->at,
        );
    }
}
