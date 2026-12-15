<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Authorizer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Models\Certifications\Certification;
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
 * What the certifications part offers search (docs/design.md ADM-13, D212): the group Certifications,
 * found by a caller who may list the certifications. A document holds a certification's name and
 * description, and nothing else. The ask is made for exactly the callers the list's own operation lets in,
 * and the lines are the final check: each certification is read again through the query the list reads,
 * within the reach the list gives that caller (PRM-5), so an area's steward finds only those of
 * their own area and every area inside it, and an instructor only those their program grants or refreshes.
 * One deleted is past, drawn greyed and last.
 */
final readonly class CertificationsSearchSource implements SearchSource
{
    /** The collection's name at the engine. */
    public const string COLLECTION = 'certifications';

    /**
     * @param  Authorizer  $permissions  Whether the caller may list the certifications at all.
     * @param  CertificationLimits  $limits  What the caller's limits reach, as the list keeps to them.
     * @param  Certifications  $certifications  The query the list reads.
     */
    public function __construct(
        private Authorizer $permissions,
        private CertificationLimits $limits,
        private Certifications $certifications,
    ) {}

    /**
     * Certifications.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Certifications;
    }

    /**
     * The permission the list of certifications asks, whose area a personal token its person narrowed must
     * be given for the group to be asked at all (API-18).
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::CertificationsCertificationView];
    }

    /**
     * The name and the description, searched.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection(self::COLLECTION, [SearchField::searchedText('name'), SearchField::searchedText('description')]);
    }

    /**
     * A certification.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Certification)->getAuditRecordType()];
    }

    /**
     * The certification itself.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        return [$record->publicId];
    }

    /**
     * Every certification, deleted ones among them, in the byte order of their ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $query = Certification::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each certification by its name and description.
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

        return array_map(
            static fn (Certification $certification): SearchDocument => new SearchDocument($certification->public_id, ['name' => $certification->name, 'description' => $certification->description]),
            array_values(Certification::query()->whereIn('public_id', $ids)->orderBy('id')->get()->all()),
        );
    }

    /**
     * The name and the description, for a caller the list of certifications lets in; null for anyone else.
     * What a limited caller may see is held by the lines, as the list holds it.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        if (! $this->lists($caller)) {
            return null;
        }

        return new SearchQuery($this->collection(), $words, [new SearchWeight('name', 2), new SearchWeight('description')], [], $limit, $offset);
    }

    /**
     * A line for each certification found that the list gives this caller, by its name: one deleted is past.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->lists($caller)) {
            return [];
        }
        $found = [];
        $reached = $this->certifications->queryAuthorized($this->limits->getAuthorization($caller, Permission::CertificationsCertificationView))
            ->whereIn('certifications.public_id', array_map(static fn (SearchHit $hit): string => $hit->id, $hits))->get()->all();
        foreach ($reached as $certification) {
            $found[$certification->public_id] = $certification;
        }
        $lines = [];
        foreach ($hits as $hit) {
            $certification = $found[$hit->id] ?? null;
            if ($certification !== null) {
                $deleted = $certification->retired_at !== null;
                $lines[] = new SearchResult($hit->id, MarkedText::marking($certification->name, $hit->matched['name'] ?? []), $deleted ? new MarkedText('Deleted') : null, $deleted);
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may list the certifications: the answer the list's own operation is given.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function lists(Caller $caller): bool
    {
        return $this->permissions->checkOperation($caller, Permission::CertificationsCertificationView) === true;
    }
}
