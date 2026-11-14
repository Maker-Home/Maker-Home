<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\OperatorFacts;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Str;
use Tests\Support\FixedOperatorFacts;

/**
 * Links used up by what ends a person's sessions (docs/design.md MEM-21, SEC-20, SEC-21, SEC-29, R94): a
 * person's own address link confirms nothing once the session it was asked in has ended or the password
 * was changed; a new password, a new sign-in address and signing everyone out each make every link sent
 * before stop working; a link asked for afterwards works as any other.
 */
final class LinksUsedUpTest extends SignInPagesTestCase
{
    public function test_an_own_address_link_changes_nothing_once_the_password_was_changed_from_another_session(): void
    {
        [$person, $old, $new, $link] = $this->ownAddressLinkAsked();
        $this->cookie = null;
        $this->signInWithPassword($old);
        $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => 'the owner chose another', 'passwordAgain' => 'the owner chose another']);

        $this->cookie = null;
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $link)));
        $this->assertSame($old, $this->addressOf($person));
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::UNDO_LINK, $old));
        $this->assertNotSame($new, $this->addressOf($person));
    }

    public function test_an_own_address_link_changes_nothing_once_the_session_it_was_asked_in_has_ended(): void
    {
        [$person, $old, , $link] = $this->ownAddressLinkAsked();
        $this->browse('POST', '/signIn/signOut');

        $this->cookie = null;
        $this->assertSame('/signIn/confirmAddress', $this->pathOf($this->browse('GET', $link)));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));
        $this->assertSame($old, $this->addressOf($person));
    }

    public function test_a_new_password_makes_a_reset_link_sent_before_it_stop_working_and_one_asked_after_works(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $this->browse('POST', '/signIn/reset', ['address' => $address]);
        $this->workQueue();
        $before = $this->linkSentTo(SignInPagesNotices::RESET_LINK, $address);
        $this->signInWithPassword($address);
        $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => 'a newer password here', 'passwordAgain' => 'a newer password here']);
        $this->browse('POST', '/signIn/reset', ['address' => $address]);
        $this->workQueue();
        $after = $this->linkSentTo(SignInPagesNotices::RESET_LINK, $address);

        $this->cookie = null;
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $before)));
        $this->assertSame('/signIn/newPassword', $this->pathOf($this->browse('GET', $after)));
    }

    public function test_a_new_sign_in_address_makes_a_link_sent_to_the_old_one_stop_working(): void
    {
        [$person, $old, , $link] = $this->ownAddressLinkAsked();
        $this->browse('POST', '/signIn/link', ['address' => $old]);
        $this->workQueue();
        $signInLink = $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $old);
        $this->browse('GET', $link);
        $this->assertSame('/signIn/addressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));
        $this->assertNotSame($old, $this->addressOf($person));

        $this->cookie = null;
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $signInLink)));
    }

    public function test_signing_everyone_out_makes_every_unused_link_stop_working(): void
    {
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $person = $this->people->withSignIn();
        $for = $this->people->person();
        $address = $this->addressOf($person);
        $this->browse('POST', '/signIn/link', ['address' => $address]);
        $this->workQueue();
        $link = $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $address);

        [$exitCode, $output] = $this->runCommand('mh:admin:sign-everyone-out', ['--for' => $for->public_id]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(0, (new SignInLink)->newQuery()->whereNull('used_at')->where('expires_at', '>', now())->count());
        $this->cookie = null;
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $link)));
    }

    public function test_signing_everyone_out_uses_up_the_links_before_it_ends_the_sessions(): void
    {
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $written = [];
        $events = $this->app->make('events');
        $events->listen('eloquent.saved: '.SignInLink::class, static function () use (&$written): void {
            $written[] = 'link';
        });
        $events->listen('eloquent.saved: '.SignInSession::class, static function () use (&$written): void {
            $written[] = 'session';
        });

        [$exitCode, $output] = $this->runCommand('mh:admin:sign-everyone-out', ['--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertContains('link', $written);
        $this->assertContains('session', $written);
        $this->assertLessThan(array_search('session', $written, true), array_search('link', $written, true));
        $this->assertNotContains('link', array_slice($written, (int) array_search('session', $written, true)), 'No link is used up after the first session ends, so a link pressed in between finds itself used.');
    }

    /**
     * A person signed in with their password in this browser who asked on the security page to change
     * their sign-in address, and the link sent to the new address.
     *
     * @return array{0: Person, 1: string, 2: string, 3: string} The person, the old address, the new one
     *                                                           and the link's path.
     */
    private function ownAddressLinkAsked(): array
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $old = $this->addressOf($person);
        $new = 'moved-'.Str::lower(Str::random(10)).'@example.org';
        $this->signInWithPassword($old);
        $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $new]);
        $this->workQueue();

        return [$person, $old, $new, $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new)];
    }
}
