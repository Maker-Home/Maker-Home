<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiPool;
use App\ApiClient\Capability;
use App\ApiClient\PendingCall;
use App\ApiClient\Plugin;
use App\ApiClient\PluginList;
use App\ApiClient\PluginState;
use App\Contracts\PooledReader;

/**
 * The accounting plugin that is on (docs/design.md PAY-15), as the pages of the books name it: its own name
 * where a page says where a record was posted ("Open in QuickBooks", "Set QuickBooks vendor"), and its id,
 * whose lists a picker searches (the expense accounts of a reimbursement's approval, the vendors of a person).
 * It is read once, by `listPlugins` for the type of accounting plugins that are on, and only for a person
 * who may list plugins; for anyone else, and where none is on, there is none, and a page says "the books"
 * and draws no picker. It is bound for the request ({@see PooledReader}).
 */
final class AccountingPlugin implements PooledReader
{
    /** The books' name where no accounting plugin is known. */
    public const string BOOKS = 'the books';

    /** @var ?PendingCall<PluginList> The read, once asked; null until then, and where the person may not list plugins. */
    private ?PendingCall $asked = null;

    /** Whether it was asked. */
    private bool $done = false;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the person may list plugins.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Add the read of the accounting plugin that is on to the request's round, once, for a person who may
     * list plugins.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->done) {
            return;
        }
        $this->done = true;
        if ($this->access->mayCall('listPlugins')) {
            $this->asked = $this->pool->listPlugins(Capability::AccountingExporterInterface, PluginState::InUse);
        }
    }

    /**
     * The accounting plugin that is on; null where none is, or the person may not list plugins.
     */
    public function plugin(): ?Plugin
    {
        $this->ask();
        $answer = $this->asked?->answer();

        return $answer instanceof PluginList ? ($answer->items[0] ?? null) : null;
    }

    /**
     * The books' name: the accounting plugin's own, or "the books".
     */
    public function name(): string
    {
        return $this->plugin()->name ?? self::BOOKS;
    }
}
