<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Authorizer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Search\SearchFieldType;
use App\Enums\Sessions\ProgramType;
use App\Models\Programs\Program;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Documents\MarkdownText;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCondition;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;

/**
 * What the programs part offers search (docs/design.md ADM-13, D212, EVT-17): the group Programs. A document
 * holds a program's name and description, searched, and its type and whether it is retired, which an ask is
 * kept to.
 *
 * An admin who may see the programs finds every one, and one retired is past, drawn greyed and last. Anyone
 * else signed in finds the programs of type Class that are not retired, as the Classes page lists them, since
 * a person reads any class not retired by its id ({@see ProgramListVisibility::readsProgram()}); a caller with
 * no person finds nothing. The lines are the final check: each program is read again from its record, and to
 * anyone but such an admin a line is given only for a class not retired.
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
     * The name and the description, searched, and the type and whether it is retired, which an ask is kept to.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection(self::COLLECTION, [
            SearchField::searchedText('name'),
            SearchField::searchedText('description'),
            SearchField::condition('type', SearchFieldType::Text),
            SearchField::condition('retired', SearchFieldType::Boolean),
        ]);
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
     * Each program by its name and description, with its type and whether it is retired.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        return array_map(static fn (Program $program): SearchDocument => new SearchDocument($program->public_id, [
            'name' => $program->name,
            'description' => MarkdownText::plain($program->description),
            'type' => $program->type->value,
            'retired' => $program->retired_at !== null,
        ]), $this->programs($ids));
    }

    /**
     * The name and the description: of every program, for a caller who may see the programs; of the classes
     * not retired, for anyone else signed in; null for a caller with no person.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        $weights = [new SearchWeight('name', 2), new SearchWeight('description')];
        if ($this->seesPrograms($caller)) {
            return new SearchQuery($this->collection(), $words, $weights, [], $limit, $offset);
        }
        if ($caller->signedInPersonId() === null) {
            return null;
        }

        return new SearchQuery($this->collection(), $words, $weights, [
            SearchCondition::equals('type', ProgramType::ClassProgram->value),
            SearchCondition::equals('retired', false),
        ], $limit, $offset);
    }

    /**
     * A line for each program found, by its name: to a caller who may see the programs, each one, and one
     * retired is past; to anyone else signed in, each class not retired; nothing to a caller with no person.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        if ($hits === []) {
            return [];
        }
        $all = $this->seesPrograms($caller);
        if (! $all && $caller->signedInPersonId() === null) {
            return [];
        }
        $programs = [];
        foreach ($this->programs(array_map(static fn (SearchHit $hit): string => $hit->id, $hits)) as $program) {
            if ($all || ($program->type === ProgramType::ClassProgram && $program->retired_at === null)) {
                $programs[$program->public_id] = $program;
            }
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
