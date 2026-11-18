<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\OperatorFacts;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkType;
use App\Models\Badges\BadgeEnrollment;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\Badges\BadgeEnrollments;
use App\Services\SignIn\SignInSessionService;
use App\Services\SignInPages\SignInLinks;
use App\Support\Database\BulkEnd;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Psr\Log\LoggerInterface;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\FixedOperatorFacts;
use Tests\Support\MemoryLogger;

/**
 * Signing everyone out always finishes (docs/design.md SEC-29): a link, a session, a personal token or a
 * phone made while the server's clock was ahead of where it is now is ended at its own moment, never
 * before it; and a row the database refuses stops nothing else, is named by its table and row key in the
 * command's last lines and in the log, and makes the command exit with a failure, after which a second
 * run ends what is left.
 */
final class SignEveryoneOutFinishesTest extends SignInPagesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
    }

    public function test_a_link_made_ahead_of_the_clock_is_used_up_at_its_own_moment(): void
    {
        $person = $this->people->withSignIn();
        $link = $this->ahead(fn (): SignInLink => $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn)->link);

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(0, $exitCode, $output);
        $stored = (new SignInLink)->newQuery()->whereKey($link->id)->firstOrFail();
        $this->assertNotNull($stored->used_at);
        $this->assertSame($stored->created_at->format('Y-m-d H:i:s.u'), $stored->used_at->format('Y-m-d H:i:s.u'), 'Used up at its own moment, not before it.');
    }

    public function test_a_session_and_a_personal_token_made_ahead_of_the_clock_are_ended_at_their_own_moment(): void
    {
        [$browser, $personal] = $this->ahead(fn (): array => [
            $this->app->make(SignInSessions::class)->start($this->people->withSignIn(), SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS),
            $this->callers->withPersonalToken()['session'],
        ]);

        [$exitCode, $output] = $this->signEveryoneOut();

        $this->assertSame(0, $exitCode, $output);
        foreach ([$browser, $personal] as $session) {
            $stored = (new SignInSession)->newQuery()->whereKey($session->id)->firstOrFail();
            $this->assertNotNull($stored->ended_at);
            $this->assertSame($stored->created_at->format('Y-m-d H:i:s.u'), $stored->ended_at->format('Y-m-d H:i:s.u'), 'Ended at its own moment, not before it.');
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

    public function test_a_row_the_database_refuses_stops_nothing_else_is_named_and_a_second_run_ends_it(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        foreach ([BulkEnd::class, SignInSessions::class, SignInSessionService::class, SignInLinks::class, BadgeEnrollments::class] as $made) {
            $this->app->forgetInstance($made);
        }
        $refusedSession = $this->app->make(SignInSessions::class)->start($this->people->withSignIn(), SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $laterSession = $this->app->make(SignInSessions::class)->start($this->people->withSignIn(), SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $refusedPhone = $this->enroll();
        $laterPhone = $this->enroll();
        $link = $this->app->make(SignInLinks::class)->issue($this->people->withSignIn(), LinkType::SignIn);
        // Each refused row is changed as it is saved into one its table's own rules refuse: a session with
        // both a person and an address, a phone revoked before it was enrolled.
        $refusing = new class
        {
            public bool $on = true;
        };
        $events = $this->app->make('events');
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
        $this->assertStringContainsString('Not everyone is signed out: 2 rows could not be ended. Run the command again', $output);
        $this->assertStringContainsString("sign_in_sessions {$refusedSession->id}", $output);
        $this->assertStringEndsWith("badge_enrollments {$refusedPhone->id}", trim($output), 'The rows are named in its last lines.');
        $this->assertNull((new SignInSession)->newQuery()->whereKey($refusedSession->id)->value('ended_at'));
        $this->assertNull((new SignInSession)->newQuery()->whereKey($refusedSession->id)->value('address'), 'The refused change is rolled back alone.');
        $this->assertNull((new BadgeEnrollment)->newQuery()->whereKey($refusedPhone->id)->value('revoked_at'));
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($laterSession->id)->value('ended_at'), 'A session after the refused one is ended.');
        $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($laterPhone->id)->value('revoked_at'), 'A phone after the refused one is revoked.');
        $this->assertNotNull((new SignInLink)->newQuery()->whereKey($link->link->id)->value('used_at'));
        $logged = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['message'] === 'A row could not be ended'));
        $this->assertSame([['sign_in_sessions', $refusedSession->id], ['badge_enrollments', $refusedPhone->id]], array_map(static fn (array $entry): array => [$entry['context']['table'], $entry['context']['id']], $logged));
        $this->assertSame('error', $logged[0]['level']);
        $this->assertStringNotContainsString('refused@example.org', (string) json_encode($log->entries()), 'The log holds no value of the refused row.');

        $refusing->on = false;
        [$again, $againOutput] = $this->signEveryoneOut();

        $this->assertSame(0, $again, $againOutput);
        $this->assertStringContainsString('Everyone is signed out:', $againOutput);
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($refusedSession->id)->value('ended_at'));
        $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($refusedPhone->id)->value('revoked_at'));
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
     * Enroll a phone for a new person.
     */
    private function enroll(): BadgeEnrollment
    {
        $phone = $this->app->make(BadgeEnrollments::class)->enroll($this->people->withSignIn(), PhoneKey::make()->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $phone);

        return $phone;
    }

    /**
     * Run the command for a person on file.
     *
     * @return array{0: int, 1: string} The exit code and what it printed.
     */
    private function signEveryoneOut(): array
    {
        return $this->runCommand('mh:admin:sign-everyone-out', ['--for' => $this->people->person()->public_id]);
    }
}
