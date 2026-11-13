<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use Illuminate\Database\ConnectionInterface;

/**
 * The hook announcer for tests: it keeps every hook announced, and refuses outside a transaction as the
 * real one does.
 */
final class RecordingHookAnnouncer implements HookAnnouncer
{
    /** @var list<array{HookName, array<string, string|int|bool|null>}> Every hook announced, in order. */
    public array $announced = [];

    /**
     * @param  ConnectionInterface  $database  The database whose transaction an announcement needs.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Keep the hook.
     *
     * @param  HookName  $hook  What happened.
     * @param  array<string, string|int|bool|null>  $about  What it is about.
     *
     * @throws \LogicException When no transaction is open.
     */
    #[\Override]
    public function announce(HookName $hook, array $about): void
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException("The hook {$hook->value} is announced outside a transaction.");
        }
        $this->announced[] = [$hook, $about];
    }
}
