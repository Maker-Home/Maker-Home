<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * What a notice to a role calls the record its hook is about (docs/design.md D127, NTF-5): the board's
 * starting role holds no permission of the System area, so a holder cannot open a plugin, a key, a webhook or a role to
 * learn which one an id is. Each part adds how its records are named, by the name the hook gives the id
 * (`pluginId`, `integrationKeyId`, `webhookSubscriptionId`, `roleId`), in its own service provider, and
 * a notice then names the record with its id beside it. A name is what an admin called the record, or for
 * an outgoing webhook the host it sends to: nothing of a person.
 */
final class RecordNames
{
    /** @var array<string, \Closure(string): ?string> How each part names its records, by the hook's name for the id. */
    private array $namers = [];

    /**
     * Add how the records a hook's id names are named.
     *
     * @param  string  $idName  The hook's name for the id, such as `pluginId`.
     * @param  \Closure(string): ?string  $namer  The record's name from its public id; null for one not found.
     *
     * @throws \LogicException When the id's name already has a namer.
     */
    public function add(string $idName, \Closure $namer): void
    {
        if (isset($this->namers[$idName])) {
            throw new \LogicException("Records named by {$idName} already have a name.");
        }
        $this->namers[$idName] = $namer;
    }

    /**
     * The record as a notice names it: its name with its id beside it, or its id alone where no part
     * names such records or the record is not found.
     *
     * @param  string  $idName  The hook's name for the id.
     * @param  string  $id  The id, as the hook carries it; empty for none.
     */
    public function shown(string $idName, string $id): string
    {
        $namer = $this->namers[$idName] ?? null;
        $name = $id === '' || $namer === null ? null : $namer($id);
        $name = $name === null ? '' : trim((string) preg_replace('/\s+/', ' ', $name));

        return $name === '' ? $id : $name.' ('.$id.')';
    }
}
