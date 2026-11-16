<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchField;
use App\Contracts\Capabilities\SearchHit;
use App\Contracts\Capabilities\SearchWeight;
use App\Contracts\PermissionAnswer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Models\Permissions\Role;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchLine;

/**
 * Roles, for search (docs/design.md ADM-13, PRM-3): found by name. A document holds the name alone, of a
 * role in use: a retired role is read by no operation, so it has no document and draws no line. Only a
 * caller who may view roles asks, as their list asks, and each line is the role as its list reads it now.
 */
final readonly class RoleSearchSource implements SearchSource
{
    /**
     * @param  PermissionAnswer  $permissions  Whether the caller may view roles.
     * @param  RoleHoldings  $holdings  The roles in use.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private RoleHoldings $holdings,
    ) {}

    /**
     * Roles.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Roles;
    }

    /**
     * The name.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('roles', [SearchField::searchedText('name')]);
    }

    /**
     * A role.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Role)->auditRecordKind()];
    }

    /**
     * The role itself.
     *
     * @param  ChangedRecord  $record  A role.
     * @return list<string>
     */
    #[\Override]
    public function fedBy(ChangedRecord $record): array
    {
        return [$record->publicId];
    }

    /**
     * Every role in use, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function ids(?string $after, int $limit): array
    {
        $query = $this->holdings->inUse()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each role's name, while it is in use.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function documents(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(array_map(
            static fn (Role $role): SearchDocument => new SearchDocument($role->public_id, ['name' => $role->name]),
            $this->holdings->inUse()->whereIn('public_id', $ids)->orderBy('id')->get(['public_id', 'name'])->all(),
        ));
    }

    /**
     * The name, for a caller who may view roles.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function ask(Caller $caller, string $words, int $limit, int $offset): ?SearchAsk
    {
        if (! $this->mayView($caller)) {
            return null;
        }

        return new SearchAsk($this->collection(), $words, [new SearchWeight('name')], [], $limit, $offset);
    }

    /**
     * A line for each role found that is in use, by its name as it is now.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchLine>
     */
    #[\Override]
    public function lines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->mayView($caller)) {
            return [];
        }
        $names = $this->holdings->inUse()->whereIn('public_id', array_map(static fn (SearchHit $hit): string => $hit->id, $hits))->pluck('name', 'public_id')->all();
        $lines = [];
        foreach ($hits as $hit) {
            $name = $names[$hit->id] ?? null;
            if (is_string($name)) {
                $lines[] = new SearchLine($hit->id, MarkedText::marking($name, $hit->matched['name'] ?? []));
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may view roles.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function mayView(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::SystemRoleView) === true;
    }
}
