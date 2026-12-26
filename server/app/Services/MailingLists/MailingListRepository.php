<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Models\MailingLists\MailingList;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\TokenChoice;
use App\Support\MailingLists\MailingListChange;
use App\Support\MailingLists\MailingListWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The mailing lists (MSG-3, MIG-25): the one place a list is made, changed, retired, taken into this
 * system's charge, found and listed, each change audited.
 *
 * A computed list names a set of people from the registry of sets ({@see PeopleSets}), with the plan or
 * role the set names, which must be on record when it is chosen; its set is never changed after, since a
 * list for another set is another list. A subscribed list is joined and left by its subscribers, and may be
 * open for the public to ask to join. A list made here is in this system's charge; one the import brings is
 * in the source's charge and read-only here until an admin takes it into this system's charge, once and for
 * good. A retired list is kept, sent nothing and changed no more. A caller who reads every list is given
 * every one, and anyone else the lists that take a sign-up from the public.
 */
final readonly class MailingListRepository
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default
     *                                                    connection is asked at each call.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  PeopleSets  $sets  The sets a computed list may name.
     * @param  ClockInterface  $clock  The time a list is retired.
     * @param  Authorizer  $permissions  Whether a caller reads every list.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private PeopleSets $sets,
        private ClockInterface $clock,
        private Authorizer $permissions,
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
     *                             change of a list the import source is in charge of, and `invalidArgument`
     *                             naming `openToPublic` for opening a computed list to the public, or
     *                             naming no field for a change of a retired list.
     */
    public function change(MailingList $list, MailingListChange $change): MailingList|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($list, $change): MailingList|Refusal {
            $locked = MailingList::query()->whereKey($list->id)->lockForUpdate()->firstOrFail();
            if ($change->takeIntoCharge) {
                $locked->in_charge = MailingListCharge::System;
            }
            if ($change->changesTheList() && $locked->in_charge === MailingListCharge::Source) {
                return self::inChargeElsewhere();
            }
            if ($change->changesTheList() && $locked->retired_at !== null) {
                return new Refusal(RefusalCode::InvalidArgument, 'A retired list is not changed.', 'The list is retired.');
            }
            if ($change->openToPublic === true && $locked->type !== MailingListType::Subscribed) {
                return new Refusal(RefusalCode::InvalidArgument, 'Only a list people join can be open to the public.', 'openToPublic is for a subscribed list.', ['openToPublic' => 'A computed list follows the roll, and nobody asks to join it.']);
            }
            $locked->fill(array_filter([
                'name' => $change->name,
                'description' => $change->description,
                'open_to_public' => $change->openToPublic,
            ], static fn (string|bool|null $value): bool => $value !== null));
            if ($locked->isDirty()) {
                $locked->save();
            }
            $list->setRawAttributes($locked->getAttributes(), true);

            return $list;
        });
    }

    /**
     * Retire a list: it is kept, sent nothing and changed no more, and it is never brought back. One retired
     * already is answered as it stands. A list the import source is in charge of is retired only once this
     * system has taken it into its charge.
     *
     * @param  MailingList  $list  The list; it is given the stored values after.
     * @return MailingList|Refusal The list as it stands after; a refusal with code `inChargeElsewhere` for a list
     *                             the import source is in charge of.
     */
    public function retire(MailingList $list): MailingList|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($list): MailingList|Refusal {
            $locked = MailingList::query()->whereKey($list->id)->lockForUpdate()->firstOrFail();
            if ($locked->in_charge === MailingListCharge::Source) {
                return self::inChargeElsewhere();
            }
            if ($locked->retired_at === null) {
                $locked->retired_at = CarbonImmutable::instance($this->clock->now());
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
        return $list->type === MailingListType::Subscribed && $list->open_to_public && $list->retired_at === null && $list->in_charge === MailingListCharge::System;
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
     * Whether the caller reads every list whole: they hold the permission to view the lists, or to manage them,
     * for every record, by a role live now or a key's grant. A caller who may write a list reads it, since every
     * write answers the list whole, so a role or a key that holds the permission to edit every list is
     * answered as one that views every list. A link's token never does, and a token
     * its owner narrowed does only where its choice gives the messages area, as it was given the whole list
     * before; otherwise it reads the lists that take a sign-up, as anyone may.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsEvery(Caller $caller): bool
    {
        return (TokenChoice::isGrantedInArea($caller, Permission::MessagesMailingListView) && $this->permissions->checkAllRecords($caller, Permission::MessagesMailingListView) === true)
            || (TokenChoice::isGrantedInArea($caller, Permission::MessagesMailingListEdit) && $this->permissions->checkAllRecords($caller, Permission::MessagesMailingListEdit) === true);
    }

    /**
     * One page of the lists the caller may read, the first made first, in one query: every list, those not
     * retired or the retired ones alone, for a caller who reads every list ({@see readsEvery()}), and the
     * lists that take a sign-up from the public ({@see takesSignUps()}) for anyone else, a caller with no
     * credential included.
     *
     * @param  bool  $readsEvery  Whether the caller reads every list, as {@see readsEvery()} answers, asked
     *                            once for the call.
     * @param  PageRequest  $request  The page asked for.
     * @param  ?bool  $takesSignUps  Only the lists that take a sign-up, or only those that do not; null for both.
     * @param  bool  $retired  Only the retired lists; false for those not retired.
     * @return Page<MailingList>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function readable(bool $readsEvery, PageRequest $request, ?bool $takesSignUps, bool $retired = false): Page|Refusal
    {
        /** @var Page<MailingList>|Refusal */
        return $this->pager->page($this->listQuery($readsEvery, $takesSignUps, $retired), $request);
    }

    /**
     * A list's place in the lists the caller may read, as {@see readable()} gives them, from the same query: the
     * lists on either side, its place and the total. A list the caller may not read is none of the caller's:
     * one that takes no sign-up, asked by a caller who does not read every list. One the filter does not keep
     * holds its place by its row key and is not in the list.
     *
     * @param  MailingList  $list  The list.
     * @param  bool  $readsEvery  Whether the caller reads every list, as {@see readsEvery()} answers, asked
     *                            once for the call.
     * @param  ?bool  $takesSignUps  Only the lists that take a sign-up, or only those that do not; null for both.
     * @param  bool  $retired  Only the retired lists; false for those not retired.
     * @return Neighbors<MailingList>|false False for a list the caller may not read.
     */
    public function neighbors(MailingList $list, bool $readsEvery, ?bool $takesSignUps, bool $retired = false): Neighbors|false
    {
        if (! $readsEvery && ! self::takesSignUps($list)) {
            return false;
        }

        /** @var Neighbors<MailingList> */
        return $this->pager->neighbors($this->listQuery($readsEvery, $takesSignUps, $retired), $list);
    }

    /**
     * The lists the caller may read, as a page of them and a list's neighbors both read them: every list,
     * those not retired or the retired ones alone, for a caller who reads every list, and the lists that
     * take a sign-up for anyone else, under the filter; the first made first, by row key, which is total and
     * holds no null.
     *
     * @param  bool  $readsEvery  Whether the caller reads every list.
     * @param  ?bool  $takesSignUps  Only the lists that take a sign-up, or only those that do not; null for both.
     * @param  bool  $retired  Only the retired lists; false for those not retired.
     * @return Builder<Model> The pager takes any model's query.
     */
    private function listQuery(bool $readsEvery, ?bool $takesSignUps, bool $retired): Builder
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = MailingList::query()->orderBy('id');
        $retired ? $query->whereNotNull('retired_at') : $query->whereNull('retired_at');
        if ($takesSignUps === true || ! $readsEvery) {
            $query->where(self::takingSignUps(...));
        }
        if ($takesSignUps === false) {
            $query->whereNot(self::takingSignUps(...));
        }

        return $query;
    }

    /**
     * Keep the lists that take a sign-up from the public, as {@see takesSignUps()} says of one.
     *
     * @param  Builder<Model>  $query  The lists.
     */
    private static function takingSignUps(Builder $query): void
    {
        $query->where('type', MailingListType::Subscribed->value)->where('open_to_public', true)
            ->whereNull('retired_at')->where('in_charge', MailingListCharge::System->value);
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

        return $this->connections->connection()->transaction(function () use ($writing, $charge): MailingList {
            $list = new MailingList([
                'name' => $writing->name,
                'description' => $writing->description,
                'type' => $writing->type,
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
     * Why a set cannot be chosen: a set nobody answers, or a record the set says cannot be chosen with it;
     * null when it can.
     *
     * @param  PeopleSetChoice  $set  The set.
     */
    private function refusalOfSet(PeopleSetChoice $set): ?Refusal
    {
        if (! in_array($set->key, $this->sets->keys(), true)) {
            return self::unknownSet('No part answers that set of people.');
        }

        return $this->sets->choosable($set) ? null : self::unknownSet('No '.($set->key->recordType()->value ?? 'record').' in use has that id.');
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
