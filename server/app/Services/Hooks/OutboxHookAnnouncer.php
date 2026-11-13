<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\HookName;
use App\Enums\LogContextKey;
use App\Jobs\Hooks\FanOutHook;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookQueue;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Log\Context\Repository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The hook announcer (docs/design.md INT-7, MIG-22): the one way a part says that something happened.
 *
 * It refuses outside a transaction. In one, it writes the hook's row in the outbox and pushes the one job
 * that fans it out, both in the caller's transaction: the queue is the database's, never held back for
 * the commit, so a change rolled back leaves neither and a change committed has both. Who caused the hook
 * and the request it came from are taken from the actor acting and Laravel's Context. Work whose actor
 * is an import announces nothing, so a record brought in is never announced. The fields the part says
 * changed travel on the row to every delivery.
 */
final readonly class OutboxHookAnnouncer implements HookAnnouncer
{
    /**
     * @param  ConnectionInterface  $database  The connection whose transaction the hook joins.
     * @param  ActorContext  $actors  Who is acting.
     * @param  Repository  $context  Laravel's Context, which holds the request id.
     * @param  PublicIdGenerator  $ids  Makes the hook's id.
     * @param  ClockInterface  $clock  When it happened.
     * @param  HookOutbox  $outbox  The outbox.
     * @param  Dispatcher  $bus  Pushes the fan-out job.
     * @param  HookQueue  $queue  The queue it goes on.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ActorContext $actors,
        private Repository $context,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private HookOutbox $outbox,
        private Dispatcher $bus,
        private HookQueue $queue,
        private LoggerInterface $log,
    ) {}

    /**
     * Announce one hook.
     *
     * @param  HookName  $hook  What happened.
     * @param  array<string, string|int|bool|null>  $about  The public ids and plain facts it is about.
     * @param  list<string>  $changedFields  The API's names of the fields that changed.
     *
     * @throws \LogicException When no transaction is open, a key ending in `Id` holds no public id, or a
     *                         changed field is not a lowerCamelCase name or is given twice.
     * @throws \JsonException When the payload cannot be written as JSON.
     */
    #[\Override]
    public function announce(HookName $hook, array $about, array $changedFields = []): void
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException("The hook {$hook->value} is announced outside a transaction: a hook is written with its change.");
        }
        $actor = $this->actors->current();
        if ($actor?->origin === ActorOrigin::Import) {
            return;
        }
        $parts = HookAnnouncement::split($about);
        HookAnnouncement::checkChangedFields($changedFields);
        $requestId = $actor->requestId ?? $this->context->get(LogContextKey::RequestId->value);
        $announcement = new HookAnnouncement(
            $this->ids->next(),
            $hook,
            HookAnnouncement::VERSION,
            CarbonImmutable::instance($this->clock->now())->utc()->toDateTimeImmutable(),
            $parts['ids'],
            $changedFields,
            $parts['facts'],
            is_string($requestId) ? $requestId : null,
            $actor->personId ?? $actor?->forPersonId,
            $actor?->integrationKeyId,
        );
        $this->outbox->record($announcement);
        $this->bus->dispatch((new FanOutHook($announcement->hookId->value))->onQueue($this->queue->name));
        $this->log->debug('Hook announced', ['hookId' => $announcement->hookId->value, 'hook' => $hook->value]);
    }
}
