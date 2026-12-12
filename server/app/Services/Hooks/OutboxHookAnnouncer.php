<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\HookName;
use App\Jobs\Hooks\FanOutHook;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookQueue;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The hook announcer (docs/design.md INT-7, MIG-22): the one way a part says that something happened.
 *
 * It refuses outside a transaction. In one, it writes the hook's row in the outbox and pushes the one job
 * that fans it out, both in the caller's transaction: the queue is the database's, never held back for
 * the commit, so a change rolled back leaves neither and a change committed has both. Who caused the hook
 * and the request it came from, with the first-party frontend that request came through, are taken from
 * the actor acting, which every way in (a request, a queued job, a scheduled job, the command line) sets
 * with its request id, and never from Laravel's Context: the
 * announcer lives as long as its process, and a worker replaces the Context before every job. Work whose actor
 * is an import announces nothing, so a record brought in is never announced. The fields the part says
 * changed travel on the row to every delivery.
 */
final readonly class OutboxHookAnnouncer implements HookAnnouncer
{
    /**
     * @param  ConnectionResolverInterface  $connections  The connection whose transaction the hook joins. Its default connection is asked at each call.
     * @param  ActorContext  $actors  Who is acting, and the request it came from.
     * @param  PublicIdGenerator  $ids  Makes the hook's id.
     * @param  ClockInterface  $clock  When it happened.
     * @param  HookOutbox  $outbox  The outbox.
     * @param  Dispatcher  $bus  Pushes the fan-out job.
     * @param  HookQueue  $queue  The queue it goes on.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ActorContext $actors,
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
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException("The hook {$hook->value} is announced outside a transaction: a hook is written with its change.");
        }
        $actor = $this->actors->current();
        if ($actor?->origin === ActorOrigin::Import) {
            return;
        }
        $parts = HookAnnouncement::split($about);
        HookAnnouncement::checkChangedFields($changedFields);
        $announcement = new HookAnnouncement(
            $this->ids->next(),
            $hook,
            HookAnnouncement::VERSION,
            CarbonImmutable::instance($this->clock->now())->utc()->toDateTimeImmutable(),
            $parts['ids'],
            $changedFields,
            $parts['details'],
            $actor?->requestId,
            $actor->personId ?? $actor?->forPersonId,
            $actor?->integrationKeyId,
            $actor?->frontendKeyId,
            $actor?->frontendOrigin,
        );
        $this->outbox->record($announcement);
        $this->bus->dispatch((new FanOutHook($announcement->hookId->value))->onQueue($this->queue->name));
        $this->log->debug('Hook announced', ['hookId' => $announcement->hookId->value, 'hook' => $hook->value]);
    }
}
