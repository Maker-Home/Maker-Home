<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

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
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchLine;

/**
 * Integration keys, for search (docs/design.md ADM-13, INT-14): every key the list of keys gives, found by
 * name. A document holds the name alone, never the key's text, its short id or its secret's fingerprint.
 * Only a caller who may view keys asks, as their list asks, and each line is read through the answers the
 * list gives, for this caller: the name, and whether the key works. A key revoked or ended is past.
 */
final readonly class IntegrationKeySearchSource implements SearchSource
{
    /**
     * @param  PermissionAnswer  $permissions  Whether the caller may view keys.
     * @param  KeyAnswers  $answers  A key as the list of keys gives it.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private KeyAnswers $answers,
    ) {}

    /**
     * Keys.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::IntegrationKeys;
    }

    /**
     * The name.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('integrationKeys', [SearchField::searchedText('name')]);
    }

    /**
     * A key.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new IntegrationKey)->auditRecordKind()];
    }

    /**
     * The key itself.
     *
     * @param  ChangedRecord  $record  A key.
     * @return list<string>
     */
    #[\Override]
    public function fedBy(ChangedRecord $record): array
    {
        return [$record->publicId];
    }

    /**
     * Every key, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function ids(?string $after, int $limit): array
    {
        $query = IntegrationKey::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each key's name.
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
            static fn (IntegrationKey $key): SearchDocument => new SearchDocument($key->public_id, ['name' => $key->name]),
            IntegrationKey::query()->whereIn('public_id', $ids)->orderBy('id')->get(['public_id', 'name'])->all(),
        ));
    }

    /**
     * The name, for a caller who may view keys.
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
     * A line for each key found, as the list of keys gives it to this caller: its name, and whether it works, past where it was revoked or ended.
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
        $keys = array_values(IntegrationKey::query()->whereIn('public_id', array_map(static fn (SearchHit $hit): string => $hit->id, $hits))->orderBy('id')->get()->all());
        $answers = [];
        foreach ($this->answers->of($keys, $caller) as $answer) {
            $answers[$answer->id->value] = $answer;
        }
        $lines = [];
        foreach ($hits as $hit) {
            $answer = $answers[$hit->id] ?? null;
            if ($answer !== null) {
                $words = match ($answer->state) {
                    IntegrationKeyState::Working => 'Works',
                    IntegrationKeyState::Ended => 'Ended',
                    IntegrationKeyState::Revoked => 'Revoked',
                };
                $lines[] = new SearchLine($hit->id, MarkedText::marking($answer->name, $hit->matched['name'] ?? []), new MarkedText($words), $answer->state !== IntegrationKeyState::Working);
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may view keys.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function mayView(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::SystemIntegrationKeyView) === true;
    }
}
