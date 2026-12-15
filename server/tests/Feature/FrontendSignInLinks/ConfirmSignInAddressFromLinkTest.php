<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\SignInPages\LinkType;
use App\Jobs\SignInPages\SendUndoAddressLink;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The operation confirmSignInAddressFromLink (docs/design.md MEM-21, SEC-32, API-13, R96): the press of
 * a link that confirms a new sign-in address, opened on the frontend, makes the change, signs nobody in
 * and answers 204; a second press moments later is answered as the first; a person's own change confirmed
 * here sends the undo's link to land on this frontend; a press naming an opening replaced since, a browser
 * with a link of another type open, and a key without the mark are each refused, with nothing changed.
 */
final class ConfirmSignInAddressFromLinkTest extends FrontendSignInLinksTestCase
{
    public function test_a_press_makes_the_change_signs_nobody_in_and_a_second_press_is_answered_as_the_first(): void
    {
        $person = $this->people->withSignIn();
        $new = 'new-'.Str::lower(Str::random(10)).'@example.org';
        $secret = $this->confirmingLink($person, $new, false);
        $handle = $this->opened($secret);

        $confirmed = $this->pass('signInAddressConfirmations', null, $handle);

        $confirmed->assertStatus(204)->assertNoContent();
        $this->assertSame($new, $this->addressOf($person));
        $this->assertSame([], $this->openSessionsOf($person), 'Confirming signs nobody in.');
        $this->assertNotNull($this->linkOf($secret)->used_at);
        $this->pass('signInAddressConfirmations', null, $this->handleOf($confirmed))->assertStatus(204);
    }

    public function test_a_persons_own_change_confirmed_here_sends_the_undo_to_land_on_this_frontend(): void
    {
        $person = $this->people->withSignIn();
        $old = $this->addressOf($person);
        $handle = $this->opened($this->confirmingLink($person, 'own-'.Str::lower(Str::random(10)).'@example.org', true));

        $this->pass('signInAddressConfirmations', null, $handle)->assertStatus(204);
        $queued = [];
        foreach (DB::table('jobs')->where('queue', $this->queue->name)->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendUndoAddressLink::class]]) : null;
            if ($job instanceof SendUndoAddressLink) {
                $queued[] = $job->statedOrigin;
            }
        }
        $this->assertSame([$this->frontend->origin], $queued, 'The undo\'s job carries the origin of the frontend whose call confirmed the change.');
        $this->workQueue();

        $sent = $this->notifier->to(SignInPagesNotices::UNDO_LINK, $old);
        $this->assertCount(1, $sent);
        $this->assertLandsOn($this->frontend->origin, (string) ($sent[0]->secrets['link'] ?? ''));
    }

    public function test_a_press_naming_an_opening_replaced_since_changes_nothing(): void
    {
        $person = $this->people->withSignIn();
        $old = $this->addressOf($person);
        $secret = $this->confirmingLink($person, 'new-'.Str::lower(Str::random(10)).'@example.org', false);
        $shown = $this->pass('openedLinks', ['secret' => $secret]);
        $later = $this->pass('openedLinks', ['secret' => $this->confirmingLink($person, 'later-'.Str::lower(Str::random(10)).'@example.org', false)], $this->handleOf($shown));

        $this->pass('signInAddressConfirmations', ['openingId' => (string) $shown->json('openingId')], $this->handleOf($later))
            ->assertStatus(409)->assertJsonPath('error.code', 'anotherLinkOpened');

        $this->assertSame($old, $this->addressOf($person));
        $this->assertNull($this->linkOf($secret)->used_at);
    }

    public function test_a_browser_with_a_link_of_another_type_open_is_answered_link_not_working(): void
    {
        $person = $this->people->withSignIn();
        $signIn = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);

        $this->pass('signInAddressConfirmations', null, $this->opened(self::secretOf($signIn->url)))
            ->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');

        $this->assertNull($this->linkOf(self::secretOf($signIn->url))->used_at);
    }

    public function test_a_key_without_the_mark_is_refused_before_anything_is_read(): void
    {
        $person = $this->people->withSignIn();
        $old = $this->addressOf($person);
        $handle = $this->opened($this->confirmingLink($person, 'new-'.Str::lower(Str::random(10)).'@example.org', false));
        $sessions = DB::table('laravel_sessions')->count();

        $this->pass('signInAddressConfirmations', null, $handle, $this->unmarkedKey())
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.signIn.pass');

        $this->assertSame($old, $this->addressOf($person));
        $this->assertSame($sessions, DB::table('laravel_sessions')->count());
    }
}
