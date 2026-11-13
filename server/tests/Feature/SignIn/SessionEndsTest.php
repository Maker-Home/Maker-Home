<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SignInAddresses;
use App\Contracts\People\Suspensions;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\HookName;
use App\Enums\People\SignInAddressOutcome;
use App\Enums\SignIn\SignInSessionEnd;
use App\Listeners\SignIn\EndSessionsOnSignInAddressChange;
use App\Listeners\SignIn\EndSessionsOnSuspension;
use App\Models\SignIn\SignInSession;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * What ends sign-in sessions from elsewhere (docs/design.md SEC-21, SEC-29, MEM-10, MEM-14, D177): a
 * suspension ends every session of the person and their personal tokens; a changed sign-in address ends
 * their browsers' sessions but the one it was made in, and no personal token; a merge ends the sessions
 * of the sign-in not kept and moves the rest; and signing everyone out ends every session and every
 * token of everyone.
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
        $this->app->make(Suspensions::class)->suspend($signedIn['person'], 'For the test.', $this->people->person());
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
        $this->app->make(Suspensions::class)->reinstate($signedIn['person'], $this->people->person());
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
    }

    public function test_the_address_listener_ends_every_other_browser_and_no_personal_token(): void
    {
        $signedIn = $this->callers->signedIn();
        $kept = $this->callers->signedIn($signedIn['person']);
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $listener = $this->app->make(EndSessionsOnSignInAddressChange::class);

        $listener->handle($this->hook(HookName::SignInAddressChanged, ['personId' => $signedIn['person']->public_id, 'signInSessionId' => $kept['session']->public_id]));

        $this->assertSame(SignInSessionEnd::SignInAddressChanged, $this->stored($signedIn['session'])->end_reason);
        $this->assertNull($this->stored($kept['session'])->ended_at);
        $this->assertNull($this->stored($personal['session'])->ended_at);

        $listener->handle($this->hook(HookName::SignInAddressChanged, ['personId' => $signedIn['person']->public_id, 'contactPointId' => null]));

        $this->assertSame(SignInSessionEnd::SignInAddressChanged, $this->stored($kept['session'])->end_reason, 'A change made for the person ends them all.');
        $this->assertNull($this->stored($personal['session'])->ended_at);
    }

    public function test_a_person_s_own_change_of_address_names_the_session_it_was_made_in_and_that_one_is_kept(): void
    {
        $other = $this->callers->signedIn();
        $changing = $this->callers->signedIn($other['person']);
        $signIns = $this->app->make(SignInAddresses::class);
        $address = 'own-change-'.bin2hex(random_bytes(4)).'@example.org';

        $this->assertSame(SignInAddressOutcome::Changed, $signIns->changeOwn($other['person'], $address, $changing['session']->publicId()));
        $about = end($this->hooks->announced);
        $this->assertIsArray($about);
        $this->assertSame([HookName::SignInAddressChanged, $changing['session']->public_id], [$about[0], $about[1]['signInSessionId'] ?? null]);
        $this->app->make(EndSessionsOnSignInAddressChange::class)->handle($this->hook(HookName::SignInAddressChanged, $about[1]));

        $this->assertNull($this->stored($changing['session'])->ended_at, 'The session the change was made in is kept.');
        $this->assertSame(SignInSessionEnd::SignInAddressChanged, $this->stored($other['session'])->end_reason);
    }

    public function test_the_address_listener_keeps_no_session_of_another_person(): void
    {
        $signedIn = $this->callers->signedIn();
        $stranger = $this->callers->signedIn();

        $this->app->make(EndSessionsOnSignInAddressChange::class)->handle($this->hook(HookName::SignInAddressChanged, ['personId' => $signedIn['person']->public_id, 'signInSessionId' => $stranger['session']->public_id]));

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
        $this->app->make(Suspensions::class)->suspend($before['person'], 'For the test.', $admin);
        $this->travel(5)->seconds();
        $this->app->make(Suspensions::class)->reinstate($before['person'], $admin);
        $this->travel(5)->seconds();
        $after = $this->callers->signedIn($before['person']);

        $this->assertNull($this->stored($before['session'])->ended_at, 'Nothing recorded the end.');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $before['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
        $this->assertFalse($this->app->make(SignInSessions::class)->isLive($this->stored($before['session'])));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $after['headers'])->assertStatus(200);
    }

    public function test_a_session_kept_in_use_ends_at_its_greatest_age(): void
    {
        $this->settings->set('signInIdleSeconds', 3_600);
        $this->settings->set('signInGreatestAgeSeconds', 10_000);
        $sessions = $this->app->make(SignInSessions::class);
        $session = $this->callers->signedIn()['session'];

        foreach ([3_000, 3_000, 3_000] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->assertTrue($sessions->isLive($this->stored($session)), 'Used within every idle window, it is live.');
            $sessions->touch($session);
        }
        $this->travel(1_100)->seconds();

        $this->assertFalse($sessions->isLive($this->stored($session)), 'Past its greatest age it ends, used or not.');
        $this->assertNull($sessions->live($session->public_id));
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

    public function test_signing_everyone_out_ends_every_session_and_personal_token_and_revokes_every_token(): void
    {
        $this->settings->set('signInIdleSeconds', 3_600);
        $runOut = $this->callers->signedIn();
        $this->travel(3_700)->seconds();
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();

        $ended = $this->app->make(SignInSessions::class)->endEveryone();

        $this->assertGreaterThanOrEqual(2, $ended);
        $this->assertSame(SignInSessionEnd::EveryoneSignedOut, $this->stored($signedIn['session'])->end_reason);
        $this->assertNull($this->stored($runOut['session'])->ended_at, 'A session already run out is not read or written.');
        $this->assertFalse($this->app->make(SignInSessions::class)->isLive($this->stored($runOut['session'])));
        $this->assertSame(0, DB::table('oauth_access_tokens')->where('revoked', false)->count());
        $this->assertSame(0, DB::table('oauth_refresh_tokens')->where('revoked', false)->count());
        $this->assertSame(SignInSessionEnd::EveryoneSignedOut, $this->stored($personal['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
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
        ['ids' => $ids, 'facts' => $facts] = HookAnnouncement::split($about);

        return new HookAnnouncement($this->app->make(PublicIdGenerator::class)->next(), $name, HookAnnouncement::VERSION, $happenedAt ?? new \DateTimeImmutable, $ids, [], $facts, null, null, null);
    }
}
