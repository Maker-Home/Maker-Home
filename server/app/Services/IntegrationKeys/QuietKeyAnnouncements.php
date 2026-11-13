<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Models\IntegrationKeys\IntegrationKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * Announces what the stamps make true of the keys expected to call (docs/design.md INT-14): a key gone
 * quiet, `integration.quiet`, and a quiet key heard from again, `integration.heard`, each once. It
 * decides nothing: quiet is {@see KeyHealth}'s answer, and heard is a call stamped after the quiet was
 * announced.
 *
 * Each announcement is claimed in `key_activity` in the transaction that announces it, so a second run
 * finds the claim and announces nothing: quiet is claimed by stamping when it was announced, heard by
 * clearing that stamp. A claim whose key is no longer expected to call, or no longer live, is cleared
 * with nothing announced. A run answers the heard before the quiet, so a key heard from and quiet again
 * since is announced both ways in the one run.
 */
final readonly class QuietKeyAnnouncements
{
    /**
     * @param  ConnectionInterface  $database  The transaction of each announcement.
     * @param  IntegrationKeyService  $keys  The keys expected to call.
     * @param  KeyHealth  $health  Quiet, the stamps and the claims.
     * @param  HookAnnouncer  $hooks  Announces.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private IntegrationKeyService $keys,
        private KeyHealth $health,
        private HookAnnouncer $hooks,
        private ClockInterface $clock,
    ) {}

    /**
     * Announce every key heard from again, then every key gone quiet, that is not announced yet.
     *
     * @return array{heard: int, quiet: int} How many of each were announced now.
     */
    public function announce(): array
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $heard = 0;
        foreach ($this->health->announcedQuiet() as $rowId) {
            $key = $this->keys->byRowId($rowId);
            if ($key !== null && $this->answerClaim($key, $now)) {
                $heard++;
            }
        }
        $quiet = 0;
        $expected = $this->keys->expected();
        $facts = $this->health->of($expected);
        foreach ($expected as $key) {
            if (($facts[$key->id] ?? null)?->quiet === true && $this->announceQuiet($key, $now, $facts[$key->id]->lastCalledAt)) {
                $quiet++;
            }
        }

        return ['heard' => $heard, 'quiet' => $quiet];
    }

    /**
     * Announce a quiet key heard from, when it has called since its quiet was announced; clear the
     * claim of a key no longer expected to call or no longer live.
     *
     * @param  IntegrationKey  $key  A key whose quiet was announced.
     * @param  CarbonImmutable  $now  The time of the run.
     * @return bool Whether heard was announced now.
     */
    private function answerClaim(IntegrationKey $key, CarbonImmutable $now): bool
    {
        return $this->database->transaction(function () use ($key, $now): bool {
            $claimedAt = $this->health->quietAnnouncedAt($key);
            if ($claimedAt === null) {
                return false;
            }
            $lastCalledAt = $this->health->ofOne($key)->lastCalledAt;
            if ($lastCalledAt !== null && $lastCalledAt->greaterThan($claimedAt)) {
                if (! $this->health->releaseQuiet($key, $claimedAt)) {
                    return false;
                }
                $this->hooks->announce(HookName::IntegrationHeard, [
                    'integrationKeyId' => $key->public_id,
                    'lastCalledAt' => $lastCalledAt->format('Y-m-d\TH:i:s\Z'),
                ]);

                return true;
            }
            if ($key->expected_every_seconds === null || ! $key->isLiveAt($now)) {
                $this->health->releaseQuiet($key, $claimedAt);
            }

            return false;
        });
    }

    /**
     * Announce a key gone quiet, unless it was announced already.
     *
     * @param  IntegrationKey  $key  A quiet key.
     * @param  CarbonImmutable  $now  The time of the run, which the claim records.
     * @param  ?CarbonImmutable  $lastCalledAt  When it last called.
     * @return bool Whether it was announced now.
     */
    private function announceQuiet(IntegrationKey $key, CarbonImmutable $now, ?CarbonImmutable $lastCalledAt): bool
    {
        return $this->database->transaction(function () use ($key, $now, $lastCalledAt): bool {
            if (! $this->health->claimQuiet($key, $now)) {
                return false;
            }
            $this->hooks->announce(HookName::IntegrationQuiet, [
                'integrationKeyId' => $key->public_id,
                'lastCalledAt' => $lastCalledAt?->format('Y-m-d\TH:i:s\Z'),
                'expectedEverySeconds' => $key->expected_every_seconds,
            ]);

            return true;
        });
    }
}
