<?php

declare(strict_types=1);

namespace App\Services\CheckoutGuard;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CheckoutGuard\CheckoutGuardPauseCause;
use App\Enums\CredentialType;
use App\Enums\LogContextKey;
use App\Models\CheckoutGuard\CheckoutPause;
use App\Support\Audit\Actor;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Log\Context\Repository;
use Psr\Clock\ClockInterface;

/**
 * The pauses of public checkout (docs/design.md SEC-12, SEC-29): the one place one is made, found and
 * resumed.
 *
 * At most one pause holds at a time; the database holds that with a unique index, so a second pause
 * asked for while one holds is the one that holds, whoever made either, and however close together they
 * came. An admin's pause and resume are made inside their operation's transaction, under its actor; an
 * admin's pause is saved in a savepoint, so a pause that landed beside it is read and answered, never a
 * server error. A pause the guard makes by itself is made in a transaction of its own, as the system,
 * with its cause (AUD-4), and only outside any transaction, since the guard makes it once a count is
 * written and that is after the outermost transaction has ended.
 *
 * The guard, which the application keeps for the life of a process, holds this class, so Laravel's
 * Context is asked for at each pause the guard makes and never kept: a worker is given a new Context for
 * each job it takes, and the pause names the request it was made in.
 *
 * While the table's migration is pending checkout counts as paused: the guard's own default refuses, and
 * so does its record that cannot be read.
 */
final readonly class CheckoutPauses
{
    /** PostgreSQL's code for a table that does not exist: the migration still pending. */
    private const string UNDEFINED_TABLE = '42P01';

    /** PostgreSQL's code for a unique index refusing a row: a pause already holds. */
    private const string UNIQUE_VIOLATION = '23505';

    /** The cause the audit trail records for a pause the guard made by itself. */
    public const string SYSTEM_CAUSE = 'checkoutDeclines';

    /**
     * @param  ClockInterface  $clock  The time now.
     * @param  ConnectionResolverInterface  $connections  The transaction of a pause the guard makes, and an admin's savepoint. Its default connection is asked at each call.
     * @param  ActorContext  $actors  Who acts for a pause the guard makes: the system.
     * @param  \Closure(): Repository  $context  Laravel's Context as it stands now, which holds the request id the
     *                                           system's pause is recorded under.
     */
    public function __construct(
        private ClockInterface $clock,
        private ConnectionResolverInterface $connections,
        private ActorContext $actors,
        private \Closure $context,
    ) {}

    /**
     * The pause that holds now.
     *
     * @return CheckoutPause|false|null Null when none holds; false while the table cannot be read, which
     *                                  the guard takes as paused.
     */
    public function current(): CheckoutPause|false|null
    {
        try {
            return CheckoutPause::query()->whereNull('resumed_at')->first();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return false;
            }

            throw $exception;
        }
    }

    /**
     * The pause that was resumed last, so a count toward a new pause or closing starts from its resume.
     */
    public function lastResumed(): ?CheckoutPause
    {
        return CheckoutPause::query()->whereNotNull('resumed_at')->orderByDesc('resumed_at')->first();
    }

    /**
     * Pause public checkout by an admin's step, or answer the pause that already holds. The caller is
     * inside the operation's transaction, with its actor set.
     *
     * @param  string  $reason  Why, as the admin wrote it.
     *
     * @throws QueryException When the save fails for any reason but a pause that landed beside it.
     */
    public function pauseByHand(string $reason): CheckoutPause
    {
        $holding = $this->holdingLocked();
        if ($holding !== null) {
            return $holding;
        }
        try {
            return $this->connections->connection()->transaction(function () use ($reason): CheckoutPause {
                $pause = new CheckoutPause([
                    'cause' => CheckoutGuardPauseCause::ByHand,
                    'reason' => $reason,
                    'paused_at' => $this->now(),
                ]);
                $pause->save();

                return $pause;
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() !== self::UNIQUE_VIOLATION) {
                throw $exception;
            }

            return CheckoutPause::query()->whereNull('resumed_at')->lockForUpdate()->firstOrFail();
        }
    }

    /**
     * Pause public checkout by the guard itself, as the system, in a transaction of its own.
     *
     * @param  CheckoutGuardPauseCause  $cause  Why the guard paused it: its declines, or no challenge to be had.
     * @param  string  $reason  Why, in the guard's words, which name no value.
     * @return ?CheckoutPause The pause made; null when one already held, which then stands.
     *
     * @throws \LogicException When a transaction is open, where the pause would roll back with it, or the
     *                         cause is an admin's.
     */
    public function pauseByItself(CheckoutGuardPauseCause $cause, string $reason): ?CheckoutPause
    {
        if ($cause === CheckoutGuardPauseCause::ByHand) {
            throw new \LogicException('The guard pauses checkout for a cause of its own.');
        }
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('The guard pauses checkout outside any transaction, so the pause stands whatever becomes of the call.');
        }
        $requestId = ($this->context)()->get(LogContextKey::RequestId->value);
        $system = new Actor(
            origin: ActorOrigin::Job,
            type: ActorType::System,
            credentialType: CredentialType::None,
            requestId: is_string($requestId) ? $requestId : null,
            cause: self::SYSTEM_CAUSE,
        );
        try {
            return $this->actors->actingAs($system, fn (): ?CheckoutPause => $this->connections->connection()->transaction(function () use ($cause, $reason): ?CheckoutPause {
                if (CheckoutPause::query()->whereNull('resumed_at')->exists()) {
                    return null;
                }
                $pause = new CheckoutPause([
                    'cause' => $cause,
                    'reason' => $reason,
                    'paused_at' => $this->now(),
                ]);
                $pause->save();

                return $pause;
            }));
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNIQUE_VIOLATION) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Resume public checkout now, ending the pause that holds; with none holding nothing changes. The
     * caller is inside the operation's transaction, with its actor set.
     */
    public function resume(): void
    {
        $holding = $this->holdingLocked();
        if ($holding === null) {
            return;
        }
        $holding->resumed_at = $this->now();
        $holding->save();
    }

    /**
     * The pause that holds now, its row locked until the transaction ends, as an admin's pause and resume
     * take it before they write; null when none holds. Called inside a transaction.
     */
    public function holdingLocked(): ?CheckoutPause
    {
        return CheckoutPause::query()->whereNull('resumed_at')->lockForUpdate()->first();
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
