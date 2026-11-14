<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\TiedBy;
use App\Enums\People\SignInAddressOutcome;
use App\Jobs\Notifications\MatchChatAccounts;
use App\Listeners\Notifications\MatchChatAccountsOnSignInAddress;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\UntiedChatAccount;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Services\Notifications\ChatAccountMatches;
use App\Services\Notifications\ChatAccountService;
use App\Support\Hooks\HookListeners;
use App\Support\Integrations\InstalledProvider;
use App\Support\People\DetailsChange;
use App\Support\Refusal;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Tests\Support\People\ChargedPeople;

/**
 * A person's chat account found by their email address (docs/design.md SLK-2, D149, R78, R103): asked of
 * each transport that declares it finds accounts, when a person gains or changes a sign-in address and
 * by a daily run for people with none, and tied as a match. Only an address known to be the person's is
 * asked about; a tie made by hand or by an import is kept, and a match is replaced by what a new address
 * finds; an account another person holds is not tied; the daily run asks a bounded number of people,
 * the newest first, and the next run goes on from where it stopped.
 */
final class ChatAccountMatchesTest extends NotificationsTestCase
{
    public function test_a_new_sign_in_address_finds_the_persons_chat_account_and_ties_it_as_a_match(): void
    {
        $chat = $this->finder();
        $person = $this->knownPerson();
        $account = $this->accountFor($person);

        $this->signInAddressChanged($person);

        $this->assertSame([[$chat->recordId, $account, TiedBy::Match]], $this->tiesOf($person));
        $this->assertSame([$this->emailOf($person)], $this->outbox->lookups);
        $this->assertContains(MatchChatAccountsOnSignInAddress::class, $this->app->make(HookListeners::class)->of(HookName::SignInAddressChanged), 'The part listens for a sign-in address gained or changed.');
    }

    public function test_an_address_nobody_confirmed_is_never_asked_about(): void
    {
        $this->finder();
        $person = $this->people->person();
        $this->accountFor($person);

        $this->signInAddressChanged($person);

        $this->assertSame([], $this->outbox->lookups);
        $this->assertSame([], $this->tiesOf($person));
    }

    public function test_a_tie_by_hand_or_by_import_is_kept_and_a_match_is_replaced_by_what_the_new_address_finds(): void
    {
        $chat = $this->finder();
        $byHand = $this->knownPerson();
        $this->accountFor($byHand);
        $handAccount = $this->tieChat($byHand, $chat);
        $imported = $this->knownPerson();
        $this->accountFor($imported);
        $importAccount = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->tie($imported, $chat, $importAccount, TiedBy::Import));
        $matched = $this->knownPerson();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->tie($matched, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), TiedBy::Match));
        $newAccount = $this->accountFor($matched);

        $this->signInAddressChanged($byHand);
        $this->signInAddressChanged($imported);
        $this->signInAddressChanged($matched);

        $this->assertSame([[$chat->recordId, $handAccount, TiedBy::Hand]], $this->tiesOf($byHand));
        $this->assertSame([[$chat->recordId, $importAccount, TiedBy::Import]], $this->tiesOf($imported));
        $this->assertSame([[$chat->recordId, $newAccount, TiedBy::Match]], $this->tiesOf($matched));
        $this->assertSame([$this->emailOf($matched)], $this->outbox->lookups, 'A tie by hand or by an import is not asked about.');
    }

    public function test_an_account_another_person_holds_is_not_tied_and_the_log_does_not_say_who(): void
    {
        $chat = $this->finder();
        $holder = $this->people->person();
        $held = $this->tieChat($holder, $chat);
        $person = $this->knownPerson();
        $this->outbox->accounts[mb_strtolower($this->emailOf($person))] = $held;

        $this->signInAddressChanged($person);

        $this->assertSame([], $this->tiesOf($person));
        $this->assertSame([[$chat->recordId, $held, TiedBy::Hand]], $this->tiesOf($holder));
        $this->assertStringNotContainsString($holder->public_id, (string) json_encode($this->log->entries()));
    }

    public function test_a_transport_that_does_not_find_accounts_is_never_asked(): void
    {
        $this->transport(['carriesChat']);
        $person = $this->knownPerson();
        $this->accountFor($person);

        $this->signInAddressChanged($person);
        $this->asJob(function (): void {
            $this->app->make(ChatAccountMatches::class)->matchSome();
        });

        $this->assertSame([], $this->outbox->lookups);
        $this->assertSame([], $this->tiesOf($person));
    }

    public function test_the_daily_run_asks_a_bounded_number_the_newest_first_and_the_next_run_goes_on_from_there(): void
    {
        $chat = $this->finder();
        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 2);
        $first = $this->knownPerson();
        $second = $this->knownPerson();
        $third = $this->knownPerson();
        $fourth = $this->knownPerson();
        $accounts = array_map($this->accountFor(...), [$first, $second, $third, $fourth]);
        $this->forgetEarlierTurns($chat);
        $this->outbox->lookups = [];

        $this->dailyRun();

        $this->assertSame([$this->emailOf($fourth), $this->emailOf($third)], $this->outbox->lookups, 'Two people, the newest first.');
        $this->assertSame([[$chat->recordId, $accounts[3], TiedBy::Match]], $this->tiesOf($fourth));
        $this->assertSame([[$chat->recordId, $accounts[2], TiedBy::Match]], $this->tiesOf($third));
        $this->assertSame([], $this->tiesOf($second));

        $this->outbox->lookups = [];
        $this->dailyRun();

        $this->assertSame([$this->emailOf($second), $this->emailOf($first)], $this->outbox->lookups, 'The next run goes on from where the last stopped.');
        $this->assertSame([[$chat->recordId, $accounts[0], TiedBy::Match]], $this->tiesOf($first));

        $fifth = $this->knownPerson();
        $this->accountFor($fifth);
        $this->untieEveryone($chat, [$first, $second, $third, $fourth]);
        $this->outbox->lookups = [];
        $this->forgetEarlierTurns($chat);
        $this->dailyRun();

        $this->assertSame([$this->emailOf($fifth), $this->emailOf($fourth)], $this->outbox->lookups, 'A turn started again begins at the newest, and people tied are not asked again.');
    }

    public function test_a_transport_that_cannot_be_asked_now_is_asked_nothing_more_and_its_person_is_asked_again_next_run(): void
    {
        $chat = $this->finder();
        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 5);
        $person = $this->knownPerson();
        $account = $this->accountFor($person);
        $this->outbox->findingUnavailable = true;

        $this->dailyRun();

        $this->assertSame([$this->emailOf($person)], $this->outbox->lookups, 'One call, then nothing more in that run.');
        $this->outbox->findingUnavailable = false;
        $this->dailyRun();
        $this->assertSame([[$chat->recordId, $account, TiedBy::Match]], $this->tiesOf($person));
    }

    public function test_a_match_asked_for_after_a_tie_by_hand_or_by_import_writes_nothing_and_answers_that_tie(): void
    {
        $chat = $this->finder();
        $accounts = $this->app->make(ChatAccounts::class);
        foreach ([TiedBy::Hand, TiedBy::Import] as $kept) {
            $person = $this->knownPerson();
            $own = 'U'.strtoupper(bin2hex(random_bytes(5)));
            $this->assertNotInstanceOf(Refusal::class, $accounts->tie($person, $chat, $own, $kept));

            $answer = $accounts->tie($person, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), TiedBy::Match);

            $this->assertInstanceOf(ChatAccount::class, $answer);
            $this->assertSame([$own, $kept], [$answer->account, $answer->tied_by]);
            $this->assertSame([[$chat->recordId, $own, $kept]], $this->tiesOf($person));
        }
    }

    public function test_the_daily_run_never_asks_about_people_tied_by_hand_or_by_import(): void
    {
        $chat = $this->finder();
        $byHand = $this->knownPerson();
        $handAccount = $this->tieChat($byHand, $chat);
        $this->accountFor($byHand);
        $imported = $this->knownPerson();
        $importAccount = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->tie($imported, $chat, $importAccount, TiedBy::Import));
        $this->accountFor($imported);
        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 5);

        $this->dailyRun();

        $this->assertNotContains($this->emailOf($byHand), $this->outbox->lookups);
        $this->assertNotContains($this->emailOf($imported), $this->outbox->lookups);
        $this->assertSame([[$chat->recordId, $handAccount, TiedBy::Hand]], $this->tiesOf($byHand));
        $this->assertSame([[$chat->recordId, $importAccount, TiedBy::Import]], $this->tiesOf($imported));
    }

    public function test_an_address_typed_and_confirmed_by_a_link_is_never_matched_by(): void
    {
        $this->finder();
        $person = $this->people->person();
        $this->assertTrue($this->app->make(PersonRecords::class)->confirmEmail($person, $this->emailOf($person)));
        $this->accountFor($person);

        $this->signInAddressChanged($person);
        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 5);
        $this->dailyRun();

        $this->assertNotContains($this->emailOf($person), $this->outbox->lookups);
        $this->assertSame([], $this->tiesOf($person));
    }

    public function test_an_address_the_import_brought_is_matched_by_and_one_known_to_two_people_ties_nobody(): void
    {
        $chat = $this->finder();
        $alone = $this->people->person();
        $shared = $this->people->person();
        $sharing = $this->people->person();
        $this->app->make(PersonRecords::class)->changeDetails($sharing, $this->emailChange($this->emailOf($shared)));
        $this->app->instance(ContactDetailsCharge::class, new ChargedPeople([$alone->id, $shared->id, $sharing->id]));
        $aloneAccount = $this->accountFor($alone);
        $this->accountFor($shared);
        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 10);

        $this->dailyRun();

        $this->assertSame([[$chat->recordId, $aloneAccount, TiedBy::Match]], $this->tiesOf($alone));
        $this->assertSame([], $this->tiesOf($shared), 'Two people are known by the address and neither signs in with it.');
        $this->assertSame([], $this->tiesOf($sharing));
    }

    public function test_the_person_who_signs_in_with_an_address_takes_the_match_another_got_by_it_and_nobody_else_does(): void
    {
        $chat = $this->finder();
        $child = $this->people->person();
        $parent = $this->people->person();
        $this->app->instance(ContactDetailsCharge::class, new ChargedPeople([$child->id]));
        $account = $this->accountFor($child);
        $this->signInAddressChanged($child);
        $this->assertSame([[$chat->recordId, $account, TiedBy::Match]], $this->tiesOf($child));

        $this->assertSame(SignInAddressOutcome::Changed, $this->app->make(SignInAddresses::class)->changeOwn($parent, $this->emailOf($child)));
        $this->signInAddressChanged($child);
        $this->assertSame([[$chat->recordId, $account, TiedBy::Match]], $this->tiesOf($child), 'Asked again, the one who does not sign in with it gains nothing.');
        $this->signInAddressChanged($parent);

        $this->assertSame([[$chat->recordId, $account, TiedBy::Match]], $this->tiesOf($parent));
        $this->assertSame([], $this->tiesOf($child));
    }

    public function test_an_account_untied_by_hand_is_not_tied_again_by_a_run_or_a_new_sign_in_address_until_tied_by_hand(): void
    {
        $chat = $this->finder();
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountTie]);
        $person = $this->knownPerson();
        $this->permissions->reach($admin->publicId(), $person->public_id);
        $account = $this->accountFor($person);
        $this->signInAddressChanged($person);
        $path = '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value;
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204);

        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 5);
        $this->dailyRun();
        $this->signInAddressChanged($person);

        $this->assertSame([], $this->tiesOf($person));
        $this->callOperation('PUT', $path, ['account' => $account], $as)->assertStatus(200);
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204);
        $this->callOperation('PUT', $path, ['account' => $account], $as)->assertStatus(200);
        $this->app->make(ChatAccountService::class)->untieMatch($person, (int) $chat->recordId);
        $this->assertSame([[$chat->recordId, $account, TiedBy::Hand]], $this->tiesOf($person), 'A tie by hand is no match to untie.');
        $this->assertSame(0, (new UntiedChatAccount)->newQuery()->where('person_id', $person->id)->count(), 'A tie by hand clears the mark.');
    }

    public function test_an_undone_change_of_sign_in_address_unties_the_match_its_address_found(): void
    {
        $chat = $this->finder();
        $person = $this->knownPerson();
        $addresses = $this->app->make(SignInAddresses::class);
        $moved = 'moved-'.bin2hex(random_bytes(4)).'@example.org';
        $this->assertSame(SignInAddressOutcome::Changed, $addresses->changeOwn($person, $moved));
        $this->outbox->accounts[mb_strtolower($moved)] = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->signInAddressChanged($person);
        $this->assertCount(1, $this->tiesOf($person));
        $change = (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();

        $this->assertInstanceOf(SignInAddressOutcome::class, $addresses->undoOwn($person, $change));
        $undo = (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();
        $this->signInAddressChanged($person, $undo);

        $this->assertSame([], $this->tiesOf($person), 'The restored address finds nothing, and the match of the undone one is gone.');
    }

    public function test_a_transport_that_cannot_be_asked_when_the_address_changes_fails_the_job_and_the_retry_ties(): void
    {
        $chat = $this->finder();
        $person = $this->knownPerson();
        $account = $this->accountFor($person);
        $this->outbox->findingUnavailable = true;

        try {
            $this->signInAddressChanged($person);
            $this->fail('The job fails, so it is tried again.');
        } catch (\RuntimeException) {
        }
        $this->outbox->findingUnavailable = false;
        $this->signInAddressChanged($person);
        $this->signInAddressChanged($person);

        $this->assertSame([[$chat->recordId, $account, TiedBy::Match]], $this->tiesOf($person));
    }

    public function test_an_address_more_than_one_account_has_ties_nothing(): void
    {
        $this->finder();
        $person = $this->knownPerson();
        $this->outbox->accounts[mb_strtolower($this->emailOf($person))] = ['U'.strtoupper(bin2hex(random_bytes(5))), 'U'.strtoupper(bin2hex(random_bytes(5)))];

        $this->signInAddressChanged($person);

        $this->assertSame([$this->emailOf($person)], $this->outbox->lookups);
        $this->assertSame([], $this->tiesOf($person));
    }

    public function test_the_daily_run_is_on_the_schedule(): void
    {
        $names = array_map(static fn (Event $event): ?string => $event->description, $this->app->make(Schedule::class)->events());

        $this->assertContains(MatchChatAccounts::key(), $names);
    }

    /**
     * A change of details that gives a person's messages another email address.
     *
     * @param  string  $email  The address.
     */
    private function emailChange(string $email): DetailsChange
    {
        return new DetailsChange(changesEmail: true, email: $email);
    }

    /**
     * Forget where a run stopped at the transport, so the turn starts from the newest, as after a turn
     * that read everyone.
     *
     * @param  InstalledProvider  $chat  The transport.
     */
    private function forgetEarlierTurns(InstalledProvider $chat): void
    {
        $this->app->make(Repository::class)->forget('notifications.chatAccountMatches.before.'.$chat->recordId);
    }

    /**
     * Untie people's matches at a transport, as the system does, leaving no mark of an untie by hand.
     *
     * @param  InstalledProvider  $chat  The transport.
     * @param  list<Person>  $people  The people.
     */
    private function untieEveryone(InstalledProvider $chat, array $people): void
    {
        foreach ($people as $person) {
            $this->app->make(ChatAccountService::class)->untieMatch($person, (int) $chat->recordId);
        }
    }

    /**
     * A chat transport of the test's own that finds accounts by email address, in use.
     */
    private function finder(): InstalledProvider
    {
        return $this->transport(['carriesChat', 'findsAccountByEmail']);
    }

    /**
     * Give the person an account at every transport, found by the email address their messages go to.
     *
     * @param  Person  $person  The person.
     * @return string The account.
     */
    private function accountFor(Person $person): string
    {
        $account = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->outbox->accounts[mb_strtolower($this->emailOf($person))] = $account;

        return $account;
    }

    /**
     * Run the part's listener for a changed sign-in address of the person's.
     *
     * @param  Person  $person  The person.
     * @param  ?SignInAddressChange  $change  The change the hook names; none when null.
     */
    private function signInAddressChanged(Person $person, ?SignInAddressChange $change = null): void
    {
        $hook = $this->hook(HookName::SignInAddressChanged, ['personId' => $person->public_id, 'signInAddressChangeId' => $change?->public_id]);
        $this->asJob(function () use ($hook): void {
            $this->app->make(MatchChatAccountsOnSignInAddress::class)->handle($hook);
        });
    }

    /**
     * Run the daily job, as the scheduler does.
     */
    private function dailyRun(): void
    {
        $this->app->call([new MatchChatAccounts, 'handle']);
    }

    /**
     * The person's chat accounts: the transport's row key, the account and how it was tied.
     *
     * @param  Person  $person  The person.
     * @return list<array{0: int, 1: string, 2: TiedBy}>
     */
    private function tiesOf(Person $person): array
    {
        return array_map(static fn (ChatAccount $tie): array => [$tie->provider_id, $tie->account, $tie->tied_by], $this->app->make(ChatAccounts::class)->of($person));
    }
}
