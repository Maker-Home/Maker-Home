<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\RandomSource;
use App\Enums\Sessions\SessionPriceFor;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPass;
use App\Support\Database\RuntimeEnvironment;
use App\Support\PublicId;
use App\Support\Registrations\SessionPassText;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The session passes (EVT-33, EVT-35, SEC-36): the one place they are issued and superseded, and where a
 * registration's passes, whose a scanned pass is and the registration of a pass are read.
 *
 * A pass is issued only for a registration priced as a nonmember's: a member shows their own badge
 * (EVT-36). Its text is made from 256 bits of the system's random source in the worker that sends the
 * message it goes in, and handed back once, to be put in that message; the record keeps its fingerprint
 * alone, under a unique index. A send tried again issues one more, and the one issued before keeps
 * working, so a retry never stops a pass that was delivered; a new pass asked for supersedes those issued
 * before it was asked for, in the transaction that issues it, and a superseded pass is never brought back.
 * Whether a pass lets anyone in is worked out from its registration at the moment it is shown, never kept
 * here. The log names a pass by its id and never by its text. A development environment issues its sample
 * pass with a text it names; production refuses that, so there a pass's text comes only from the random
 * source.
 */
final readonly class SessionPasses
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is
     *                                                    asked at each call.
     * @param  RandomSource  $random  Makes each pass's text.
     * @param  ClockInterface  $clock  The time now.
     * @param  RuntimeEnvironment  $environment  Where this runs, for the pass production refuses.
     * @param  LoggerInterface  $log  Says that a pass was issued or superseded, by its id.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RandomSource $random,
        private ClockInterface $clock,
        private RuntimeEnvironment $environment,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether a registration is given a pass: it is priced as a nonmember's (EVT-33, EVT-36).
     *
     * @param  Registration  $registration  The registration.
     */
    public static function isFor(Registration $registration): bool
    {
        return $registration->price_for === SessionPriceFor::Nonmember;
    }

    /**
     * Issue a pass for a registration. The caller has its actor set and holds no transaction it would
     * roll the pass back with after the pass was sent.
     *
     * @param  Registration  $registration  A registration priced as a nonmember's.
     * @return SessionPassText The pass's text, which goes into its message this once.
     *
     * @throws \LogicException For a registration priced as a member's.
     */
    public function issue(Registration $registration): SessionPassText
    {
        $text = SessionPassText::made($this->random);
        $this->connections->connection()->transaction(fn (): SessionPass => $this->saveNew($registration, $text));

        return $text;
    }

    /**
     * Issue a new pass for a registration in place of those issued up to a row key, in one transaction:
     * they stop working now, and the new one is handed back. A pass issued after that key, by a send of
     * the same new pass tried again, keeps working. The caller has its actor set.
     *
     * @param  Registration  $registration  A registration priced as a nonmember's.
     * @param  int  $upTo  The row key of the last pass issued when the new one was asked for.
     * @return SessionPassText The new pass's text, which goes into its message this once.
     *
     * @throws \LogicException For a registration priced as a member's.
     */
    public function reissue(Registration $registration, int $upTo): SessionPassText
    {
        $text = SessionPassText::made($this->random);
        $this->connections->connection()->transaction(function () use ($registration, $upTo, $text): void {
            $now = CarbonImmutable::instance($this->clock->now())->utc();
            $working = SessionPass::query()->where('registration_id', $registration->id)->where('id', '<=', $upTo)
                ->whereNull('replaced_at')->orderBy('id')->lockForUpdate()->get();
            foreach ($working as $pass) {
                $pass->replaced_at = $now;
                $pass->save();
                $this->log->info('Session pass replaced', ['sessionPassId' => $pass->public_id, 'registrationId' => $registration->public_id]);
            }
            $this->saveNew($registration, $text);
        });

        return $text;
    }

    /**
     * Issue a pass whose text is given, as a development environment issues the sample pass it names. The
     * caller has its actor set.
     *
     * @param  Registration  $registration  A registration priced as a nonmember's.
     * @param  SessionPassText  $text  Its text, which no pass has yet.
     *
     * @throws \LogicException In production, where every pass's text comes from the random source; for a
     *                         registration priced as a member's.
     */
    public function issueKnown(Registration $registration, SessionPassText $text): SessionPass
    {
        if ($this->environment->isProduction()) {
            throw new \LogicException('A session pass with a given text is issued only in development and in a test run.');
        }

        return $this->connections->connection()->transaction(fn (): SessionPass => $this->saveNew($registration, $text));
    }

    /**
     * The row key of the last pass issued for a registration that still works, which a new pass supersedes
     * with every one before it; null where none works.
     *
     * @param  Registration  $registration  The registration.
     */
    public function lastWorking(Registration $registration): ?int
    {
        $key = SessionPass::query()->where('registration_id', $registration->id)->whereNull('replaced_at')->max('id');

        return $key === null ? null : (int) $key;
    }

    /**
     * When each of some registrations was last issued a pass that still works, in one read.
     *
     * @param  list<int>  $registrationKeys  The registrations' row keys.
     * @return array<int, CarbonImmutable> By registration's row key; one with no working pass is left out.
     */
    public function issuedAtOf(array $registrationKeys): array
    {
        if ($registrationKeys === []) {
            return [];
        }
        $found = [];
        $rows = SessionPass::query()->whereIn('registration_id', $registrationKeys)->whereNull('replaced_at')
            ->selectRaw('registration_id, max(issued_at) as last_issued_at')->groupBy('registration_id')->get();
        foreach ($rows as $row) {
            $found[(int) $row->getAttribute('registration_id')] = CarbonImmutable::parse((string) $row->getAttribute('last_issued_at'))->utc();
        }

        return $found;
    }

    /**
     * The pass a text is, superseded or not, as the samples ask so as not to issue one twice.
     *
     * @param  SessionPassText  $text  The text.
     */
    public function ofText(SessionPassText $text): ?SessionPass
    {
        return SessionPass::query()->where('fingerprint', $text->fingerprint())->first();
    }

    /**
     * Whose a scanned text is as a session pass that works: the pass's row key and the public id of the
     * person its registration is for, whatever state the registration is in (SEC-10, SEC-36). Every text
     * costs one read by its fingerprint, whatever its shape, so a text of another shape, a pass never
     * issued and a superseded pass are told apart by nothing.
     *
     * @param  string  $presented  The text as it was scanned, a secret.
     * @return ?array{sessionPassKey: int, personId: PublicId} Null for any text that is no pass that works.
     */
    public function holderOf(#[\SensitiveParameter] string $presented): ?array
    {
        $registrations = (new Registration)->getTable();
        $passes = (new SessionPass)->getTable();
        $row = SessionPass::query()
            ->join($registrations, "{$registrations}.id", '=', "{$passes}.registration_id")
            ->join('people', 'people.id', '=', "{$registrations}.person_id")
            ->where("{$passes}.fingerprint", hash('sha256', $presented))
            ->whereNull("{$passes}.replaced_at")
            ->first(["{$passes}.id as pass_key", 'people.public_id as holder_public_id']);
        $holder = $row === null ? null : PublicId::fromText((string) $row->getAttribute('holder_public_id'));

        return $row === null || ! $holder instanceof PublicId ? null : ['sessionPassKey' => (int) $row->getAttribute('pass_key'), 'personId' => $holder];
    }

    /**
     * The registration a session pass is for, superseded or not and whatever state the registration is in,
     * as the roster asks of a pass shown to it (POR-12).
     *
     * @param  int  $sessionPassKey  The pass's row key, as its resolver answered it.
     * @return ?Registration Null where no pass has that key.
     */
    public function registrationOf(int $sessionPassKey): ?Registration
    {
        return Registration::query()
            ->whereIn('id', static fn (QueryBuilder $passes): QueryBuilder => $passes->select('registration_id')->from((new SessionPass)->getTable())->where('id', $sessionPassKey))
            ->first();
    }

    /**
     * Save a new pass with its text's fingerprint, inside the caller's transaction.
     *
     * @param  Registration  $registration  The registration it is for.
     * @param  SessionPassText  $text  Its text.
     *
     * @throws \LogicException For a registration priced as a member's.
     */
    private function saveNew(Registration $registration, SessionPassText $text): SessionPass
    {
        if (! self::isFor($registration)) {
            throw new \LogicException('A session pass is issued only for a registration priced as a nonmember\'s: a member shows their badge.');
        }
        $pass = new SessionPass([
            'registration_id' => $registration->id,
            'fingerprint' => $text->fingerprint(),
            'replaced_at' => null,
        ]);
        $pass->save();
        $this->log->info('Session pass issued', ['sessionPassId' => $pass->public_id, 'registrationId' => $registration->public_id]);

        return $pass;
    }
}
