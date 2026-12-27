<?php

declare(strict_types=1);

namespace App\Http\Resources\Broadcasts;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastInclude;
use App\Enums\Broadcasts\BroadcastState;
use App\Http\Resources\Reference;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * A broadcast, as the API gives it (MSG-4, MSG-7, MSG-8): one shape for its read, a row of its
 * list and every write to it. Its words are an admin's, plain text, to be shown as written. A row of the
 * list leaves out its destinations. The mailing lists it goes to are an include of its read.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'May newsletter', 'state' => 'sent', 'channels' => ['email'], 'sendAt' => '2030-05-01T13:00:00Z', 'startedAt' => '2030-05-01T13:00:02Z', 'finishedAt' => '2030-05-01T13:04:40Z', 'canceledAt' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'announcementId' => null])]
final readonly class Broadcast
{
    /**
     * @param  PublicId  $id  The broadcast's id.
     * @param  string  $name  What it is called, for the admins; no recipient reads it.
     * @param  BroadcastState  $state  Where it stands, worked out from its send.
     * @param  list<BroadcastChannel>  $channels  The channels it goes by, in their fixed order.
     * @param  ?BroadcastLongVersion  $longVersion  The subject and body an email carries; null until written.
     * @param  ?BroadcastShortVersion  $shortVersion  The body a text and a post carry; null until written.
     * @param  ?list<BroadcastDestination>  $destinations  The destinations a post goes to, each with where its post stands. Given by the read alone.
     * @param  ?\DateTimeInterface  $sendAt  When its send is to start, or started; null while no send is ordered.
     * @param  ?Reference  $sendOrderedBy  Who ordered the send; null while none is, where the caller is not signed in, or where an integration key ordered it.
     * @param  ?Reference  $sendOrderedByIntegrationKey  The integration key that ordered the send, where a key did; null while none is, or where a person did.
     * @param  ?\DateTimeInterface  $startedAt  When the send started, and its recipients were worked out.
     * @param  ?\DateTimeInterface  $finishedAt  When the send finished.
     * @param  ?\DateTimeInterface  $canceledAt  When the send was canceled once it had started.
     * @param  list<BroadcastChannelResults>  $results  What came of the send, a row for each channel it goes by. Derived.
     * @param  ?list<BroadcastRecipientCount>  $recipientCounts  How many each channel it goes by would reach now, worked out when asked, as its preview counts them. Given by the read alone, while the broadcast is a draft or scheduled; null once its send started, when results carries the figures. Derived.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?PublicId  $announcementId  The announcement that holds it, which alone writes, sends and cancels it; null for a broadcast of its own.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<BroadcastInclude>  $includable  Every include this caller may be given for this broadcast, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<BroadcastInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public BroadcastState $state,
        #[AtMost(BroadcastChannel::class)] public array $channels,
        public ?BroadcastLongVersion $longVersion,
        public ?BroadcastShortVersion $shortVersion,
        /** @var list<BroadcastDestination>|null The destinations a post goes to, each with where its post stands. Given by the read alone. */
        #[ReadAlone] #[AtMost(AtMost::MOST_IN_RECORD)] public ?array $destinations,
        public ?\DateTimeInterface $sendAt,
        #[References('person')] public ?Reference $sendOrderedBy,
        #[References('integrationKey')] public ?Reference $sendOrderedByIntegrationKey,
        public ?\DateTimeInterface $startedAt,
        public ?\DateTimeInterface $finishedAt,
        public ?\DateTimeInterface $canceledAt,
        #[Derived] #[AtMost(BroadcastChannel::class)] public array $results,
        public \DateTimeInterface $createdAt,
        /** @var list<BroadcastRecipientCount>|null How many each channel it goes by would reach now, worked out when asked, as its preview counts them. Given by the read alone, while the broadcast is a draft or scheduled; null once its send started, when results carries the figures. */
        #[ReadAlone] #[Derived] #[AtMost(BroadcastChannel::class)] public ?array $recipientCounts,
        public ?PublicId $announcementId = null,
        /** @var array<string, object> */
        #[IncludeDependent(BroadcastInclude::class)] public ?array $included = null,
        /** @var list<BroadcastInclude> */
        #[IncludeDependent(BroadcastInclude::class)] public ?array $includable = null,
        /** @var list<BroadcastInclude> */
        #[IncludeDependent(BroadcastInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The broadcast with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a broadcast among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<BroadcastInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof BroadcastInclude));
    }
}
