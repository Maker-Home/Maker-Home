<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Authorizer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Models\Memberships\Plan;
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
 * Plans, for search (docs/design.md ADM-13, MEM-3): found by name. A document holds the name alone. Only a
 * caller who may view plans asks, as their list asks, and each line is the plan as its list reads it now.
 * A plan is never removed or retired, so none is past.
 */
final readonly class PlanSearchSource implements SearchSource
{
    /**
     * @param  Authorizer  $permissions  Whether the caller may view plans.
     */
    public function __construct(private Authorizer $permissions) {}

    /**
     * Plans.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Plans;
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
        return [Permission::MembersPlanView];
    }

    /**
     * The name.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('plans', [SearchField::searchedText('name')]);
    }

    /**
     * A plan.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Plan)->getAuditRecordType()];
    }

    /**
     * The plan itself.
     *
     * @param  ChangedRecord  $record  A plan.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        return [$record->publicId];
    }

    /**
     * Every plan, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $query = Plan::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each plan's name.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(array_map(
            static fn (Plan $plan): SearchDocument => new SearchDocument($plan->public_id, ['name' => $plan->name]),
            Plan::query()->whereIn('public_id', $ids)->orderBy('id')->get(['public_id', 'name'])->all(),
        ));
    }

    /**
     * The name, for a caller who may view plans.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        if (! $this->mayView($caller)) {
            return null;
        }

        return new SearchQuery($this->collection(), $words, [new SearchWeight('name')], [], $limit, $offset);
    }

    /**
     * A line for each plan found, by its name as it is now.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->mayView($caller)) {
            return [];
        }
        $names = Plan::query()->whereIn('public_id', array_map(static fn (SearchHit $hit): string => $hit->id, $hits))->pluck('name', 'public_id')->all();
        $lines = [];
        foreach ($hits as $hit) {
            $name = $names[$hit->id] ?? null;
            if (is_string($name)) {
                $lines[] = new SearchResult($hit->id, MarkedText::marking($name, $hit->matched['name'] ?? []));
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may view plans.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function mayView(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::MembersPlanView) === true;
    }
}
