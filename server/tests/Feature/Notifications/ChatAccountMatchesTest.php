<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\TiedBy;
use App\Jobs\Notifications\MatchChatAccounts;
use App\Listeners\Notifications\MatchChatAccountsOnSignInAddress;
use App\Models\Notifications\ChatAccount;
use App\Models\People\Person;
use App\Services\Notifications\ChatAccountMatches;
use App\Support\Hooks\HookListeners;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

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
        $accounts = array_map($this->accountFor(...), [$first, $second, $third]);

        $this->dailyRun();

        $this->assertSame([$this->emailOf($third), $this->emailOf($second)], $this->outbox->lookups, 'Two people, the newest first.');
        $this->assertSame([[$chat->recordId, $accounts[2], TiedBy::Match]], $this->tiesOf($third));
        $this->assertSame([[$chat->recordId, $accounts[1], TiedBy::Match]], $this->tiesOf($second));
        $this->assertSame([], $this->tiesOf($first));

        $this->dailyRun();

        $this->assertCount(4, $this->outbox->lookups, 'The next run asks two more.');
        $this->assertSame($this->emailOf($first), $this->outbox->lookups[2], 'It goes on from where the last stopped.');
        $this->assertSame([[$chat->recordId, $accounts[0], TiedBy::Match]], $this->tiesOf($first));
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

    public function test_the_daily_run_is_on_the_schedule(): void
    {
        $names = array_map(static fn (Event $event): ?string => $event->description, $this->app->make(Schedule::class)->events());

        $this->assertContains(MatchChatAccounts::key(), $names);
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
     */
    private function signInAddressChanged(Person $person): void
    {
        $hook = $this->hook(HookName::SignInAddressChanged, ['personId' => $person->public_id]);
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
