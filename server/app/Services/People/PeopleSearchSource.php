<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Authorizer;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\People\ContactPointType;
use App\Enums\Search\SearchFieldType;
use App\Models\Memberships\Plan;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Memberships\MembershipPlans;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Notifications\PhoneNumbers;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;
use Psr\Clock\ClockInterface;

/**
 * What the people part offers search (docs/design.md ADM-13, D212): the group People, found by an admin
 * who may list everyone, as the list of people decides.
 *
 * A document holds the person's two names and, where recorded, the email address and the phone number
 * messages go to: the person's names and the contact class, recorded facts all, and nothing else of the
 * person. The number is held as written and in digits alone, with its country code and, for a number of
 * the organization's own country, without it, so a number typed either way is found: the way the search
 * engine's own guide gives for phone numbers, several forms of one number in a list. A merged person has
 * none. The ask is made only for a caller who may list people and holds
 * the permission to view people, and matches the legal name, the email address and the phone number only for a caller
 * who sees everyone's contact details, as the list of people searches the legal name and the email
 * address only for them; the two names weigh alike (MEM-13). A line says the display name, and the legal
 * name in brackets beside it where it differs and the caller may search it. The lines are the final
 * check: each person is read again, a merged one gives none, and the plan, the standing and whether the
 * person is suspended are worked out now, shown only to a caller who sees everyone's membership.
 */
final readonly class PeopleSearchSource implements SearchSource
{
    /** The collection's name at the engine. */
    public const string COLLECTION = 'people';

    /**
     * @param  Authorizer  $permissions  Who may list people and see what of them.
     * @param  PersonListVisibility  $visibility  Whether a caller searches contact details.
     * @param  MembershipStatuses  $statuses  Where each person stands now.
     * @param  SuspensionRepository  $suspensions  Who is suspended now.
     * @param  ClockInterface  $clock  Now, for who is suspended.
     * @param  MembershipPlans  $plans  The plan each membership is on today.
     * @param  PhoneNumbers  $numbers  The forms a phone number is found by.
     */
    public function __construct(
        private Authorizer $permissions,
        private PersonListVisibility $visibility,
        private MembershipStatuses $statuses,
        private SuspensionRepository $suspensions,
        private ClockInterface $clock,
        private MembershipPlans $plans,
        private PhoneNumbers $numbers,
    ) {}

    /**
     * People.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::People;
    }

    /**
     * The permission its group asks, whose area a personal token its person narrowed must be given for the
     * group to be asked at all (API-18).
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersPersonListView];
    }

    /**
     * The two names, which forgive a mistake, and the email address and phone number, the number also in
     * its forms of digits alone, which do not.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection(self::COLLECTION, [
            SearchField::searchedText('displayName'),
            SearchField::searchedText('legalName'),
            SearchField::searchedText('email', false),
            SearchField::searchedText('phone', false),
            new SearchField('phoneDigits', SearchFieldType::TextList, true, false, false),
        ]);
    }

    /**
     * A person, and a contact point, whose address a document copies.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Person)->getAuditRecordType(), (new ContactPoint)->getAuditRecordType()];
    }

    /**
     * The person a changed person is, or whose contact point changed. A contact point already removed
     * names nobody any more: the people part marks its person changed as it removes one, so the person's
     * document is written again all the same.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        if ($record->type === (new Person)->getAuditRecordType()) {
            return [$record->publicId];
        }
        $personKey = ContactPoint::query()->where('public_id', $record->publicId)->value('person_id');
        if (! is_int($personKey)) {
            return [];
        }
        $personId = Person::query()->whereKey($personKey)->value('public_id');

        return is_string($personId) ? [$personId] : [];
    }

    /**
     * Everyone not merged into another, in the byte order of their ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $query = Person::query()->whereNull('merged_into_person_id')->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each person not merged, by both names, and by the email address and phone number messages go to.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        $people = $this->unmergedPeople($ids);
        $points = [];
        if ($people !== []) {
            $query = ContactPoint::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))
                ->whereIn('type', [ContactPointType::Email->value, ContactPointType::Phone->value])->where('for_messages', true)->orderBy('id');
            foreach ($query->get() as $point) {
                $field = $point->type === ContactPointType::Email ? 'email' : 'phone';
                if (! isset($points[$point->person_id][$field])) {
                    $points[$point->person_id][$field] = $point->value;
                    $forms = $field === 'phone' ? $this->numbers->searchedForms($point->value) : [];
                    if ($forms !== []) {
                        $points[$point->person_id]['phoneDigits'] = $forms;
                    }
                }
            }
        }
        $documents = [];
        foreach ($people as $person) {
            $documents[] = new SearchDocument($person->public_id, ['displayName' => $person->display_name, 'legalName' => $person->legal_name, ...($points[$person->id] ?? [])]);
        }

        return $documents;
    }

    /**
     * The display name, and the legal name, the email address and the phone number for a caller who sees
     * everyone's, for a caller who may list people and holds the permission to view people; null for anyone else.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        if (! $this->listsEveryone($caller)) {
            return null;
        }
        $weights = [new SearchWeight('displayName', 2)];
        if ($this->visibility->searchesProfile($caller)) {
            $weights[] = new SearchWeight('legalName', 2);
            $weights[] = new SearchWeight('email');
            $weights[] = new SearchWeight('phone');
            $weights[] = new SearchWeight('phoneDigits');
        }

        return new SearchQuery($this->collection(), $words, $weights, [], $limit, $offset);
    }

    /**
     * A line for each person found who is not merged: the display name, with the legal name in brackets
     * where it differs and the caller may search it, and for a caller who sees everyone's membership the
     * plan, the standing and the mark of a suspension.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->listsEveryone($caller)) {
            return [];
        }
        $people = [];
        foreach ($this->unmergedPeople(array_map(static fn (SearchHit $hit): string => $hit->id, $hits)) as $person) {
            $people[$person->public_id] = $person;
        }
        $legal = $this->visibility->searchesProfile($caller);
        $details = $this->permissions->checkAllRecords($caller, VisibilityClass::Account->getVisibilityPermission()) === true ? $this->details(array_values($people)) : [];
        $lines = [];
        foreach ($hits as $hit) {
            $person = $people[$hit->id] ?? null;
            if ($person !== null) {
                $detail = $details[$person->id] ?? null;
                $title = $legal && $person->legal_name !== $person->display_name ? "{$person->display_name} ({$person->legal_name})" : $person->display_name;
                $matched = [...($hit->matched['displayName'] ?? []), ...($legal ? $hit->matched['legalName'] ?? [] : [])];
                $lines[] = new SearchResult($hit->id, MarkedText::marking($title, $matched), $detail === null ? null : new MarkedText($detail));
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may list people and holds the permission to view people for every record, as the
     * list of people asks.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function listsEveryone(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::MembersPersonListView) === true
            && $this->permissions->checkAllRecords($caller, Permission::MembersPersonView) === true;
    }

    /**
     * The people of some ids who are not merged into another, in one read.
     *
     * @param  list<string>  $ids  The public ids.
     * @return list<Person>
     */
    private function unmergedPeople(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(Person::query()->whereIn('public_id', $ids)->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
    }

    /**
     * What a line says beside each person's name: the plan and the standing, now, and whether they are
     * suspended, in a few reads for them all.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, string> By the people's row keys.
     */
    private function details(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $statuses = $this->statuses->getPersonStatusesNow($people);
        $memberships = [];
        foreach ($statuses as $status) {
            if ($status->membership !== null) {
                $memberships[$status->membership->id] = $status->membership;
            }
        }
        $plans = array_map(static fn (Plan $plan): string => $plan->name, $this->plans->plansNow(array_values($memberships)));
        $suspended = array_flip($this->suspensions->listSuspendedAt(array_map(static fn (Person $person): int => $person->id, $people), $this->clock->now()));
        $details = [];
        foreach ($people as $person) {
            $status = $statuses[$person->id] ?? null;
            $membershipKey = $status?->membership?->id;
            $parts = [];
            if ($membershipKey !== null && is_string($plans[$membershipKey] ?? null)) {
                $parts[] = $plans[$membershipKey];
            }
            if ($status?->status !== null && $status->status !== MembershipStatus::Suspended) {
                $parts[] = self::statusWords($status->status);
            }
            if (isset($suspended[$person->id]) || $status?->status === MembershipStatus::Suspended) {
                $parts[] = 'Suspended';
            }
            $details[$person->id] = $parts === [] ? 'No membership' : implode(' · ', $parts);
        }

        return $details;
    }

    /**
     * A standing in a person's words.
     *
     * @param  MembershipStatus  $status  The standing, other than suspended.
     */
    private static function statusWords(MembershipStatus $status): string
    {
        return match ($status) {
            MembershipStatus::Pending => 'Not started yet',
            MembershipStatus::Good => 'In good standing',
            MembershipStatus::Grace => 'Payment overdue',
            MembershipStatus::Lapsed => 'Lapsed',
            MembershipStatus::Ended => 'Membership ended',
            MembershipStatus::Suspended => 'Suspended',
        };
    }
}
