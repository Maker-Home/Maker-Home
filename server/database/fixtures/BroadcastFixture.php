<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Models\Broadcasts\Broadcast;
use App\Models\MailingLists\MailingList;
use App\Services\Broadcasts\BroadcastRepository;
use App\Support\ActedBy;
use App\Support\Broadcasts\BroadcastLongVersion;
use App\Support\Broadcasts\BroadcastWriting;
use App\Support\Notifications\TransportDestination;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * Broadcasts for tests (docs/codingStandards.md, Tests), made and sent through the broadcasts part's book as an
 * operation would, never by writing rows. Every name carries a random tail, so what one test makes never
 * meets what another made. The caller sets who is acting.
 */
final readonly class BroadcastFixture
{
    /** The subject every broadcast of the fixture carries. */
    public const string SUBJECT = 'Open house this week';

    /** The long version's body every broadcast of the fixture carries. */
    public const string BODY = 'Doors open at six. Bring a project.';

    /** The short version every broadcast of the fixture carries. */
    public const string SHORT = 'Open house at six.';

    /**
     * @param  BroadcastRepository  $broadcasts  The broadcasts.
     * @param  RandomSource  $random  The tail of every name.
     */
    public function __construct(
        private BroadcastRepository $broadcasts,
        private RandomSource $random,
    ) {}

    /**
     * A draft to some lists, written whole for every channel.
     *
     * @param  list<MailingList>  $lists  Its lists.
     * @param  list<BroadcastChannel>  $channels  Its channels.
     * @param  list<TransportDestination>  $destinations  Its destinations.
     *
     * @throws \LogicException When it is refused, as for a list retired.
     */
    public function draft(array $lists, array $channels = [BroadcastChannel::Email], array $destinations = []): Broadcast
    {
        $broadcast = $this->broadcasts->create(new BroadcastWriting(
            'Sample broadcast '.bin2hex($this->random->bytes(4)),
            new BroadcastLongVersion(self::SUBJECT, self::BODY),
            self::SHORT,
            $channels,
            array_map(static fn (MailingList $list): string => $list->public_id, $lists),
            $destinations,
        ), ActedBy::system());
        if ($broadcast instanceof Refusal) {
            throw new \LogicException('A sample broadcast was refused: '.$broadcast->devMessage);
        }

        return $broadcast;
    }

    /**
     * A broadcast whose send is ordered for a moment, through the book alone, as the operation orders it once
     * it judged the broadcast.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  CarbonImmutable  $sendAt  When.
     *
     * @throws \LogicException When it is refused, as once its send started.
     */
    public function ordered(Broadcast $broadcast, CarbonImmutable $sendAt): Broadcast
    {
        $ordered = $this->broadcasts->orderSend($broadcast, $sendAt, ActedBy::system(), static fn (Broadcast $locked): ?Refusal => null);
        if ($ordered instanceof Refusal) {
            throw new \LogicException('A sample send was refused: '.$ordered->devMessage);
        }

        return $ordered;
    }
}
