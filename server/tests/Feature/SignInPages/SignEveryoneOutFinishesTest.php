<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\NamedLock;
use App\Contracts\OperatorDetails;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignInPages\LinkType;
use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\Audit\AuditChainWriter;
use App\Services\Badges\BadgeEnrollments;
use App\Services\SignIn\SignInSessionService;
use App\Services\SignInPages\SignInLinks;
use App\Support\Database\BulkEnd;
use App\Support\Database\BulkEndResult;
use App\Support\Database\PostgresNamedLock;
use App\Support\PublicIdGenerator;
use App\Support\SignInPages\IssuedLink;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\FixedOperatorDetails;
use Tests\Support\MemoryLogger;

/**
 * Signing everyone out always finishes (docs/design.md SEC-29). A link, a session, a personal token or a
 * phone made while the server's clock was ahead of where it is now is ended at its own moment, and works
 * no more; a link the clock says has run out is used up too, since it works again once the clock is set
 * back. Whatever one row or one chunk throws stops nothing else: the row is named by its table and row
 * key in the command's last lines and in the log, the command exits with a failure, and a second run
 * ends what is left. The passes are repeated until one ends nothing new, so what is made while the
 * command runs is ended too.
 */
final class SignEveryoneOutFinishesTest extends SignInPagesTestCase
{
    /** The log the command and its services write to, once {@see memoryLog()} set it. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(OperatorDetails::class, new FixedOperatorDetails('server-host', 'operator'));
    }

    public function test_a_link_made_ahead_of_the_clock_is_used_up_at_its_own_moment_and_opens_nothing(): void
    {
        $person = $this->people->withSignIn();
        $issued = $this->ahead(fn (): IssuedLink => $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn));

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(0, $exitCode, $output);
        $stored = (new SignInLink)->newQuery()->whereKey($issued->link->id)->firstOrFail();
        $this->assertNotNull($stored->used_at);
        $this->assertSame($stored->created_at->format('Y-m-d H:i:s.u'), $stored->used_at->format('Y-m-d H:i:s.u'), 'Used up at its own moment, not before it.');
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', self::linkPath($issued->address))));
    }

    public function test_a_link_the_clock_says_has_run_out_is_used_up_and_opens_nothing_once_the_clock_is_set_back(): void
    {
        $issued = $this->app->make(SignInLinks::class)->issue($this->people->withSignIn(), LinkType::SignIn);
        $now = CarbonImmutable::now('UTC');
        $this->travelTo($now->addHours(2));

        [$exitCode, $output] = $this->signEveryoneOut();
        $this->travelTo($now);

        $this->assertSame(0, $exitCode, $output);
        $this->assertNotNull((new SignInLink)->newQuery()->whereKey($issued->link->id)->value('used_at'));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', self::linkPath($issued->address))));
    }

    public function test_a_session_and_a_personal_token_made_ahead_of_the_clock_are_ended_at_their_own_moment_and_refused(): void
    {
        [$browser, $personal] = $this->ahead(fn (): array => [$this->callers->signedIn(), $this->callers->withPersonalToken()]);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $browser['headers'])->assertStatus(200);

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(0, $exitCode, $output);
        foreach ([$browser, $personal] as $made) {
            $stored = (new SignInSession)->newQuery()->whereKey($made['session']->id)->firstOrFail();
            $this->assertNotNull($stored->ended_at);
            $this->assertSame($stored->created_at->format('Y-m-d H:i:s.u'), $stored->ended_at->format('Y-m-d H:i:s.u'), 'Ended at its own moment, not before it.');
            $this->callOperation('GET', '/api/v1/tokens/current', headers: $made['headers'])->assertStatus(401);
        }
    }

    public function test_a_phone_enrolled_ahead_of_the_clock_is_revoked_at_its_own_moment(): void
    {
        $phone = $this->ahead(fn (): BadgeEnrollment => $this->enroll());

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(0, $exitCode, $output);
        $stored = (new BadgeEnrollment)->newQuery()->whereKey($phone->id)->firstOrFail();
        $this->assertNotNull($stored->revoked_at);
        $this->assertSame($stored->created_at->format('Y-m-d H:i:s.u'), $stored->revoked_at->format('Y-m-d H:i:s.u'), 'Revoked at its own moment, which the database allows.');
    }

    public function test_rows_the_database_refuses_stop_nothing_else_are_named_and_a_second_run_ends_them(): void
    {
        $this->memoryLog();
        $refusedLink = $this->app->make(SignInLinks::class)->issue($this->people->withSignIn(), LinkType::SignIn)->link;
        $laterLink = $this->app->make(SignInLinks::class)->issue($this->people->withSignIn(), LinkType::SignIn)->link;
        $refusedSession = $this->startBrowserSession();
        $laterSession = $this->startBrowserSession();
        $refusedPhone = $this->enroll();
        $laterPhone = $this->enroll();
        // Each refused row is changed as it is saved into one its table's own rules refuse: a link for a
        // person who is not on file, a session with both a person and an address, a phone revoked before
        // it was enrolled.
        $refusing = $this->switchOn();
        $events = $this->app->make('events');
        $events->listen('eloquent.saving: '.SignInLink::class, static function (SignInLink $link) use ($refusing, $refusedLink): void {
            if ($refusing->on && $link->id === $refusedLink->id) {
                $link->person_id = 0;
            }
        });
        $events->listen('eloquent.saving: '.SignInSession::class, static function (SignInSession $session) use ($refusing, $refusedSession): void {
            if ($refusing->on && $session->id === $refusedSession->id) {
                $session->address = 'refused@example.org';
            }
        });
        $events->listen('eloquent.saving: '.BadgeEnrollment::class, static function (BadgeEnrollment $phone) use ($refusing, $refusedPhone): void {
            if ($refusing->on && $phone->id === $refusedPhone->id) {
                $phone->revoked_at = $phone->created_at->subSecond();
            }
        });

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Not everyone is signed out: 3 rows could not be ended and 0 parts did not finish. Run the command again', $output);
        $this->assertStringContainsString("sign_in_links {$refusedLink->id}", $output);
        $this->assertStringContainsString("sign_in_sessions {$refusedSession->id}", $output);
        $this->assertStringEndsWith("badge_enrollments {$refusedPhone->id}", trim($output), 'The rows are named in its last lines.');
        $this->assertNull((new SignInLink)->newQuery()->whereKey($refusedLink->id)->value('used_at'));
        $this->assertNull((new SignInSession)->newQuery()->whereKey($refusedSession->id)->value('ended_at'));
        $this->assertNull((new SignInSession)->newQuery()->whereKey($refusedSession->id)->value('address'), 'The refused change is rolled back alone.');
        $this->assertNull((new BadgeEnrollment)->newQuery()->whereKey($refusedPhone->id)->value('revoked_at'));
        $this->assertNotNull((new SignInLink)->newQuery()->whereKey($laterLink->id)->value('used_at'), 'A link after the refused one is used up.');
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($laterSession->id)->value('ended_at'), 'A session after the refused one is ended.');
        $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($laterPhone->id)->value('revoked_at'), 'A phone after the refused one is revoked.');
        $logged = $this->loggedRows('A row could not be ended');
        $this->assertSame([['sign_in_sessions', $refusedSession->id], ['sign_in_links', $refusedLink->id], ['badge_enrollments', $refusedPhone->id]], $logged, 'Each is logged once, the sessions first: a refused row is not tried again in the same run.');
        $this->assertStringNotContainsString('refused@example.org', (string) json_encode($this->log->entries()), 'The log holds no value of the refused row.');

        $refusing->on = false;
        [$again, $againOutput] = $this->signEveryoneOut();

        $this->assertSame(0, $again, $againOutput);
        $this->assertStringContainsString('Everyone is signed out:', $againOutput);
        $this->assertNotNull((new SignInLink)->newQuery()->whereKey($refusedLink->id)->value('used_at'));
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($refusedSession->id)->value('ended_at'));
        $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($refusedPhone->id)->value('revoked_at'));
    }

    public function test_a_deadlock_inside_a_rows_savepoint_stops_nothing_else(): void
    {
        $deadlocked = $this->startBrowserSession();
        $later = $this->startBrowserSession();
        $phone = $this->enroll();
        $refusing = $this->switchOn();
        $this->app->make('events')->listen('eloquent.saving: '.SignInSession::class, static function (SignInSession $session) use ($refusing, $deadlocked): void {
            if ($refusing->on && $session->id === $deadlocked->id) {
                throw new DeadlockException('deadlock detected', 40001);
            }
        });

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringEndsWith("sign_in_sessions {$deadlocked->id}", trim($output));
        $this->assertNull((new SignInSession)->newQuery()->whereKey($deadlocked->id)->value('ended_at'));
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($later->id)->value('ended_at'));
        $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($phone->id)->value('revoked_at'), 'The phones are revoked after it.');

        $refusing->on = false;
        [$again, $againOutput] = $this->signEveryoneOut();

        $this->assertSame(0, $again, $againOutput);
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($deadlocked->id)->value('ended_at'));
    }

    public function test_with_the_audit_chains_lock_held_elsewhere_it_revokes_every_token_names_what_it_could_not_end_and_a_second_run_finishes(): void
    {
        $this->memoryLog();
        $link = $this->app->make(SignInLinks::class)->issue($this->people->withSignIn(), LinkType::SignIn)->link;
        $signedIn = $this->callers->signedIn();
        $phone = $this->enroll();
        // Another process holds the chain's lock, and every commit that writes a trail entry waits for it
        // a moment only, in place of the whole wait.
        $real = $this->app->make(PostgresNamedLock::class);
        $this->swap(NamedLock::class, new readonly class($real) implements NamedLock
        {
            /**
             * @param  NamedLock  $real  The real lock.
             */
            public function __construct(private NamedLock $real) {}

            /**
             * The real lock, with a wait of a moment.
             *
             * @param  string  $name  The lock's name.
             * @param  float  $waitSeconds  How long to wait.
             * @param  ?ConnectionInterface  $connection  The connection whose transaction holds it.
             */
            #[\Override]
            public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
            {
                return $this->real->acquireForTransaction($name, min($waitSeconds, 0.2), $connection);
            }

            /**
             * The real lock's answer.
             *
             * @param  string  $name  The lock's name.
             * @param  float  $waitSeconds  How long to wait.
             */
            #[\Override]
            public function acquireForSession(string $name, float $waitSeconds): bool
            {
                return $this->real->acquireForSession($name, $waitSeconds);
            }

            /**
             * The real lock's answer.
             *
             * @param  string  $name  The lock's name.
             */
            #[\Override]
            public function releaseForSession(string $name): bool
            {
                return $this->real->releaseForSession($name);
            }

            /**
             * The real lock's answer.
             *
             * @param  string  $name  The lock's name.
             */
            #[\Override]
            public function isHeld(string $name): bool
            {
                return $this->real->isHeld($name);
            }
        });
        $this->app->forgetInstance(AuditChainWriter::class);
        $for = $this->people->person()->public_id;
        $other = $this->otherConnection();
        $other->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([AuditChainWriter::CHAIN_LOCK]);

        try {
            [$exitCode, $output] = $this->signEveryoneOut($for);
        } finally {
            $other->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([AuditChainWriter::CHAIN_LOCK]);
        }

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString("sign_in_links {$link->id}", $output);
        $this->assertStringContainsString("sign_in_sessions {$signedIn['session']->id}", $output);
        $this->assertStringContainsString("badge_enrollments {$phone->id}", $output);
        $this->assertSame(0, DB::table('oauth_access_tokens')->where('revoked', false)->count(), 'Every token is revoked first, whatever comes after.');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->assertContains('sign_in_links', $this->loggedChunks(), 'A chunk whose commit failed is logged by its table.');

        [$again, $againOutput] = $this->signEveryoneOut();

        $this->assertSame(0, $again, $againOutput);
        $this->assertNotNull((new SignInLink)->newQuery()->whereKey($link->id)->value('used_at'));
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($signedIn['session']->id)->value('ended_at'));
        $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($phone->id)->value('revoked_at'));
    }

    public function test_a_personal_token_made_while_the_first_session_is_ended_is_ended_by_a_later_pass(): void
    {
        $this->startBrowserSession();
        $made = null;
        $this->app->make('events')->listen('eloquent.saved: '.SignInSession::class, function (SignInSession $session) use (&$made): void {
            if ($made === null && $session->ended_at !== null) {
                $made = $this->callers->withPersonalToken();
            }
        });

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(0, $exitCode, $output);
        $this->assertIsArray($made);
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($made['session']->id)->value('ended_at'));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $made['headers'])->assertStatus(401);
    }

    public function test_a_phone_committed_behind_the_cursor_is_revoked_by_a_later_pass(): void
    {
        // Another process enrolls a phone and has not committed when a phone with a later id is revoked.
        $other = $this->otherConnection();
        $other->beginTransaction();
        $insert = $other->prepare('INSERT INTO badge_enrollments (public_id, person_id, name, public_key, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now()) RETURNING id');
        $insert->execute([$this->app->make(PublicIdGenerator::class)->next()->value, $this->people->withSignIn()->id, 'Sample phone', PhoneKey::make()->publicKey()]);
        $behind = (int) $insert->fetchColumn();
        $later = $this->enroll();
        $this->assertGreaterThan($behind, $later->id);
        $this->app->make('events')->listen('eloquent.saved: '.BadgeEnrollment::class, static function (BadgeEnrollment $phone) use ($other, $later): void {
            if ($phone->id === $later->id && $other->inTransaction()) {
                $other->commit();
            }
        });

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(0, $exitCode, $output);
        $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($later->id)->value('revoked_at'));
        $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($behind)->value('revoked_at'), 'The phone committed behind the cursor is revoked by the next pass.');
    }

    public function test_the_passes_stop_at_the_first_that_ends_nothing_new(): void
    {
        $this->signEveryoneOut();
        $this->memoryLog();
        $this->startBrowserSession();

        [$exitCode, $output] = $this->signEveryoneOut();
        [$nothing, $nothingOutput] = $this->signEveryoneOut();

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(0, $nothing, $nothingOutput);
        $runs = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'Signing everyone out ran'));
        $this->assertSame([2, 1], array_map(static fn (array $entry): mixed => $entry['context']['passes'], $runs), 'A pass that ends something is followed by one that finds nothing; with nothing to end, one pass.');
    }

    public function test_a_part_that_throws_stops_none_of_the_others_and_is_named_as_not_finished(): void
    {
        $link = $this->app->make(SignInLinks::class)->issue($this->people->withSignIn(), LinkType::SignIn)->link;
        $signedIn = $this->callers->signedIn();
        $phone = $this->enroll();
        $this->swap(SignInSessionRepository::class, $this->tokensThrow($this->app->make(SignInSessionRepository::class)));

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('oauth_access_tokens (not finished)', $output);
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($signedIn['session']->id)->value('ended_at'), 'The sessions are still ended.');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->assertNotNull((new SignInLink)->newQuery()->whereKey($link->id)->value('used_at'), 'The links are still used up.');
        $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($phone->id)->value('revoked_at'), 'The phones are still revoked.');
    }

    public function test_the_passes_stop_at_the_most_and_name_the_part_still_finding_rows(): void
    {
        $this->memoryLog();
        $this->app->make(SignInLinks::class)->issue($this->people->withSignIn(), LinkType::SignIn);
        // Each link used up makes a new one, as though someone asked for a link in every pass.
        $this->app->make('events')->listen('eloquent.saved: '.SignInLink::class, function (SignInLink $link): void {
            if ($link->used_at !== null && $link->wasChanged('used_at')) {
                $this->app->make(SignInLinks::class)->issue($this->people->withSignIn(), LinkType::SignIn);
            }
        });

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('The command stopped after 5 passes', $output);
        $this->assertStringContainsString('5 unused links stopped working', $output, 'What each part ended in all.');
        $this->assertStringEndsWith('sign_in_links (still finding new rows)', trim($output));
        $runs = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'Signing everyone out ran'));
        $this->assertSame(5, $runs[0]['context']['passes']);
    }

    /**
     * The real sessions, but revoking every token throws.
     *
     * @param  SignInSessionRepository  $real  The real sessions.
     */
    private function tokensThrow(SignInSessionRepository $real): SignInSessionRepository
    {
        return new readonly class($real) implements SignInSessionRepository
        {
            /**
             * @param  SignInSessionRepository  $real  The real sessions.
             */
            public function __construct(private SignInSessionRepository $real) {}

            /**
             * The real answer.
             *
             * @param  Person  $person  The person.
             * @param  SignInFactor  $factor  The factor.
             * @param  string  $device  The device.
             * @param  string  $address  The address.
             */
            #[\Override]
            public function start(Person $person, SignInFactor $factor, string $device, string $address): SignInSession
            {
                return $this->real->start($person, $factor, $device, $address);
            }

            /**
             * The real answer.
             *
             * @param  SignInSession  $session  The session.
             * @param  SignInFactor  $factor  The factor.
             */
            #[\Override]
            public function verifyFactor(SignInSession $session, SignInFactor $factor): SignInSession
            {
                return $this->real->verifyFactor($session, $factor);
            }

            /**
             * The real answer.
             *
             * @param  string  $publicId  The id.
             */
            #[\Override]
            public function findLive(string $publicId): ?SignInSession
            {
                return $this->real->findLive($publicId);
            }

            /**
             * The real answer.
             *
             * @param  string  $publicId  The id.
             */
            #[\Override]
            public function find(string $publicId): ?SignInSession
            {
                return $this->real->find($publicId);
            }

            /**
             * The real answer.
             *
             * @param  int  $rowKey  The row key.
             */
            #[\Override]
            public function findByRowKey(int $rowKey): ?SignInSession
            {
                return $this->real->findByRowKey($rowKey);
            }

            /**
             * The real answer.
             *
             * @param  list<int>  $personKeys  The people's row keys.
             * @return list<int>
             */
            #[\Override]
            public function listEverSignedIn(array $personKeys): array
            {
                return $this->real->listEverSignedIn($personKeys);
            }

            /**
             * The real answer.
             *
             * @param  SignInSession  $session  The session.
             */
            #[\Override]
            public function isLive(SignInSession $session): bool
            {
                return $this->real->isLive($session);
            }

            /**
             * The real answer.
             *
             * @param  SignInSession  $session  The session.
             */
            #[\Override]
            public function touch(SignInSession $session): void
            {
                $this->real->touch($session);
            }

            /**
             * The real answer.
             *
             * @param  SignInSession  $session  The session.
             */
            #[\Override]
            public function getLastUsedAt(SignInSession $session): CarbonImmutable
            {
                return $this->real->getLastUsedAt($session);
            }

            /**
             * The real answer.
             *
             * @param  SignInSession  $session  The session.
             */
            #[\Override]
            public function getRolePowersUntil(SignInSession $session): ?CarbonImmutable
            {
                return $this->real->getRolePowersUntil($session);
            }

            /**
             * The real answer.
             *
             * @param  Person  $person  The person.
             */
            #[\Override]
            public function expireRolePowers(Person $person): int
            {
                return $this->real->expireRolePowers($person);
            }

            /**
             * The real answer.
             *
             * @param  SignInSession  $session  The session.
             * @param  SignInSessionEnd  $reason  Why.
             */
            #[\Override]
            public function end(SignInSession $session, SignInSessionEnd $reason): void
            {
                $this->real->end($session, $reason);
            }

            /**
             * The real answer.
             *
             * @param  Person  $person  The person.
             * @param  SignInSessionEnd  $reason  Why.
             * @param  ?SignInSession  $except  A session to keep.
             * @param  ?\DateTimeInterface  $madeBy  The latest moment.
             */
            #[\Override]
            public function endPersonBrowserSessions(Person $person, SignInSessionEnd $reason, ?SignInSession $except = null, ?\DateTimeInterface $madeBy = null): int
            {
                return $this->real->endPersonBrowserSessions($person, $reason, $except, $madeBy);
            }

            /**
             * The real answer.
             *
             * @param  Person  $person  The person.
             * @param  SignInSessionEnd  $reason  Why.
             * @param  ?\DateTimeInterface  $madeBy  The latest moment.
             */
            #[\Override]
            public function endPersonSessions(Person $person, SignInSessionEnd $reason, ?\DateTimeInterface $madeBy = null): int
            {
                return $this->real->endPersonSessions($person, $reason, $madeBy);
            }

            /**
             * Throws, as a part that fails does.
             */
            #[\Override]
            public function revokeAllTokens(): int
            {
                throw new \RuntimeException('The tokens could not be revoked.');
            }

            /**
             * The real answer.
             *
             * @param  list<array{table: string, id: int}>  $skip  The rows refused earlier in the run.
             */
            #[\Override]
            public function endAllSessions(array $skip = []): BulkEndResult
            {
                return $this->real->endAllSessions($skip);
            }
        };
    }

    /**
     * Make something with the clock an hour ahead, then set the clock back, as a time-sync step does.
     *
     * @template TMade
     *
     * @param  \Closure(): TMade  $make  Makes it.
     * @return TMade
     */
    private function ahead(\Closure $make): mixed
    {
        $now = CarbonImmutable::now('UTC');
        $this->travelTo($now->addHour());
        $made = $make();
        $this->travelTo($now);

        return $made;
    }

    /**
     * Send the log of the command and its services to memory, where the test reads it.
     */
    private function memoryLog(): void
    {
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
        foreach ([BulkEnd::class, SignInSessionRepository::class, SignInSessionService::class, SignInLinks::class, BadgeEnrollments::class] as $made) {
            $this->app->forgetInstance($made);
        }
    }

    /**
     * The table and id of each row logged with a message, in order.
     *
     * @param  string  $message  The message.
     * @return list<array{0: mixed, 1: mixed}>
     */
    private function loggedRows(string $message): array
    {
        $rows = [];
        foreach ($this->log->entries() as $entry) {
            if ($entry['message'] === $message) {
                $this->assertSame('error', $entry['level']);
                $rows[] = [$entry['context']['table'] ?? null, $entry['context']['id'] ?? null];
            }
        }

        return $rows;
    }

    /**
     * The table of each chunk logged as not ended.
     *
     * @return list<mixed>
     */
    private function loggedChunks(): array
    {
        $chunks = [];
        foreach ($this->log->entries() as $entry) {
            if ($entry['message'] === 'A chunk of rows could not be ended') {
                $chunks[] = $entry['context']['table'] ?? null;
            }
        }

        return $chunks;
    }

    /**
     * A switch a listener reads, on until the test turns it off.
     */
    private function switchOn(): \stdClass
    {
        $switch = new \stdClass;
        $switch->on = true;

        return $switch;
    }

    /**
     * Start a browser's sign-in session for a new person.
     */
    private function startBrowserSession(): SignInSession
    {
        return $this->app->make(SignInSessionRepository::class)->start($this->people->withSignIn(), SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
    }

    /**
     * Enroll a phone for a new person.
     */
    private function enroll(): BadgeEnrollment
    {
        $phone = $this->app->make(BadgeEnrollments::class)->enroll($this->people->withSignIn(), PhoneKey::make()->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $phone);

        return $phone;
    }

    /**
     * A second connection to the run's database, as another process would have.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Run the command for a person on file.
     *
     * @param  ?string  $for  The id of the person it is run for; null for a new person.
     * @return array{0: int, 1: string} The exit code and what it printed.
     */
    private function signEveryoneOut(?string $for = null): array
    {
        return $this->runCommand('mh:admin:sign-everyone-out', ['--for' => $for ?? $this->people->person()->public_id]);
    }
}
