<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListKind;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\MailingLists\MailingList;
use App\Models\Memberships\Plan;
use App\Models\Permissions\Role;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\MailingLists\MailingListChange;
use App\Support\MailingLists\MailingListWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The mailing lists (docs/design.md MSG-3, MIG-25): the one place a list is made, changed, retired, taken
 * into this system's charge, found and listed. Who may do so is the permission function's; each change is
 * audited.
 *
 * A computed list names a set of people from the registry of sets ({@see PeopleSets}), with the plan or role
 * the set names, which must be on record when it is chosen; it is worked out when it is used, so its set
 * is never changed after: a list for another set is another list. A subscribed list is joined and left by
 * its subscribers, and may be open for the public to ask to join.
 *
 * A list made here is in this system's charge. A list the import brings is made in the source's charge
 * ({@see createInSourceCharge()}), and is read-only here until an admin takes it into this system's
 * charge: once and for good, so a list is never handed back. A retired list is kept, sent nothing, and
 * changed no more.
 */
final readonly class MailingListBook
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  PeopleSets  $sets  The sets a computed list may name.
     * @param  ClockInterface  $clock  The time a list is retired.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private PeopleSets $sets,
        private ClockInterface $clock,
    ) {}

    /**
     * Make a list, in this system's charge.
     *
     * @param  MailingListWriting  $writing  The list.
     * @return MailingList|Refusal A refusal with code `unknownReference` naming `peopleSet` for a set nobody
     *                             answers, or a plan or role that is not on record.
     */
    public function create(MailingListWriting $writing): MailingList|Refusal
    {
        return $this->make($writing, MailingListCharge::System);
    }

    /**
     * Make a list as the import brings it, in the source's charge (MIG-25): read-only here, and written
     * again by each run of the import, until an admin takes it into this system's charge.
     *
     * @param  MailingListWriting  $writing  The list.
     * @return MailingList|Refusal A refusal as {@see create()} answers.
     */
    public function createInSourceCharge(MailingListWriting $writing): MailingList|Refusal
    {
        return $this->make($writing, MailingListCharge::Source);
    }

    /**
     * Change a list. Taking it into this system's charge is done once; a list in the source's charge takes
     * no other change, unless the same change takes it into this system's charge first.
     *
     * @param  MailingList  $list  The list.
     * @param  MailingListChange  $change  What changes.
     * @return MailingList|Refusal The list as it stands after; a refusal with code `inChargeElsewhere` for a
     *                             change of a list the import source is in charge of, and `malformed`
     *                             naming `openToPublic` for opening a computed list to the public, or
     *                             naming the list for a change of a retired list.
     */
    public function change(MailingList $list, MailingListChange $change): MailingList|Refusal
    {
        return $this->database->transaction(function () use ($list, $change): MailingList|Refusal {
            $locked = MailingList::query()->whereKey($list->id)->lockForUpdate()->firstOrFail();
            if ($change->takeIntoCharge) {
                $locked->in_charge = MailingListCharge::System;
            }
            if ($change->changesTheList() && $locked->in_charge === MailingListCharge::Source) {
                return self::inChargeElsewhere();
            }
            if ($change->changesTheList() && $locked->retired_at !== null) {
                return new Refusal(RefusalCode::Malformed, 'A retired list is not changed.', 'The list is retired.', ['retired' => 'The list is retired already.']);
            }
            if ($change->openToPublic === true && $locked->kind !== MailingListKind::Subscribed) {
                return new Refusal(RefusalCode::Malformed, 'Only a list people join can be open to the public.', 'openToPublic is for a subscribed list.', ['openToPublic' => 'A computed list follows the roll, and nobody asks to join it.']);
            }
            $locked->fill(array_filter([
                'name' => $change->name,
                'description' => $change->description,
                'open_to_public' => $change->openToPublic,
            ], static fn (string|bool|null $value): bool => $value !== null));
            if ($change->retire) {
                $locked->retired_at = CarbonImmutable::instance($this->clock->now());
            }
            if ($locked->isDirty()) {
                $locked->save();
            }
            $list->setRawAttributes($locked->getAttributes(), true);

            return $list;
        });
    }

    /**
     * A list by its public id, retired or not; null for none.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?MailingList
    {
        return MailingList::query()->where('public_id', $publicId)->first();
    }

    /**
     * Whether a list takes a sign-up from the public: a subscribed list, open to the public, in use, and in
     * this system's charge.
     *
     * @param  MailingList  $list  The list.
     */
    public static function takesSignUps(MailingList $list): bool
    {
        return $list->kind === MailingListKind::Subscribed && $list->open_to_public && $list->retired_at === null && $list->in_charge === MailingListCharge::System;
    }

    /**
     * Every list in use, retired ones left out, the first made first.
     *
     * @return list<MailingList>
     */
    public function inUse(): array
    {
        return array_values(MailingList::query()->whereNull('retired_at')->orderBy('id')->get()->all());
    }

    /**
     * One page of every list, retired ones included, the first made first.
     *
     * @param  PageRequest  $request  The page asked for.
     * @return Page<MailingList>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function all(PageRequest $request): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = MailingList::query()->orderBy('id');

        /** @var Page<MailingList>|Refusal */
        return $this->pager->page($query, $request);
    }

    /**
     * One page of the lists that take a sign-up from the public, the first made first.
     *
     * @param  PageRequest  $request  The page asked for.
     * @return Page<MailingList>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function takingSignUps(PageRequest $request): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = MailingList::query()->where('kind', MailingListKind::Subscribed->value)->where('open_to_public', true)
            ->whereNull('retired_at')->where('in_charge', MailingListCharge::System->value)->orderBy('id');

        /** @var Page<MailingList>|Refusal */
        return $this->pager->page($query, $request);
    }

    /**
     * The refusal of a change of a list the import source is in charge of.
     */
    public static function inChargeElsewhere(): Refusal
    {
        return new Refusal(RefusalCode::InChargeElsewhere, 'This list is still kept in the system the import brings it from, so it is read-only here until an admin takes it into this system\'s charge.', 'The mailing list is in the import source\'s charge.');
    }

    /**
     * Make a list in one system's charge.
     *
     * @param  MailingListWriting  $writing  The list.
     * @param  MailingListCharge  $charge  Who is in charge of it.
     * @return MailingList|Refusal A refusal as {@see create()} answers.
     */
    private function make(MailingListWriting $writing, MailingListCharge $charge): MailingList|Refusal
    {
        $refused = $writing->set === null ? null : $this->refusalOfSet($writing->set);
        if ($refused !== null) {
            return $refused;
        }

        return $this->database->transaction(function () use ($writing, $charge): MailingList {
            $list = new MailingList([
                'name' => $writing->name,
                'description' => $writing->description,
                'kind' => $writing->kind,
                'people_set' => $writing->set?->key,
                'people_set_record' => $writing->set?->recordId,
                'open_to_public' => $writing->openToPublic,
                'in_charge' => $charge,
                'retired_at' => null,
            ]);
            $list->save();

            return $list;
        });
    }

    /**
     * Why a set cannot be chosen: a set nobody answers, or a plan or role that is not on record; null when
     * it can.
     *
     * @param  PeopleSetChoice  $set  The set.
     */
    private function refusalOfSet(PeopleSetChoice $set): ?Refusal
    {
        if (! in_array($set->key, $this->sets->keys(), true)) {
            return self::unknownSet('No part answers that set of people.');
        }
        $known = match ($set->key) {
            PeopleSetKey::OnPlan => Plan::query()->where('public_id', $set->recordId)->exists(),
            PeopleSetKey::RoleHolders => Role::query()->where('public_id', $set->recordId)->whereNull('retired_at')->exists(),
            PeopleSetKey::GoodStanding, PeopleSetKey::GoodStandingOrGrace => true,
        };

        return $known ? null : self::unknownSet('No '.($set->key === PeopleSetKey::OnPlan ? 'plan' : 'role in use').' has that id.');
    }

    /**
     * The refusal of a set that names nothing on record.
     *
     * @param  string  $why  What is wrong with it.
     */
    private static function unknownSet(string $why): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'That set of people names nothing on record.', 'peopleSet names a set or a record that is not on record.', ['peopleSet' => $why]);
    }
}
