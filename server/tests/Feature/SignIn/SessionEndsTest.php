<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\People\SignInAddressResult;
use App\Enums\SignIn\SignInSessionEnd;
use App\Listeners\SignIn\EndSessionsOnSignInAddressChange;
use App\Listeners\SignIn\EndSessionsOnSuspension;
use App\Models\People\SignInAddressCheck;
use App\Models\SignIn\SignInSession;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * What ends sign-in sessions from elsewhere (docs/design.md SEC-21, SEC-29, MEM-10, MEM-14, D177): a
 * suspension ends every session of the person and their personal tokens; a changed sign-in address ends
 * their browsers' sessions but the one it was made in, and no personal token; a merge ends the sessions
 * of the sign-in not kept and moves the rest; and signing everyone out ends every session and every
 * token of everyone.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SessionEndsTest extends SignInTestCase
{
    public function test_the_two_listeners_are_registered_for_their_hooks(): void
    {
        $listeners = $this->app->make(HookListeners::class);

        $this->assertContains(EndSessionsOnSuspension::class, $listeners->of(HookName::MembershipSuspended));
        $this->assertContains(EndSessionsOnSignInAddressChange::class, $listeners->of(HookName::SignInAddressChanged));
    }

    public function test_the_suspension_listener_ends_every_session_and_personal_token_of_the_person(): void
    {
        $signedIn = $this->callers->signedIn(secondFactor: false);
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $stranger = $this->callers->signedIn();
        $this->app->make(SuspensionRepository::class)->suspend($signedIn['person'], 'For the test.', ActedBy::person($this->people->person()));
        $about = end($this->hooks->announced);
        $this->assertIsArray($about);
        $this->assertSame(HookName::MembershipSuspended, $about[0]);

        $listener = $this->app->make(EndSessionsOnSuspension::class);
        $listener->handle($this->hook(HookName::MembershipSuspended, $about[1]));
        $listener->handle($this->hook(HookName::MembershipSuspended, $about[1]));

        $this->assertSame(SignInSessionEnd::Suspended, $this->stored($signedIn['session'])->end_reason);
        $this->assertSame(SignInSessionEnd::Suspended, $this->stored($personal['session'])->end_reason);
        $this->assertNull($this->stored($stranger['session'])->ended_at);
        $this->assertSame(1, $this->entries('signInSession', $signedIn['session']->public_id, 'updated'), 'Running it twice ends nothing more.');
        $this->app->make(SuspensionRepository::class)->reinstate($signedIn['person'], ActedBy::person($this->people->person()));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
    }

    public function test_the_address_listener_ends_every_other_browser_and_no_personal_token(): void
    {
        $signedIn = $this->callers->signedIn();
        $kept = $this->callers->signedIn($signedIn['person']);
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $signIns = $this->app->make(SignInAddressRepository::class);
        $listener = $this->app->make(EndSessionsOnSignInAddressChange::class);

        $signIns->changeOwnAddress($signedIn['person'], 'kept-'.bin2hex(random_bytes(4)).'@example.org', $kept['session']->publicId());
        $listener->handle($this->hook(HookName::SignInAddressChanged, $this->lastChangeHook()));

        $this->assertSame(SignInSessionEnd::SignInAddressChanged, $this->stored($signedIn['session'])->end_reason);
        $this->assertNull($this->stored($kept['session'])->ended_at);
        $this->assertNull($this->stored($personal['session'])->ended_at);

        $this->travel(1)->seconds();
        $forThem = 'for-them-'.bin2hex(random_bytes(4)).'@example.org';
        $check = $signIns->recordIdCheck($signedIn['person'], 'driver license', ActedBy::person($this->people->person()), $forThem, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);
        $signIns->changeAddressForAnother($signedIn['person'], $forThem, $check);
        $listener->handle($this->hook(HookName::SignInAddressChanged, $this->lastChangeHook()));

        $this->assertSame(SignInSessionEnd::SignInAddressChanged, $this->stored($kept['session'])->end_reason, 'A change made for the person ends them all.');
        $this->assertNull($this->stored($personal['session'])->ended_at);
    }

    public function test_a_person_s_own_change_of_address_records_the_session_it_was_made_in_and_that_one_is_kept(): void
    {
        $other = $this->callers->signedIn();
        $changing = $this->callers->signedIn($other['person']);
        $signIns = $this->app->make(SignInAddressRepository::class);
        $address = 'own-change-'.bin2hex(random_bytes(4)).'@example.org';

        $this->assertSame(SignInAddressResult::Changed, $signIns->changeOwnAddress($other['person'], $address, $changing['session']->publicId()));
        $about = $this->lastChangeHook();
        $this->assertArrayNotHasKey('signInSessionId', $about, 'The hook every outside subscriber receives names no session.');
        $this->assertSame($changing['session']->id, $signIns->findChange((string) ($about['signInAddressChangeId'] ?? ''))?->sign_in_session_id);
        $this->app->make(EndSessionsOnSignInAddressChange::class)->handle($this->hook(HookName::SignInAddressChanged, $about));

        $this->assertNull($this->stored($changing['session'])->ended_at, 'The session the change was made in is kept.');
        $this->assertSame(SignInSessionEnd::SignInAddressChanged, $this->stored($other['session'])->end_reason);
    }

    public function test_a_change_whose_listener_never_runs_still_leaves_only_the_session_it_was_made_in_live(): void
    {
        $older = $this->callers->signedIn();
        $changing = $this->callers->signedIn($older['person']);
        $personal = $this->callers->withPersonalToken($older['person']);

        $this->app->make(SignInAddressRepository::class)->changeOwnAddress($older['person'], 'unheard-'.bin2hex(random_bytes(4)).'@example.org', $changing['session']->publicId());
        $this->travel(1)->seconds();
        $after = $this->callers->signedIn($older['person']);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $older['headers'])->assertStatus(401);
        $this->assertNull($this->stored($older['session'])->ended_at, 'Nothing has recorded the end; the session is not live all the same.');
        foreach ([$changing, $personal, $after] as $live) {
            $this->callOperation('GET', '/api/v1/tokens/current', headers: $live['headers'])->assertStatus(200);
        }
    }

    public function test_a_change_records_no_session_of_another_person_and_the_listener_keeps_none(): void
    {
        $signedIn = $this->callers->signedIn();
        $stranger = $this->callers->signedIn();

        $this->app->make(SignInAddressRepository::class)->changeOwnAddress($signedIn['person'], 'stranger-'.bin2hex(random_bytes(4)).'@example.org', $stranger['session']->publicId());
        $about = $this->lastChangeHook();
        $this->assertNull($this->app->make(SignInAddressRepository::class)->findChange((string) ($about['signInAddressChangeId'] ?? ''))?->sign_in_session_id);
        $this->app->make(EndSessionsOnSignInAddressChange::class)->handle($this->hook(HookName::SignInAddressChanged, $about));

        $this->assertNotNull($this->stored($signedIn['session'])->ended_at);
        $this->assertNull($this->stored($stranger['session'])->ended_at);
    }

    public function test_a_late_run_of_either_listener_ends_no_session_made_after_the_hook(): void
    {
        $person = $this->people->withSignIn();
        $before = $this->callers->signedIn($person);
        $happenedAt = new \DateTimeImmutable;
        $this->travel(5)->seconds();
        $after = $this->callers->signedIn($person);
        $afterPersonal = $this->callers->withPersonalToken($person);

        $this->app->make(EndSessionsOnSignInAddressChange::class)->handle($this->hook(HookName::SignInAddressChanged, ['personId' => $person->public_id], $happenedAt));
        $this->app->make(EndSessionsOnSuspension::class)->handle($this->hook(HookName::MembershipSuspended, ['personId' => $person->public_id], $happenedAt));

        $this->assertSame(SignInSessionEnd::SignInAddressChanged, $this->stored($before['session'])->end_reason);
        $this->assertNull($this->stored($after['session'])->ended_at, 'A browser signed in after the change goes on.');
        $this->assertNull($this->stored($afterPersonal['session'])->ended_at, 'A personal token made after the suspension goes on.');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $after['headers'])->assertStatus(200);
    }

    public function test_a_session_made_before_a_suspension_stays_ended_after_it_is_lifted_though_the_listener_never_ran(): void
    {
        $before = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($before['person']);
        $admin = $this->people->person();
        $this->app->make(SuspensionRepository::class)->suspend($before['person'], 'For the test.', ActedBy::person($admin));
        $this->travel(5)->seconds();
        $this->app->make(SuspensionRepository::class)->reinstate($before['person'], ActedBy::person($admin));
        $this->travel(5)->seconds();
        $after = $this->callers->signedIn($before['person']);

        $this->assertNull($this->stored($before['session'])->ended_at, 'Nothing recorded the end.');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $before['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
        $this->assertFalse($this->app->make(SignInSessionRepository::class)->isLive($this->stored($before['session'])));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $after['headers'])->assertStatus(200);
    }

    public function test_a_session_kept_in_use_ends_at_its_greatest_age(): void
    {
        $this->settings->set('signInIdleSeconds', 3_600);
        $this->settings->set('signInGreatestAgeSeconds', 10_000);
        $sessions = $this->app->make(SignInSessionRepository::class);
        $session = $this->callers->signedIn()['session'];

        foreach ([3_000, 3_000, 3_000] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->assertTrue($sessions->isLive($this->stored($session)), 'Used within every idle window, it is live.');
            $sessions->touch($session);
        }
        $this->travel(1_100)->seconds();

        $this->assertFalse($sessions->isLive($this->stored($session)), 'Past its greatest age it ends, used or not.');
        $this->assertNull($sessions->findLive($session->public_id));
    }

    public function test_a_merge_ends_the_sessions_of_the_sign_in_not_kept_and_moves_every_one(): void
    {
        $kept = $this->callers->signedIn();
        $merged = $this->callers->signedIn();
        $mergedPersonal = $this->callers->withPersonalToken($merged['person']);

        $result = DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept['person'], $merged['person'], $kept['person']));

        $this->assertNotInstanceOf(Refusal::class, $result);
        $this->assertSame(0, (new SignInSession)->newQuery()->where('person_id', $merged['person']->id)->count());
        $this->assertSame(SignInSessionEnd::MergedAway, $this->stored($merged['session'])->end_reason);
        $this->assertSame(SignInSessionEnd::MergedAway, $this->stored($mergedPersonal['session'])->end_reason);
        $this->assertSame($kept['person']->id, $this->stored($merged['session'])->person_id);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $kept['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $merged['headers'])->assertStatus(401);
    }

    #[Group('slow')]
    public function test_signing_everyone_out_ends_every_session_and_personal_token_and_revokes_every_token(): void
    {
        $this->settings->set('signInIdleSeconds', 3_600);
        $runOut = $this->callers->signedIn();
        $this->travel(3_700)->seconds();
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();

        $this->app->make(SignInSessionRepository::class)->revokeAllTokens();
        $ended = $this->app->make(SignInSessionRepository::class)->endAllSessions()->ended;

        $this->assertGreaterThanOrEqual(2, $ended);
        $this->assertSame(SignInSessionEnd::EveryoneSignedOut, $this->stored($signedIn['session'])->end_reason);
        $this->assertSame(SignInSessionEnd::EveryoneSignedOut, $this->stored($runOut['session'])->end_reason, 'A session already run out is ended too.');
        $this->settings->set('signInIdleSeconds', 2_592_000);
        $this->assertFalse($this->app->make(SignInSessionRepository::class)->isLive($this->stored($runOut['session'])), 'Raising the idle limit afterwards brings no session back.');
        $this->assertSame(0, DB::table('oauth_access_tokens')->where('revoked', false)->count());
        $this->assertSame(0, DB::table('oauth_refresh_tokens')->where('revoked', false)->count());
        $this->assertSame(SignInSessionEnd::EveryoneSignedOut, $this->stored($personal['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
    }

    /**
     * What the latest `signInAddress.changed` announced was about.
     *
     * @return array<string, mixed>
     */
    private function lastChangeHook(): array
    {
        $changes = array_values(array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === HookName::SignInAddressChanged));
        $last = end($changes);
        $this->assertIsArray($last);

        return $last[1];
    }

    /**
     * A hook as the hooks part gives it to a listener, made from what was announced.
     *
     * @param  HookName  $name  The hook.
     * @param  array<string, string|int|bool|null>  $about  The ids and facts, as announced.
     * @param  ?\DateTimeImmutable  $happenedAt  When the hook happened; now when null.
     */
    private function hook(HookName $name, array $about, ?\DateTimeImmutable $happenedAt = null): HookAnnouncement
    {
        ['ids' => $ids, 'details' => $facts] = HookAnnouncement::split($about);

        return new HookAnnouncement($this->app->make(PublicIdGenerator::class)->next(), $name, HookAnnouncement::VERSION, $happenedAt ?? new \DateTimeImmutable, $ids, [], $facts, null, null, null);
    }
}
