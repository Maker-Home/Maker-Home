<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\Catalogue\QueueKey;

/**
 * The queues the parts have declared (docs/design.md QUE-1, QUE-3): each part that owns a queue's fact
 * declares it here from its own service provider's `boot()`, so no list of queues is kept in one file.
 *
 *     $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::GoneQuiet, ...));
 *
 * A key is declared once; a queue of the catalogue that no part declares has no items and is not
 * listed.
 */
final class QueueDeclarations
{
    /** @var array<string, QueueDeclaration> By the queue's key. */
    private array $declared = [];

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
        $this->declared[$declaration->key->value] = $declaration;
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
