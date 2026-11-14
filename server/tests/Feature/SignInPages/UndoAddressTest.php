<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\SignInAddressUndos;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The undo of a person's own change of sign-in address (docs/design.md MEM-21, SEC-21, R95): the change
 * sends the old address a link of its own, naming nobody; pressed in any browser within the set time it
 * puts the old address back, as a change recorded as the undo, ends every session of the person, uses up
 * their links and announces the change; after the time, after a later change, while the old address is
 * somebody else's, or a second time, it does nothing; a change made for the person by a volunteer sends
 * no undo.
 */
final class UndoAddressTest extends SignInPagesTestCase
{
    public function test_an_undo_within_the_time_puts_the_old_address_back_and_signs_the_person_out_everywhere(): void
    {
        [$person, $old, $new] = $this->movedByThemselves();
        $undo = $this->linkSentTo(SignInPagesNotices::UNDO_LINK, $old);
        $this->assertArrayNotHasKey('name', $this->notifier->to(SignInPagesNotices::UNDO_LINK, $old)[0]->parameters, 'The undo names nobody.');
        $this->assertCount(1, $this->openSessionsOf($person));
        $personal = $this->callers->withPersonalToken($person);
        $announced = $this->addressChangesAnnounced($person);

        $this->cookie = null;
        $this->assertSame('/signIn/undoAddress', $this->pathOf($this->browse('GET', $undo)));
        $this->browse('GET', '/signIn/undoAddress')->assertStatus(200)->assertSee('Put this address back');
        $undone = $this->browse('POST', '/signIn/undoAddress');

        $this->assertSame('/signIn/addressUndone', $this->pathOf($undone));
        $this->follow($undone)->assertSee('This address is your sign-in address again')->assertSee('Get a link to choose a new password');
        $this->assertSame($old, $this->addressOf($person));
        $this->assertSame([], $this->openSessionsOf($person), 'Every browser of theirs is signed out.');
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($personal['session']->id)->firstOrFail()->ended_at, 'Their personal tokens end too.');
        $latest = (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame($old, $latest->address);
        $this->assertSame($new, $latest->previous_address);
        $this->assertNotNull($latest->undoes_sign_in_address_change_id, 'The change is recorded as the undo.');
        $this->assertSame($announced + 1, $this->addressChangesAnnounced($person), 'The undo is announced as a change.');
        $this->assertSame(0, (new SignInLink)->newQuery()->where('person_id', $person->id)->whereNull('used_at')->count(), 'Every link of theirs is used up.');
    }

    public function test_the_undo_is_owed_in_the_changes_transaction_and_sent_by_the_worker(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $old = $this->addressOf($person);
        $new = 'owed-'.Str::lower(Str::random(10)).'@example.org';
        $this->signInWithPassword($old);
        $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $new]);
        $this->workQueue();
        $this->cookie = null;
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new));
        $this->browse('POST', '/signIn/confirmAddress');

        $this->assertSame([], $this->notifier->to(SignInPagesNotices::UNDO_LINK, $old), 'Nothing is sent in the request.');
        $this->assertSame(0, (new SignInLink)->newQuery()->where('person_id', $person->id)->where('kind', 'undoSignInAddress')->count(), 'No secret is made before the worker sends it.');
        $this->assertSame(1, $this->waitingJobs(), 'The undo waits on the queue, committed with the change.');
        $this->workQueue();
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::UNDO_LINK, $old));
    }

    public function test_a_new_password_set_from_the_new_address_leaves_the_undo_working(): void
    {
        [$person, $old, $new] = $this->movedByThemselves();
        $undo = $this->linkSentTo(SignInPagesNotices::UNDO_LINK, $old);
        $this->cookie = null;
        $this->browse('POST', '/signIn/reset', ['address' => $new]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::RESET_LINK, $new));
        $this->browse('POST', '/signIn/newPassword', ['password' => 'a password the mover chose', 'passwordAgain' => 'a password the mover chose']);
        $this->assertSame(0, (new SignInLink)->newQuery()->where('person_id', $person->id)->whereNull('used_at')->where('kind', '!=', 'undoSignInAddress')->count(), 'Every other link is used up.');

        $this->cookie = null;
        $this->assertSame('/signIn/undoAddress', $this->pathOf($this->browse('GET', $undo)));
        $this->assertSame('/signIn/addressUndone', $this->pathOf($this->browse('POST', '/signIn/undoAddress')));
        $this->assertSame($old, $this->addressOf($person));
        $this->assertSame([], $this->openSessionsOf($person), 'The undo signs the mover out as well.');
    }

    public function test_an_undo_after_the_time_does_nothing(): void
    {
        [$person, $old, $new] = $this->movedByThemselves();
        $undo = $this->linkSentTo(SignInPagesNotices::UNDO_LINK, $old);
        $this->travel($this->settings->integer(SignInPagesSettings::SIGN_IN_ADDRESS_UNDO_SECONDS) + 1)->seconds();

        $this->cookie = null;
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $undo)));
        $this->assertSame($new, $this->addressOf($person));
    }

    public function test_an_undo_after_a_later_change_does_nothing_and_leaves_its_link_as_it_was(): void
    {
        [$person, $old, $new] = $this->movedByThemselves();
        $undo = $this->linkSentTo(SignInPagesNotices::UNDO_LINK, $old);
        $later = 'later-'.Str::lower(Str::random(10)).'@example.org';
        DB::transaction(fn (): mixed => $this->app->make(SignInAddresses::class)->changeOwn($person, $later));

        $this->cookie = null;
        $this->browse('GET', $undo);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/undoAddress')));
        $this->assertSame($later, $this->addressOf($person));
        $this->assertNull((new SignInLink)->newQuery()->where('person_id', $person->id)->where('kind', 'undoSignInAddress')->firstOrFail()->used_at);
        $this->assertNotSame($new, $this->addressOf($person));
    }

    public function test_an_undo_while_the_old_address_is_somebody_elses_does_nothing(): void
    {
        [$person, $old, $new] = $this->movedByThemselves();
        $undo = $this->linkSentTo(SignInPagesNotices::UNDO_LINK, $old);
        $other = $this->people->withSignIn();
        DB::transaction(fn (): mixed => $this->app->make(SignInAddresses::class)->changeOwn($other, $old));

        $this->cookie = null;
        $this->browse('GET', $undo);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/undoAddress')));
        $this->assertSame($new, $this->addressOf($person));
        $this->assertSame($old, $this->addressOf($other));
    }

    public function test_an_undo_pressed_twice_undoes_once_and_a_press_later_or_elsewhere_does_nothing(): void
    {
        [$person, $old] = $this->movedByThemselves();
        $undo = $this->linkSentTo(SignInPagesNotices::UNDO_LINK, $old);
        $this->cookie = null;
        $this->browse('GET', $undo);
        $this->browse('POST', '/signIn/undoAddress');
        $changes = (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->count();

        $this->assertSame('/signIn/addressUndone', $this->pathOf($this->browse('POST', '/signIn/undoAddress')), 'A second press is answered as the first.');
        $this->assertSame($changes, (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->count(), 'Nothing is changed a second time.');
        $this->cookie = null;
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $undo)));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/undoAddress')));
        $this->assertSame($old, $this->addressOf($person));
    }

    public function test_while_the_undo_can_be_pressed_a_further_own_change_is_refused_and_the_first_undo_still_puts_the_address_back(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $old = $this->addressOf($person);
        $new = 'first-'.Str::lower(Str::random(10)).'@example.org';
        $pending = 'pending-'.Str::lower(Str::random(10)).'@example.org';
        $this->signInWithPassword($old);
        $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $new]);
        $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $pending]);
        $this->workQueue();
        $own = $this->cookie;
        $this->cookie = null;
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new));
        $this->assertSame('/signIn/addressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));
        $this->workQueue();

        $this->cookie = null;
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $pending));
        $this->browse('POST', '/signIn/confirmAddress');
        $this->assertSame($new, $this->addressOf($person), 'A link asked before the first change was made changes nothing while its undo can be pressed.');

        $this->cookie = $own;
        $third = 'third-'.Str::lower(Str::random(10)).'@example.org';
        $refused = $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $third]);
        $this->follow($refused)->assertSee('You can change it again after');
        $this->workQueue();
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $third), 'No link goes to the third address.');
        $refusal = $this->app->make(SignInAddressUndos::class)->ownChangeRefusal($person);
        $this->assertNotNull($refusal);
        $this->assertSame(RefusalCode::UndoPending, $refusal->code);

        $this->cookie = null;
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::UNDO_LINK, $old));
        $this->assertSame('/signIn/addressUndone', $this->pathOf($this->browse('POST', '/signIn/undoAddress')));
        $this->assertSame($old, $this->addressOf($person), 'The first undo puts the first address back.');
        $this->assertSame([], $this->openSessionsOf($person));
        $this->assertNull($this->app->make(SignInAddressUndos::class)->ownChangeRefusal($person), 'An undo has no undo, so nothing waits after it.');
    }

    public function test_once_the_undos_time_ends_the_person_may_change_the_address_again_and_a_volunteer_may_at_any_time(): void
    {
        [$person] = $this->movedByThemselves();
        $undos = $this->app->make(SignInAddressUndos::class);
        $this->assertNotNull($undos->ownChangeRefusal($person));

        $given = 'given-'.Str::lower(Str::random(10)).'@example.org';
        DB::transaction(function () use ($person, $given): void {
            $check = $this->app->make(SignInAddresses::class)->recordIdSeen($person, 'driver license', $this->people->person(), $given, false);
            $this->app->make(SignInAddressConfirmations::class)->ask($person, $given, $check);
        });
        $this->workQueue();
        $this->cookie = null;
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $given));
        $this->browse('POST', '/signIn/confirmAddress');
        $this->assertSame($given, $this->addressOf($person), 'A volunteer\'s change after their check is made.');
        $this->assertNull($undos->ownChangeRefusal($person));

        [$other] = $this->movedByThemselves();
        $this->travel($this->settings->integer(SignInPagesSettings::SIGN_IN_ADDRESS_UNDO_SECONDS) + 1)->seconds();
        $this->assertNull($undos->ownChangeRefusal($other), 'Once the undo\'s time ends the person may change it again.');
    }

    public function test_the_browser_that_changed_the_address_is_known_to_the_new_one_when_strangers_spent_its_days_wrong_passwords(): void
    {
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_PER_ADDRESS_PER_DAY, 2);
        [$person, , $new] = $this->movedByThemselves();
        $own = $this->cookie;
        foreach (range(1, 3) as $source) {
            $this->cookie = null;
            $this->browserAddress = self::randomAddress('2001:db8:60', (string) $source);
            $this->signInWithPassword($new, 'a wrong password tried');
        }

        $this->cookie = $own;
        $this->browserAddress = self::randomAddress('2001:db8:61', '1');
        $changed = $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => 'a password of their own', 'passwordAgain' => 'a password of their own']);

        $this->follow($changed)->assertDontSee('too many wrong passwords');
        $this->signInWithPassword($new, 'a password of their own');
        $this->assertNotSame([], $this->openSessionsOf($person), 'The new password was set by the kept browser.');
    }

    public function test_a_change_a_volunteer_made_for_the_person_sends_no_undo(): void
    {
        $person = $this->people->withSignIn();
        $old = $this->addressOf($person);
        $new = 'given-'.Str::lower(Str::random(10)).'@example.org';
        DB::transaction(function () use ($person, $new): void {
            $check = $this->app->make(SignInAddresses::class)->recordIdSeen($person, 'driver license', $this->people->person(), $new, false);
            $this->app->make(SignInAddressConfirmations::class)->ask($person, $new, $check);
        });
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new));
        $this->browse('POST', '/signIn/confirmAddress');

        $this->assertSame($new, $this->addressOf($person));
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::UNDO_LINK, $old));
    }

    /**
     * How many changes of a person's sign-in address were announced.
     *
     * @param  Person  $person  The person.
     */
    private function addressChangesAnnounced(Person $person): int
    {
        return count(array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === HookName::SignInAddressChanged && ($hook[1]['personId'] ?? null) === $person->public_id));
    }

    /**
     * A person who changed their own sign-in address on the security page, signed in in this browser,
     * and confirmed it from the new address in another.
     *
     * @return array{0: Person, 1: string, 2: string} The person, the old address and the new one.
     */
    private function movedByThemselves(): array
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $old = $this->addressOf($person);
        $new = 'moved-'.Str::lower(Str::random(10)).'@example.org';
        $this->signInWithPassword($old);
        $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $new]);
        $this->workQueue();
        $link = $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new);
        $own = $this->cookie;
        $this->cookie = null;
        $this->browse('GET', $link);
        $this->assertSame('/signIn/addressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));
        $this->workQueue();
        $this->cookie = $own;
        $this->assertSame($new, $this->addressOf($person));

        return [$person, $old, $new];
    }
}
