<?php

declare(strict_types=1);

namespace App\Services\Queues\Facts;

use App\Contracts\Queues\QueueReader;
use App\Enums\Notifications\Channel;
use App\Enums\Queues\QueueRecordKind;
use App\Models\Notifications\DoNotSendAddress;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Notifications\ChannelChoice;
use App\Support\Notifications\Recipient;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * The items of the unreachable queue (docs/design.md QUE-3, NTF-6, MSG-6): each person whose email
 * address for messages is on the do-not-send list and who has no other channel that works, as the
 * notifications part's one decider of channels ({@see ChannelChoice}) answers it. A person leaves the
 * queue when their address comes off the list, when they are given another address, and when they are
 * tied to a chat account that works. The fact holds since the address went on the list.
 */
final readonly class Unreachable implements QueueReader
{
    /**
     * @param  ChannelChoice  $channels  Says whether a channel works for a person.
     */
    public function __construct(private ChannelChoice $channels) {}

    /**
     * Every person who cannot be reached.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        return $this->itemsOf(null);
    }

    /**
     * How many people cannot be reached.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->items());
    }

    /**
     * One person, while they cannot be reached.
     *
     * @param  PublicId  $recordId  The person's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        return $this->itemsOf($recordId)[0] ?? null;
    }

    /**
     * The people who cannot be reached, or the one named.
     *
     * @param  ?PublicId  $only  The one person to read; null for everyone.
     * @return list<QueueFact>
     */
    private function itemsOf(?PublicId $only): array
    {
        $listed = DoNotSendAddress::query()->select('created_at')->whereRaw('lower(do_not_send_addresses.address) = lower(contact_points.value)')->limit(1);
        $points = ContactPoint::query()
            ->select(['person_id'])
            ->selectSub($listed, 'listed_at')
            ->where('kind', 'email')
            ->where('for_messages', true)
            ->whereExists(static function (Builder $list): void {
                $list->selectRaw('1')->from('do_not_send_addresses')->whereRaw('lower(do_not_send_addresses.address) = lower(contact_points.value)');
            })
            ->when($only !== null, static function (EloquentBuilder $points) use ($only): void {
                $points->whereIn('person_id', Person::query()->select('id')->where('public_id', $only?->value));
            })
            ->orderBy('person_id')
            ->toBase()->get();
        $listedAt = [];
        foreach ($points as $point) {
            /** @var object{person_id: int|string, listed_at: string} $point */
            $listedAt[(int) $point->person_id] = (string) $point->listed_at;
        }
        $people = Person::query()->whereKey(array_keys($listedAt))->whereNull('merged_into_person_id')->orderBy('id')->get();
        $items = [];
        foreach ($people as $person) {
            if (! $this->reachable($person)) {
                $items[] = new QueueFact(QueueRecordKind::Person, $person->publicId(), $person, CarbonImmutable::parse($listedAt[$person->id])->toDateTimeImmutable());
            }
        }

        return $items;
    }

    /**
     * Whether any channel to the person works.
     *
     * @param  Person  $person  The person.
     */
    private function reachable(Person $person): bool
    {
        foreach (Channel::cases() as $channel) {
            if (! $channel->isShared() && $this->channels->reaches($channel, Recipient::person($person))) {
                return true;
            }
        }

        return false;
    }
}
