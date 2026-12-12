<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignIn\SignInSessionType;
use App\Enums\WorkingTable;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\Audit\WorkingStore;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\RequestMemo;
use App\Support\Database\BulkEnd;
use App\Support\Database\BulkEndResult;
use App\Support\Database\RuntimeEnvironment;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignIn\SignInSessionTypes;
use App\Support\SignIn\SignInSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * Sign-in sessions (docs/design.md SEC-21, API-15, API-18, SSO-13, D177): the one decider of whether a
 * session is live, and the one place one is made, proven, stamped and ended.
 *
 * Live is derived at the moment asked from the record, the stamp and the clock, by the rule of the
 * session's type ({@see SignInSessionTypes}): not ended; before its end, where it has one; used within
 * the type's idle limit and younger than its greatest age, where the type has them (a browser has both, a
 * personal token and a link's token end at their end, a link's also when idle); its person, where it
 * names one, standing and not suspended; and made after their latest suspension began, so a session that
 * a suspension ended stays ended though the listener that records the end never ran; and, for a browser,
 * made after the person's latest change of sign-in address that ends sessions, unless it is the session
 * that change was made in, so a change whose listener failed for good still ends the others (SEC-21). A
 * type with no rule has no live session. A link's session that stands for an address names no person,
 * and only its own limits end it (R56). Only a browser's session is listed as where a person is signed
 * in, and only a browser's ends with a change of sign-in address.
 * Ending writes the end on the record, through the audit path, and in the same transaction revokes
 * every token, renewal value and one-time code Passport issued under the session, by their subject, so
 * the guard refuses each at its next use. The last-used
 * stamp is a working row of its own, and so is the moment a role's powers lapsed for want of use, which
 * a later use cannot undo: only a second factor proven after it brings the powers back (SEC-21).
 */
final readonly class SignInSessionService implements SignInSessionRepository
{
    /** The device a personal token's session names. */
    public const string PERSONAL_TOKEN_DEVICE = 'Personal access token';

    /** How a moment is written to a working table: with its microseconds and its offset. */
    public const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The request's memo of each session's working stamp, by the session's row key. */
    private const string STAMP_AREA = self::class.'::stamp';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  The limits.
     * @param  SuspensionRepository  $suspensions  Whether a person is suspended.
     * @param  WorkingStore  $working  Writes the stamps and Passport's tables.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SignInAddressRepository  $addresses  The person's latest change of sign-in address.
     * @param  DevelopmentSignIns  $development  Whether a development sign-in starts the timers here.
     * @param  RuntimeEnvironment  $environment  Whether this is a developer's machine or a test run, where role powers may be lapsed by hand.
     * @param  SignInSessionTypes  $types  What keeps each type of session alive.
     * @param  BulkEnd  $bulkEnd  Ends everyone's, a session at a time.
     * @param  RequestMemo  $memo  Keeps a session and its stamp for a request that only reads, so that its several questions read each once.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private SuspensionRepository $suspensions,
        private WorkingStore $working,
        private CursorPager $pager,
        private SignInAddressRepository $addresses,
        private DevelopmentSignIns $development,
        private RuntimeEnvironment $environment,
        private SignInSessionTypes $types,
        private BulkEnd $bulkEnd,
        private RequestMemo $memo,
    ) {}

    /**
     * One page of the browsers a person is signed in on, live now, the newest first: what the person
     * sees as where they are signed in (SEC-21). Their personal tokens are listed apart.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<SignInSession>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        $now = $this->now();
        $idleSince = $now->subSeconds($this->settings->integer(SignInSettings::IDLE_SECONDS))->format(self::MOMENT_FORMAT);
        $bornSince = $now->subSeconds($this->settings->integer(SignInSettings::GREATEST_AGE_SECONDS))->format(self::MOMENT_FORMAT);
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = SignInSession::query()
            ->select('sign_in_sessions.*')
            ->leftJoin(WorkingTable::SignInSessionUses->value, 'sign_in_session_uses.sign_in_session_id', '=', 'sign_in_sessions.id')
            ->where('sign_in_sessions.person_id', $person->id)
            ->where('sign_in_sessions.type', SignInSessionType::Browser->value)
            ->whereNull('sign_in_sessions.ended_at')
            ->where('sign_in_sessions.created_at', '>', $bornSince)
            ->whereRaw('coalesce(sign_in_session_uses.last_used_at, sign_in_sessions.created_at) > ?', [$idleSince])
            ->orderByDesc('sign_in_sessions.id');

        /** @var Page<SignInSession>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Make a browser's session.
     *
     * @param  Person  $person  The person.
     * @param  SignInFactor  $factor  The factor proven.
     * @param  string  $device  The device and browser.
     * @param  string  $address  The caller's address.
     */
    #[\Override]
    public function start(Person $person, SignInFactor $factor, string $device, string $address): SignInSession
    {
        return $this->connections->connection()->transaction(function () use ($person, $factor, $device, $address): SignInSession {
            $session = new SignInSession([
                'person_id' => $person->id,
                'type' => SignInSessionType::Browser,
                'name' => null,
                'device' => $device,
                'made_from_address' => $address,
                'password_proven_at' => null,
                'emailed_link_proven_at' => null,
                'authenticator_code_proven_at' => null,
                'passkey_proven_at' => null,
                'development_sign_in_proven_at' => null,
                'expires_at' => null,
                'ended_at' => null,
                'end_reason' => null,
                'address' => null,
            ]);
            $session->setAttribute($factor->column(), $this->now());
            $session->save();
            $session->setRelation('person', $person);
            $this->touch($session);

            return $session;
        });
    }

    /**
     * Prove a factor again.
     *
     * @param  SignInSession  $session  The session.
     * @param  SignInFactor  $factor  The factor.
     *
     * @throws \LogicException For a session of a type where no factor is ever proven: a personal
     *                         token's, a link's.
     */
    #[\Override]
    public function verifyFactor(SignInSession $session, SignInFactor $factor): SignInSession
    {
        if (! ($this->types->ruleOf($session->type)->provesFactors ?? false)) {
            throw new \LogicException('No factor is ever proven in a session of this type (API-18, API-19).');
        }

        return $this->connections->connection()->transaction(function () use ($session, $factor): SignInSession {
            $this->touch($session);
            $session->setAttribute($factor->column(), $this->now());
            $session->save();

            return $session;
        });
    }

    /**
     * A live session by its public id, with its person loaded.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    #[\Override]
    public function findLive(string $publicId): ?SignInSession
    {
        if (! PublicId::fromText($publicId) instanceof PublicId) {
            return null;
        }

        return $this->memo->one(self::class.'::live', $publicId, function () use ($publicId): ?SignInSession {
            $session = SignInSession::query()->where('public_id', $publicId)->whereNull('ended_at')->first();

            return $session !== null && $this->isLive($session) ? $session : null;
        });
    }

    /**
     * A session by its public id, live or not.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    #[\Override]
    public function find(string $publicId): ?SignInSession
    {
        if (! PublicId::fromText($publicId) instanceof PublicId) {
            return null;
        }

        return SignInSession::query()->where('public_id', $publicId)->first();
    }

    /**
     * A session by its row key, live or not.
     *
     * @param  int  $rowKey  The row key.
     */
    #[\Override]
    public function findByRowKey(int $rowKey): ?SignInSession
    {
        return SignInSession::query()->whereKey($rowKey)->first();
    }

    /**
     * Which of some people have signed in at least once: a browser's session at the sign-in pages, the one
     * type a person starts by proving themselves, and never a link's, a hand-over's or a personal token's.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int>
     */
    #[\Override]
    public function listEverSignedIn(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }

        return array_values(array_map(intval(...), SignInSession::query()->where('type', SignInSessionType::Browser->value)->whereIn('person_id', $personKeys)->distinct()->pluck('person_id')->all()));
    }

    /**
     * Whether a session is live now: within every limit of its type's rule, its person still reachable,
     * and, last, what its type says it was issued for still standing, which for a link's session is
     * whether its link still works.
     *
     * @param  SignInSession  $session  The session.
     */
    #[\Override]
    public function isLive(SignInSession $session): bool
    {
        $rule = $this->types->ruleOf($session->type);
        if ($session->ended_at !== null || $rule === null) {
            return false;
        }
        $now = $this->now();
        // A type with no idle limit and no greatest age lives only to the end set when it was made.
        if ($session->expires_at === null ? $rule->idleSetting === null && $rule->greatestAgeSetting === null : ! $session->expires_at->greaterThan($now)) {
            return false;
        }
        if ($rule->idleSetting !== null && ! $this->getLastUsedAt($session)->addSeconds($this->settings->integer($rule->idleSetting))->greaterThan($now)) {
            return false;
        }
        if ($rule->greatestAgeSetting !== null && ! $session->created_at->addSeconds($this->settings->integer($rule->greatestAgeSetting))->greaterThan($now)) {
            return false;
        }
        if ($session->person_id === null) {
            return $session->address !== null && $rule->stillStands($session);
        }
        $person = $session->relationLoaded('person') ? $session->person : Person::query()->whereKey($session->person_id)->first();
        if (! $person instanceof Person || $person->isMerged() || $this->suspensions->isSuspended($person)) {
            return false;
        }
        // A session made before a suspension stays ended after it is lifted, though nothing recorded it.
        $suspendedAt = $this->suspensions->getLastBeganAt($person);
        if ($suspendedAt !== null && ! $session->created_at->greaterThan($suspendedAt)) {
            return false;
        }
        // A browser made before a change of the sign-in address ends with it, all but the one it was made in.
        // One made in the same moment is taken as made after it, as a session can be only when time stands still.
        if ($session->isBrowser()) {
            $change = $this->addresses->findLatestChangeEndingSessions($person);
            if ($change !== null && $change->sign_in_session_id !== $session->id && $session->created_at->lessThan($change->created_at)) {
                return false;
            }
        }
        $session->setRelation('person', $person);

        return $rule->stillStands($session);
    }

    /**
     * Stamp the session as used now, noting when a role's powers lapsed if it sat idle past their limit
     * since it was last used, or since it was made when it has not been used.
     *
     * @param  SignInSession  $session  The session.
     */
    #[\Override]
    public function touch(SignInSession $session): void
    {
        $now = $this->now();
        $previous = $this->stamp($session);
        $lapsed = $previous['powers_lapsed_at'];
        $idle = $this->settings->integer(SignInSettings::ROLE_POWERS_IDLE_SECONDS);
        $lastUsed = $previous['last_used_at'] ?? $session->created_at;
        if ($lastUsed->addSeconds($idle)->lessThan($now)) {
            $lapsed = $lastUsed->addSeconds($idle);
        }
        $this->working->write(WorkingTable::SignInSessionUses, static fn (QueryBuilder $uses): int => $uses->upsert(
            [['sign_in_session_id' => $session->id, 'last_used_at' => $now->format(self::MOMENT_FORMAT), 'powers_lapsed_at' => $lapsed?->format(self::MOMENT_FORMAT)]],
            ['sign_in_session_id'],
            ['last_used_at', 'powers_lapsed_at'],
        ));
        // Kept as written, to the microsecond, so a later question of the request reads what reading it back would.
        $this->memo->put(self::STAMP_AREA, $session->id, ['last_used_at' => self::asWritten($now), 'powers_lapsed_at' => $lapsed === null ? null : self::asWritten($lapsed)]);
    }

    /**
     * When the session was last used.
     *
     * @param  SignInSession  $session  The session.
     */
    #[\Override]
    public function getLastUsedAt(SignInSession $session): CarbonImmutable
    {
        return $this->stamp($session)['last_used_at'] ?? $session->created_at;
    }

    /**
     * When each of some sessions was last used, in one statement however many there are: a list's page.
     *
     * @param  list<SignInSession>  $sessions  The sessions.
     * @return array<int, CarbonImmutable> By each session's row key; a session never used is left out.
     */
    public function usedAtOfMany(array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $used = [];
        $rows = $this->working->table(WorkingTable::SignInSessionUses)
            ->whereIn('sign_in_session_id', array_map(static fn (SignInSession $session): int => $session->id, $sessions))
            ->whereNotNull('last_used_at')->get(['sign_in_session_id', 'last_used_at']);
        foreach ($rows as $row) {
            /** @var object{sign_in_session_id: int|string, last_used_at: string} $row */
            $used[(int) $row->sign_in_session_id] = CarbonImmutable::parse($row->last_used_at)->utc();
        }

        return $used;
    }

    /**
     * Until when the person's roles count in this session. On a development machine a development sign-in
     * starts the two timers where no second factor was proven ({@see DevelopmentSignIns}); whether it may is
     * the role powers' answer.
     *
     * @param  SignInSession  $session  The session.
     */
    #[\Override]
    public function getRolePowersUntil(SignInSession $session): ?CarbonImmutable
    {
        $secondFactor = $session->secondFactorProvenAt() ?? $this->development->provenAt($session);
        if ($secondFactor === null || ! $session->isBrowser()) {
            return null;
        }
        $stamp = $this->stamp($session);
        if ($stamp['powers_lapsed_at'] !== null && ! $stamp['powers_lapsed_at']->lessThan($secondFactor)) {
            return null;
        }
        $lastUsed = $stamp['last_used_at'] ?? $session->created_at;
        $byAge = $secondFactor->addSeconds($this->settings->integer(SignInSettings::ROLE_POWERS_SECONDS));
        $byIdle = $lastUsed->addSeconds($this->settings->integer(SignInSettings::ROLE_POWERS_IDLE_SECONDS));
        $until = $byAge->lessThan($byIdle) ? $byAge : $byIdle;

        return $until->greaterThan($this->now()) ? $until : null;
    }

    /**
     * Lapse a person's role powers now in every live browser's session of theirs, keeping when each was
     * last used. It refuses by itself outside a developer's machine and a test run, whoever calls it.
     *
     * @param  Person  $person  The person.
     *
     * @throws \LogicException Outside a developer's machine and a test run, with nothing changed.
     */
    #[\Override]
    public function expireRolePowers(Person $person): int
    {
        if (! $this->environment->isDevelopment()) {
            throw new \LogicException('Role powers are lapsed by hand only on a developer\'s machine or in a test run.');
        }
        $now = $this->now();
        $lapsed = 0;
        foreach ($this->openSessionsOf($person)->where('type', SignInSessionType::Browser->value)->orderBy('id')->get() as $session) {
            if (! $this->isLive($session)) {
                continue;
            }
            $lastUsed = $this->stamp($session)['last_used_at'] ?? $session->created_at;
            $this->working->write(WorkingTable::SignInSessionUses, static fn (QueryBuilder $uses): int => $uses->upsert(
                [['sign_in_session_id' => $session->id, 'last_used_at' => $lastUsed->format(self::MOMENT_FORMAT), 'powers_lapsed_at' => $now->format(self::MOMENT_FORMAT)]],
                ['sign_in_session_id'],
                ['powers_lapsed_at'],
            ));
            // Kept as written, as touch() keeps its own, so a later question of the request reads the lapse.
            $this->memo->put(self::STAMP_AREA, $session->id, ['last_used_at' => self::asWritten($lastUsed), 'powers_lapsed_at' => self::asWritten($now)]);
            $lapsed++;
        }

        return $lapsed;
    }

    /**
     * Revoke one token and its renewal value; its session goes on (API-15). The renewal value's row is
     * removed rather than marked: a marked one is a used one, which presented again ends the session.
     *
     * @param  string  $tokenId  Passport's id of the token.
     */
    public function revokeToken(string $tokenId): void
    {
        $this->working->write(WorkingTable::OauthRefreshTokens, static fn (QueryBuilder $renewals): int => $renewals->where('access_token_id', $tokenId)->delete());
        $this->working->write(WorkingTable::OauthAccessTokens, static fn (QueryBuilder $tokens): int => $tokens->where('id', $tokenId)->update(['revoked' => true]));
    }

    /**
     * End one session and every token under it.
     *
     * @param  SignInSession  $session  The session.
     * @param  SignInSessionEnd  $reason  Why.
     */
    #[\Override]
    public function end(SignInSession $session, SignInSessionEnd $reason): void
    {
        $this->connections->connection()->transaction(function () use ($session, $reason): void {
            $stored = SignInSession::query()->whereKey($session->id)->lockForUpdate()->first();
            if ($stored === null || $stored->ended_at !== null) {
                return;
            }
            $stored->ended_at = $this->now();
            $stored->end_reason = $reason;
            $stored->save();
            $session->setRawAttributes($stored->getAttributes(), true);
            $this->revokeTokensOf([$stored->public_id]);
        });
    }

    /**
     * End every browser's session of a person but one.
     *
     * @param  Person  $person  The person.
     * @param  SignInSessionEnd  $reason  Why.
     * @param  ?SignInSession  $except  The session to keep.
     * @param  ?\DateTimeInterface  $madeBy  End only sessions made at or before this moment; null for all.
     */
    #[\Override]
    public function endPersonBrowserSessions(Person $person, SignInSessionEnd $reason, ?SignInSession $except = null, ?\DateTimeInterface $madeBy = null): int
    {
        $query = $this->openSessionsOf($person, $madeBy)->where('type', SignInSessionType::Browser->value);
        if ($except !== null) {
            $query->whereKeyNot($except->id);
        }

        return $this->endAll($query, $reason);
    }

    /**
     * End every session of a person, their personal tokens included.
     *
     * @param  Person  $person  The person.
     * @param  SignInSessionEnd  $reason  Why.
     * @param  ?\DateTimeInterface  $madeBy  End only sessions made at or before this moment; null for all.
     */
    #[\Override]
    public function endPersonSessions(Person $person, SignInSessionEnd $reason, ?\DateTimeInterface $madeBy = null): int
    {
        return $this->endAll($this->openSessionsOf($person, $madeBy), $reason);
    }

    /**
     * Revoke every token, renewal value and one-time code there is, in one statement each, in one
     * transaction: the first step of signing everyone out, since it cuts off every caller of the API at once.
     *
     * @return int How many were revoked.
     */
    #[\Override]
    public function revokeAllTokens(): int
    {
        return $this->connections->connection()->transaction(function (): int {
            $revoked = 0;
            foreach ([WorkingTable::OauthAccessTokens, WorkingTable::OauthRefreshTokens, WorkingTable::OauthAuthCodes] as $table) {
                $revoked += $this->working->write($table, static fn (QueryBuilder $rows): int => $rows->where('revoked', false)->update(['revoked' => true]));
            }

            return $revoked;
        });
    }

    /**
     * One pass over every session of everyone not ended, run out or not, since a run-out session is live
     * again once its idle limit or greatest age is raised: each is ended, and with each chunk every token,
     * renewal value and code issued under its sessions is revoked. One the database refuses is counted as
     * refused and the rest go on ({@see BulkEnd}).
     *
     * @param  list<array{table: string, id: int}>  $skip  The rows refused earlier in the run, not tried again.
     */
    #[\Override]
    public function endAllSessions(array $skip = []): BulkEndResult
    {
        return $this->bulkEnd->pass(
            static fn (): Builder => SignInSession::query()->whereNull('ended_at'),
            function (SignInSession $session): void {
                $this->endOne($session, SignInSessionEnd::EveryoneSignedOut);
            },
            $skip,
            function (array $ended): void {
                $this->revokeTokensOf(array_map(static fn (SignInSession $session): string => $session->public_id, $ended));
            },
        );
    }

    /**
     * End each session a query finds, in row order, in one transaction.
     *
     * @param  Builder<SignInSession>  $query  The sessions.
     * @param  SignInSessionEnd  $reason  Why.
     */
    private function endAll(Builder $query, SignInSessionEnd $reason): int
    {
        return $this->connections->connection()->transaction(function () use ($query, $reason): int {
            $publicIds = [];
            foreach ($query->orderBy('id')->lockForUpdate()->get() as $session) {
                $this->endOne($session, $reason);
                $publicIds[] = $session->public_id;
            }
            if ($publicIds !== []) {
                $this->revokeTokensOf($publicIds);
            }

            return count($publicIds);
        });
    }

    /**
     * End one session, locked by the caller's transaction: at now, or at the moment it was made where the
     * clock was set back past it.
     *
     * @param  SignInSession  $session  The session, not ended yet.
     * @param  SignInSessionEnd  $reason  Why.
     */
    private function endOne(SignInSession $session, SignInSessionEnd $reason): void
    {
        $session->ended_at = BulkEnd::at($this->now(), $session->created_at);
        $session->end_reason = $reason;
        $session->save();
    }

    /**
     * A person's sessions that have not ended.
     *
     * @param  Person  $person  The person.
     * @param  ?\DateTimeInterface  $madeBy  Only those made at or before this moment; null for all.
     * @return Builder<SignInSession>
     */
    private function openSessionsOf(Person $person, ?\DateTimeInterface $madeBy = null): Builder
    {
        $query = SignInSession::query()->where('person_id', $person->id)->whereNull('ended_at');
        if ($madeBy !== null) {
            $query->where('created_at', '<=', CarbonImmutable::instance($madeBy)->utc()->format(self::MOMENT_FORMAT));
        }

        return $query;
    }

    /**
     * Revoke every token, renewal value and one-time code Passport issued under some sessions.
     *
     * @param  non-empty-list<string>  $sessionIds  The sessions' public ids, which Passport keeps as the subject.
     */
    private function revokeTokensOf(array $sessionIds): void
    {
        $this->working->write(WorkingTable::OauthRefreshTokens, function (QueryBuilder $renewals) use ($sessionIds): int {
            return $renewals->where('revoked', false)->whereIn('access_token_id', $this->working->table(WorkingTable::OauthAccessTokens)
                ->select('id')->whereIn('user_id', $sessionIds))->update(['revoked' => true]);
        });
        $this->working->write(WorkingTable::OauthAccessTokens, static fn (QueryBuilder $tokens): int => $tokens->whereIn('user_id', $sessionIds)->where('revoked', false)->update(['revoked' => true]));
        $this->working->write(WorkingTable::OauthAuthCodes, static fn (QueryBuilder $codes): int => $codes->whereIn('user_id', $sessionIds)->where('revoked', false)->update(['revoked' => true]));
    }

    /**
     * The session's working stamp: when it was last used, and when its role's powers last lapsed.
     *
     * @param  SignInSession  $session  The session.
     * @return array{last_used_at: ?CarbonImmutable, powers_lapsed_at: ?CarbonImmutable}
     */
    private function stamp(SignInSession $session): array
    {
        return $this->memo->one(self::STAMP_AREA, $session->id, function () use ($session): array {
            /** @var ?object{last_used_at: ?string, powers_lapsed_at: ?string} $row */
            $row = $this->working->table(WorkingTable::SignInSessionUses)->where('sign_in_session_id', $session->id)->first(['last_used_at', 'powers_lapsed_at']);

            return [
                'last_used_at' => $row?->last_used_at === null ? null : CarbonImmutable::parse($row->last_used_at)->utc(),
                'powers_lapsed_at' => $row?->powers_lapsed_at === null ? null : CarbonImmutable::parse($row->powers_lapsed_at)->utc(),
            ];
        });
    }

    /**
     * A moment as the working table keeps it and reading it back gives it: to the microsecond, in UTC.
     *
     * @param  CarbonImmutable  $moment  The moment written.
     */
    private static function asWritten(CarbonImmutable $moment): CarbonImmutable
    {
        return CarbonImmutable::parse($moment->format(self::MOMENT_FORMAT))->utc();
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
