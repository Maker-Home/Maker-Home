<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;

/**
 * The queues the parts have declared (docs/design.md QUE-1, QUE-3): each part that owns a queue's fact
 * declares it here from its own service provider's `boot()`, so no list of queues is kept in one file.
 *
 *     $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::GoneQuiet, ...));
 *
 * A key is declared once; a queue of the catalogue that no part declares has no items and is not
 * listed. A part whose records also belong in a queue another part declares adds its reader to it, before
 * or after the declaration, whichever part boots first:
 *
 *     $this->app->make(QueueDeclarations::class)->addReader(QueueKey::PaymentsWithNoMember, ...);
 */
final class QueueDeclarations
{
    /** @var array<string, QueueDeclaration> By the queue's key. */
    private array $declared = [];

    /** @var array<string, list<\Closure(): QueueReader>> The readers added to a queue not declared yet, by its key. */
    private array $added = [];

    /**
     * Declare a queue.
     *
     * @param  QueueDeclaration  $declaration  The queue.
     *
     * @throws \LogicException When its key is declared already.
     */
    public function declare(QueueDeclaration $declaration): void
    {
        if (isset($this->declared[$declaration->key->value])) {
            throw new \LogicException("The queue {$declaration->key->value} is declared twice.");
        }
        foreach ($this->added[$declaration->key->value] ?? [] as $reader) {
            $declaration = $declaration->joinedWith($reader);
        }
        unset($this->added[$declaration->key->value]);
        $this->declared[$declaration->key->value] = $declaration;
    }

    /**
     * Add a second reader to a queue another part declares, so the queue's items are both readers'.
     *
     * @param  QueueKey  $key  The queue.
     * @param  \Closure(): QueueReader  $reader  Makes the reader.
     */
    public function addReader(QueueKey $key, \Closure $reader): void
    {
        if (isset($this->declared[$key->value])) {
            $this->declared[$key->value] = $this->declared[$key->value]->joinedWith($reader);

            return;
        }
        $this->added[$key->value][] = $reader;
    }

    /**
     * A declared queue by its key; null when no part declared it.
     *
     * @param  QueueKey  $key  The key.
     */
    public function find(QueueKey $key): ?QueueDeclaration
    {
        return $this->declared[$key->value] ?? null;
    }

    /**
     * Every declared queue, in the catalogue's order.
     *
     * @return list<QueueDeclaration>
     */
    public function all(): array
    {
        $all = [];
        foreach (QueueKey::cases() as $key) {
            if (isset($this->declared[$key->value])) {
                $all[] = $this->declared[$key->value];
            }
        }

        return $all;
    }
}
