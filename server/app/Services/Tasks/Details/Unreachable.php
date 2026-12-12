<?php

declare(strict_types=1);

namespace App\Services\Tasks\Details;

use App\Contracts\People\PersonRepository;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Notifications\Channel;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Notifications\DoNotSendAddress;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Notifications\ChannelChoice;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * The tasks of the unreachable task list (docs/design.md QUE-3, NTF-6, MSG-6): each person whose email
 * address their messages are sent to ({@see PersonRepository::getEmail()}) is on the do-not-send list and who has no other channel that works, as the
 * notifications part's one decider of channels ({@see ChannelChoice}) answers it. A person leaves the
 * task list when their address comes off the list, when they are given another address, and when they are
 * tied to a chat account that works. The fact holds since the address went on the list. Every read costs
 * the same however many people are listed: the channels are asked for them all at once.
 */
final readonly class Unreachable implements TaskListReader
{
    /**
     * @param  ChannelChoice  $channels  Says whether a channel works for a person.
     * @param  PersonRepository  $records  Where a person's messages are sent by email.
     */
    public function __construct(private ChannelChoice $channels, private PersonRepository $records) {}

    /**
     * Every person who cannot be reached.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->itemsOf(null);
    }

    /**
     * How many people cannot be reached.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->list());
    }

    /**
     * One person, while they cannot be reached.
     *
     * @param  PublicId  $recordId  The person's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->itemsOf($recordId)[0] ?? null;
    }

    /**
     * The people who cannot be reached, or the one named.
     *
     * @param  ?PublicId  $only  The one person to read; null for everyone.
     * @return list<TaskDetails>
     */
    private function itemsOf(?PublicId $only): array
    {
        $listed = DoNotSendAddress::query()->select('created_at')->whereRaw('lower(do_not_send_addresses.address) = lower(contact_points.value)')->limit(1);
        $points = ContactPoint::query()
            ->select(['person_id', 'value'])
            ->selectSub($listed, 'listed_at')
            ->where('type', 'email')
            ->where(static function (EloquentBuilder $marked): void {
                $marked->where('for_messages', true)->orWhere('for_sign_in', true);
            })
            ->whereExists(static function (Builder $list): void {
                $list->selectRaw('1')->from('do_not_send_addresses')->whereRaw('lower(do_not_send_addresses.address) = lower(contact_points.value)');
            })
            ->when($only !== null, static function (EloquentBuilder $points) use ($only): void {
                $points->whereIn('person_id', Person::query()->select('id')->where('public_id', $only?->value));
            })
            ->orderBy('person_id')
            ->toBase()->get();
        $listedPoints = [];
        foreach ($points as $point) {
            /** @var object{person_id: int|string, value: string, listed_at: string} $point */
            $listedPoints[(int) $point->person_id][mb_strtolower($point->value)] = (string) $point->listed_at;
        }
        /** @var list<Person> $candidates */
        $candidates = array_values(Person::query()->whereKey(array_keys($listedPoints))->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
        // A listed address counts only where the person's messages are sent to it (MEM-21).
        $sentTo = $this->records->getEmailsByPerson($candidates);
        $listedAt = [];
        $people = [];
        foreach ($candidates as $person) {
            $at = $listedPoints[$person->id][mb_strtolower((string) ($sentTo[$person->id] ?? null)?->value)] ?? null;
            if ($at !== null) {
                $listedAt[$person->id] = $at;
                $people[] = $person;
            }
        }
        $reached = [];
        foreach (Channel::cases() as $channel) {
            if (! $channel->isShared()) {
                $reached[] = $this->channels->reachesEach($channel, $people);
            }
        }
        $items = [];
        foreach ($people as $person) {
            if (! in_array(true, array_column($reached, $person->id), true)) {
                $items[] = new TaskDetails(TaskRecordType::Person, $person->publicId(), $person, CarbonImmutable::parse($listedAt[$person->id])->toDateTimeImmutable());
            }
        }

        return $items;
    }
}
