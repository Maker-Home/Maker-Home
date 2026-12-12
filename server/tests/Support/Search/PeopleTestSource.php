<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\People\PersonListVisibility;
use App\Services\People\SuspensionService;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;

/**
 * A source of the group People for the search part's own tests (docs/design.md ADM-13), over real people
 * and the real permission function, kept to the people a test names, so a run's residue is not searched.
 * It holds the three rules a real source keeps. A document holds the name and the email address messages
 * go to, recorded facts both; a merged person has none. The ask is made only for a caller who may list
 * people, matches the email address only for a caller who sees everyone's, and carries no condition. And
 * the lines are the final check: each person is found as one who stands and asked of the permission
 * function as the list of people asks, and a suspended person is marked.
 */
final class PeopleTestSource implements SearchSource
{
    /** @var array<string, true> The people it offers, by their public id. */
    private array $offered = [];

    /**
     * @param  PersonRepository  $people  Finds a person who stands.
     * @param  Authorizer  $permissions  The permission function.
     * @param  PersonListVisibility  $visibility  Whether a caller searches email addresses.
     * @param  SuspensionService  $suspensions  Whether a person is suspended.
     * @param  bool  $withPhone  Whether its collection declares a field for a phone number too, as a new version's fields would.
     */
    public function __construct(
        private readonly PersonRepository $people,
        private readonly Authorizer $permissions,
        private readonly PersonListVisibility $visibility,
        private readonly SuspensionService $suspensions,
        public bool $withPhone = false,
    ) {}

    /**
     * Offer a person.
     *
     * @param  Person  $person  The person.
     */
    public function offer(Person $person): void
    {
        $this->offered[$person->public_id] = true;
    }

    /**
     * People.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::People;
    }

    /**
     * The permissions its group asks, by whose area a personal token its person narrowed is asked the group at
     * all (API-18).
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersPersonListView];
    }

    /**
     * The name and the email address, searched; a phone number where asked.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        $fields = [SearchField::searchedText('name'), SearchField::searchedText('email', false)];
        if ($this->withPhone) {
            $fields[] = SearchField::searchedText('phone', false);
        }

        return new SearchCollection('testPeople', $fields);
    }

    /**
     * A person, and a contact point, which a document copies.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Person)->getAuditRecordType(), (new ContactPoint)->getAuditRecordType()];
    }

    /**
     * The person a changed person or contact point is, where it offers them.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        $personId = $record->publicId;
        if ($record->type === (new ContactPoint)->getAuditRecordType()) {
            $personKey = (new ContactPoint)->newQuery()->where('public_id', $record->publicId)->value('person_id');
            $personId = (string) (new Person)->newQuery()->whereKey($personKey)->value('public_id');
        }

        return isset($this->offered[$personId]) ? [$personId] : [];
    }

    /**
     * The people it offers, in the byte order of their ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $ids = array_map(strval(...), array_keys($this->offered));
        usort($ids, strcmp(...));

        return array_slice(array_values(array_filter($ids, static fn (string $id): bool => $after === null || strcmp($id, $after) > 0)), 0, $limit);
    }

    /**
     * Each person who stands, by name and email address.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        $documents = [];
        foreach ($ids as $id) {
            $person = $this->people->find($id);
            if ($person === null) {
                continue;
            }
            $fields = ['name' => (string) $person->display_name];
            $email = (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('type', 'email')->where('for_messages', true)->value('value');
            if (is_string($email)) {
                $fields['email'] = $email;
            }
            $documents[] = new SearchDocument($id, $fields);
        }

        return $documents;
    }

    /**
     * The name, and the email address for a caller who sees everyone's, for a caller who may list people.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        if ($this->permissions->checkAllRecords($caller, Permission::MembersPersonListView) !== true) {
            return null;
        }
        $weights = [new SearchWeight('name', 2)];
        if ($this->visibility->searchesProfile($caller)) {
            $weights[] = new SearchWeight('email');
        }

        return new SearchQuery($this->collection(), $words, $weights, [], $limit, $offset);
    }

    /**
     * A line for each person found who stands and whom the caller may read, marked where suspended.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        $lines = [];
        foreach ($hits as $hit) {
            $person = $this->people->find($hit->id);
            if ($person === null || $this->permissions->checkRecord($caller, Permission::MembersPersonListView, $person) !== true) {
                continue;
            }
            $detail = $this->suspensions->isSuspended($person) ? new MarkedText('Suspended') : null;
            $lines[] = new SearchResult($hit->id, MarkedText::marking((string) $person->display_name, $hit->matched['name'] ?? []), $detail);
        }

        return $lines;
    }
}
