<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Authorizer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Models\Programs\Program;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Documents\MarkdownText;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;

/**
 * What the programs part offers search (docs/design.md ADM-13, D212): the group Programs, found by an admin
 * who may see the programs. A document holds a program's name and description, and nothing else. The lines
 * are the final check: each program is read again as a program's own read gives it, and one retired is
 * past, drawn greyed and last.
 */
final readonly class ProgramsSearchSource implements SearchSource
{
    /** The collection's name at the engine. */
    public const string COLLECTION = 'programs';

    /**
     * @param  Authorizer  $permissions  Who may see the programs.
     */
    public function __construct(private Authorizer $permissions) {}

    /**
     * Programs.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Programs;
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
        return [Permission::EventsProgramView, Permission::EventsProgramMineView];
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
     * A program.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Program)->getAuditRecordType()];
    }

    /**
     * The program itself.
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
     * Every program, retired ones among them, in the byte order of their ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $query = Program::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each program by its name and description.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        return array_map(static fn (Program $program): SearchDocument => new SearchDocument($program->public_id, ['name' => $program->name, 'description' => MarkdownText::plain($program->description)]), $this->programs($ids));
    }

    /**
     * The name and the description, for a caller who may see the programs; null for anyone else.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        if (! $this->seesPrograms($caller)) {
            return null;
        }

        return new SearchQuery($this->collection(), $words, [new SearchWeight('name', 2), new SearchWeight('description')], [], $limit, $offset);
    }

    /**
     * A line for each program found, by its name: one retired is past.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->seesPrograms($caller)) {
            return [];
        }
        $programs = [];
        foreach ($this->programs(array_map(static fn (SearchHit $hit): string => $hit->id, $hits)) as $program) {
            $programs[$program->public_id] = $program;
        }
        $lines = [];
        foreach ($hits as $hit) {
            $program = $programs[$hit->id] ?? null;
            if ($program !== null) {
                $lines[] = new SearchResult($hit->id, MarkedText::marking($program->name, $hit->matched['name'] ?? []), $program->retired_at === null ? null : new MarkedText('Retired'), $program->retired_at !== null);
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may see the programs.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function seesPrograms(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::EventsProgramView) === true;
    }

    /**
     * The programs of some ids, in one read.
     *
     * @param  list<string>  $ids  The public ids.
     * @return list<Program>
     */
    private function programs(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(Program::query()->whereIn('public_id', $ids)->orderBy('id')->get()->all());
    }
}
