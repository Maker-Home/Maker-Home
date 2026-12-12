<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\LinkedBy;
use App\Enums\People\SignInAddressResult;
use App\Jobs\Notifications\MatchChatAccounts;
use App\Listeners\Notifications\MatchChatAccountsOnSignInAddress;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\UnlinkedChatAccount;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Services\Notifications\ChatAccountMatches;
use App\Services\Notifications\ChatAccountService;
use App\Support\ActedBy;
use App\Support\Hooks\HookListeners;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Notifications\ChatAccountLink;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Refusal;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MovingClock;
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

        $this->assertSame([[$chat->recordId, $account, LinkedBy::Match]], $this->tiesOf($person));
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
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->link($imported, $chat, $importAccount, LinkedBy::Import));
        $matched = $this->knownPerson();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->link($matched, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), LinkedBy::Match));
        $newAccount = $this->accountFor($matched);

        $this->signInAddressChanged($byHand);
        $this->signInAddressChanged($imported);
        $this->signInAddressChanged($matched);

        $this->assertSame([[$chat->recordId, $handAccount, LinkedBy::Hand]], $this->tiesOf($byHand));
        $this->assertSame([[$chat->recordId, $importAccount, LinkedBy::Import]], $this->tiesOf($imported));
        $this->assertSame([[$chat->recordId, $newAccount, LinkedBy::Match]], $this->tiesOf($matched));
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
        $this->assertSame([[$chat->recordId, $held, LinkedBy::Hand]], $this->tiesOf($holder));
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
        $this->assertSame([[$chat->recordId, $accounts[3], LinkedBy::Match]], $this->tiesOf($fourth));
        $this->assertSame([[$chat->recordId, $accounts[2], LinkedBy::Match]], $this->tiesOf($third));
        $this->assertSame([], $this->tiesOf($second));

        $this->outbox->lookups = [];
        $this->dailyRun();

        $this->assertSame([$this->emailOf($second), $this->emailOf($first)], $this->outbox->lookups, 'The next run goes on from where the last stopped.');
        $this->assertSame([[$chat->recordId, $accounts[0], LinkedBy::Match]], $this->tiesOf($first));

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
        $this->assertSame([[$chat->recordId, $account, LinkedBy::Match]], $this->tiesOf($person));
    }

    public function test_a_match_asked_for_after_a_tie_by_hand_or_by_import_writes_nothing_and_answers_that_tie(): void
    {
        $chat = $this->finder();
        $accounts = $this->app->make(ChatAccounts::class);
        foreach ([LinkedBy::Hand, LinkedBy::Import] as $kept) {
            $person = $this->knownPerson();
            $own = 'U'.strtoupper(bin2hex(random_bytes(5)));
            $this->assertNotInstanceOf(Refusal::class, $accounts->link($person, $chat, $own, $kept));

            $answer = $accounts->link($person, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), LinkedBy::Match);

            $this->assertInstanceOf(ChatAccountLink::class, $answer);
            $this->assertSame([$own, $kept], [$answer->chatAccount->account, $answer->chatAccount->linked_by]);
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
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->link($imported, $chat, $importAccount, LinkedBy::Import));
        $this->accountFor($imported);
        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 5);

        $this->dailyRun();

        $this->assertNotContains($this->emailOf($byHand), $this->outbox->lookups);
        $this->assertNotContains($this->emailOf($imported), $this->outbox->lookups);
        $this->assertSame([[$chat->recordId, $handAccount, LinkedBy::Hand]], $this->tiesOf($byHand));
        $this->assertSame([[$chat->recordId, $importAccount, LinkedBy::Import]], $this->tiesOf($imported));
    }

    public function test_an_address_typed_and_confirmed_by_a_link_is_never_matched_by(): void
    {
        $this->finder();
        $person = $this->people->person();
        $this->assertTrue($this->app->make(PersonRepository::class)->confirmEmail($person, $this->emailOf($person)));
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
        $this->app->make(PersonRepository::class)->updateDetails($sharing, $this->emailChange($this->emailOf($shared)));
        $this->swap(ContactDetailsOwnership::class, new ChargedPeople([$alone->id, $shared->id, $sharing->id]));
        $aloneAccount = $this->accountFor($alone);
        $this->accountFor($shared);
        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 10);
        $this->forgetEarlierTurns($chat);
        $this->outbox->lookups = [];

        $this->dailyRun();

        $this->assertSame([[$chat->recordId, $aloneAccount, LinkedBy::Match]], $this->tiesOf($alone));
        $this->assertSame([], $this->tiesOf($shared), 'Two people are known by the address and neither signs in with it.');
        $this->assertSame([], $this->tiesOf($sharing));
        $this->assertContains($this->emailOf($alone), $this->outbox->lookups);
        $this->assertNotContains($this->emailOf($shared), $this->outbox->lookups, 'No call is made for an address two people share.');
    }

    public function test_the_person_who_signs_in_with_an_address_takes_the_match_another_got_by_it_and_nobody_else_does(): void
    {
        $chat = $this->finder();
        $child = $this->people->person();
        $parent = $this->people->person();
        $this->swap(ContactDetailsOwnership::class, new ChargedPeople([$child->id]));
        $account = $this->accountFor($child);
        $this->signInAddressChanged($child);
        $this->assertSame([[$chat->recordId, $account, LinkedBy::Match]], $this->tiesOf($child));

        $this->assertSame(SignInAddressResult::Changed, $this->app->make(SignInAddressRepository::class)->changeOwnAddress($parent, $this->emailOf($child)));
        $this->outbox->lookups = [];
        $this->signInAddressChanged($child);
        $this->assertSame([], $this->tiesOf($child), 'Asked again, the one who does not sign in with it loses the match the address found.');
        $this->assertSame([], $this->outbox->lookups, 'No call is made for a person the account could not be tied to.');
        $this->signInAddressChanged($parent);

        $this->assertSame([[$chat->recordId, $account, LinkedBy::Match]], $this->tiesOf($parent));
        $this->assertSame([], $this->tiesOf($child));
    }

    public function test_an_account_untied_by_hand_is_not_tied_again_by_a_run_or_a_new_sign_in_address_until_tied_by_hand(): void
    {
        $chat = $this->finder();
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        $person = $this->knownPerson();
        $this->permissions->authorize($admin->publicId(), $person->public_id);
        $account = $this->accountFor($person);
        $this->signInAddressChanged($person);
        $path = '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value;
        $tie = '/api/v1/people/'.$person->public_id.'/chatAccounts';
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204);

        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 5);
        $this->dailyRun();
        $this->signInAddressChanged($person);

        $this->assertSame([], $this->tiesOf($person));
        $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => $account], $as)->assertStatus(200);
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204);
        $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => $account], $as)->assertStatus(200);
        $this->app->make(ChatAccountService::class)->untieMatch($person, (int) $chat->recordId);
        $this->assertSame([[$chat->recordId, $account, LinkedBy::Hand]], $this->tiesOf($person), 'A tie by hand is no match to untie.');
        $this->assertSame(0, (new UnlinkedChatAccount)->newQuery()->where('person_id', $person->id)->count(), 'A tie by hand clears the mark.');
    }

    public function test_an_undone_change_of_sign_in_address_unties_the_match_its_address_found(): void
    {
        $chat = $this->finder();
        $person = $this->knownPerson();
        $addresses = $this->app->make(SignInAddressRepository::class);
        $moved = 'moved-'.bin2hex(random_bytes(4)).'@example.org';
        $this->assertSame(SignInAddressResult::Changed, $addresses->changeOwnAddress($person, $moved));
        $this->outbox->accounts[mb_strtolower($moved)] = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->signInAddressChanged($person);
        $this->assertCount(1, $this->tiesOf($person));
        $change = (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();

        $this->assertInstanceOf(SignInAddressResult::class, $addresses->undoOwnChange($person, $change));
        $undo = (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();
        $this->signInAddressChanged($person, $undo);

        $this->assertSame([], $this->tiesOf($person), 'The restored address finds nothing, and the match of the undone one is gone.');
    }

    public function test_a_transport_that_cannot_be_asked_fails_the_job_only_for_a_match_the_new_address_may_replace_and_the_retry_replaces_it(): void
    {
        $chat = $this->finder();
        $person = $this->knownPerson();
        $first = $this->accountFor($person);
        $this->signInAddressChanged($person);
        $moved = 'moved-'.bin2hex(random_bytes(4)).'@example.org';
        $this->assertSame(SignInAddressResult::Changed, $this->app->make(SignInAddressRepository::class)->changeOwnAddress($person, $moved));
        $second = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->outbox->accounts[mb_strtolower($moved)] = $second;
        $newcomer = $this->knownPerson();
        $this->accountFor($newcomer);
        $this->outbox->findingUnavailable = true;

        $this->assertTrue($this->jobFails($person), 'The job fails where the person holds a match the new address may replace.');
        $this->assertSame([[$chat->recordId, $first, LinkedBy::Match]], $this->tiesOf($person));
        $this->assertFalse($this->jobFails($newcomer), 'A person with no account there is left to the run.');
        $this->assertContains('The person holds no account at the chat transport, so the run asks about them later', array_column($this->log->entries(), 'message'));

        $this->outbox->findingUnavailable = false;
        $this->assertFalse($this->jobFails($person));

        $this->assertSame([[$chat->recordId, $second, LinkedBy::Match]], $this->tiesOf($person));
    }

    public function test_an_address_put_right_for_the_person_unties_the_match_the_old_address_found_when_the_new_one_finds_none(): void
    {
        $chat = $this->finder();
        $person = $this->knownPerson();
        $this->accountFor($person);
        $this->signInAddressChanged($person);
        $this->assertCount(1, $this->tiesOf($person));
        $addresses = $this->app->make(SignInAddressRepository::class);
        $right = 'right-'.bin2hex(random_bytes(4)).'@example.org';
        $check = $addresses->recordIdCheck($person, 'Passport', ActedBy::person($this->people->person()), $right, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);
        $this->assertSame(SignInAddressResult::Changed, $addresses->changeAddressForAnother($person, $right, $check));
        $change = (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();
        $this->outbox->findingUnavailable = true;

        $this->assertFalse($this->jobFails($person, $change), 'The old address\'s match is gone before any transport is asked.');

        $this->assertSame([], $this->tiesOf($person));
        $this->outbox->findingUnavailable = false;
        $this->signInAddressChanged($person, $change);
        $this->assertSame([], $this->tiesOf($person), 'The address put right finds no account, and none is tied.');
    }

    public function test_a_changed_address_that_finds_no_account_unties_the_match_the_one_before_found(): void
    {
        $chat = $this->finder();
        $person = $this->knownPerson();
        $this->accountFor($person);
        $this->signInAddressChanged($person);
        $this->assertCount(1, $this->tiesOf($person));
        $this->assertSame(SignInAddressResult::Changed, $this->app->make(SignInAddressRepository::class)->changeOwnAddress($person, 'none-'.bin2hex(random_bytes(4)).'@example.org'));

        $this->signInAddressChanged($person);

        $this->assertSame([], $this->tiesOf($person));
        $this->assertSame(0, (new UnlinkedChatAccount)->newQuery()->where('person_id', $person->id)->where('plugin_id', $chat->recordId)->count(), 'Nothing is recorded as untied by hand.');
    }

    public function test_the_runs_share_their_calls_between_two_transports_by_taking_turns_at_the_head(): void
    {
        $first = $this->finder();
        $second = $this->finder();
        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 1);
        $people = [$this->knownPerson(), $this->knownPerson(), $this->knownPerson()];
        foreach ($people as $person) {
            $this->accountFor($person);
        }
        $this->forgetEarlierTurns($first);
        $this->forgetEarlierTurns($second);

        $this->dailyRun();
        $this->dailyRun();

        $tiedAt = [];
        foreach ($people as $person) {
            foreach ($this->tiesOf($person) as [$recordId]) {
                $tiedAt[$recordId] = true;
            }
        }
        $this->assertArrayHasKey((int) $first->recordId, $tiedAt, 'Each transport led a run.');
        $this->assertArrayHasKey((int) $second->recordId, $tiedAt, 'Each transport led a run.');
        $this->assertCount(2, $this->outbox->lookups, 'One call a run, the setting\'s number.');
    }

    public function test_a_run_asks_nobody_while_another_holds_the_run_s_lock_and_the_next_asks_once_it_is_let_go(): void
    {
        $chat = $this->finder();
        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 5);
        $person = $this->knownPerson();
        $account = $this->accountFor($person);
        $this->forgetEarlierTurns($chat);
        config(['database.connections.anotherRun' => config('database.connections.'.config('database.default'))]);
        $another = DB::connection('anotherRun');
        $another->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [ChatAccountMatches::RUN_LOCK]);

        $this->dailyRun();

        $this->assertSame([], $this->outbox->lookups, 'A second run at once asks nobody.');
        $another->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [ChatAccountMatches::RUN_LOCK]);
        $another->disconnect();
        $this->dailyRun();
        $this->dailyRun();
        $this->assertSame([[$chat->recordId, $account, LinkedBy::Match]], $this->tiesOf($person), 'A run lets its lock go when it ends.');
    }

    public function test_a_run_stops_calling_once_its_time_is_up_and_the_next_run_goes_on(): void
    {
        $chat = $this->finder();
        $this->settings->set(ChatAccountMatches::PER_RUN_SETTING, 5);
        // The lookup below takes the run's whole time, which must stay inside a plugin call's own limit, or
        // the guard refuses it as timed out and the person is not asked.
        $this->settings->set(IntegrationSettings::CALL_SECONDS, ChatAccountMatches::MOST_RUN_SECONDS + 1);
        $people = [$this->knownPerson(), $this->knownPerson(), $this->knownPerson()];
        foreach ($people as $person) {
            $this->accountFor($person);
        }
        $this->forgetEarlierTurns($chat);
        $this->outbox->lookups = [];
        $clock = new MovingClock(new \DateTimeImmutable);
        $this->swap(ClockInterface::class, $clock);
        $this->outbox->onLookup = static function () use ($clock): void {
            $clock->advance(ChatAccountMatches::MOST_RUN_SECONDS);
        };

        $this->dailyRun();

        $this->assertCount(1, $this->outbox->lookups, 'A lookup that takes the run\'s whole time ends the run.');
        $this->dailyRun();
        $this->assertCount(2, $this->outbox->lookups);
        $this->assertNotSame($this->outbox->lookups[0], $this->outbox->lookups[1], 'The next run goes on from where the last stopped.');
    }

    public function test_the_number_a_run_asks_about_has_a_ceiling_under_the_chat_service_s_rate(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        $this->assertNull($checks->problem(ChatAccountMatches::PER_RUN_SETTING, ChatAccountMatches::MOST_PER_RUN));
        $this->assertNotNull($checks->problem(ChatAccountMatches::PER_RUN_SETTING, ChatAccountMatches::MOST_PER_RUN + 1));
        $this->assertNotNull($checks->problem(ChatAccountMatches::PER_RUN_SETTING, 0));
        $this->assertLessThan(50, ChatAccountMatches::MOST_PER_RUN, 'Under the fifty lookups a minute the chat service documents.');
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
    private function emailChange(string $email): UpdateDetailsRequest
    {
        return new UpdateDetailsRequest(changesEmail: true, email: $email);
    }

    /**
     * Forget where a run stopped at the transport, so the turn starts from the newest, as after a turn
     * that read everyone.
     *
     * @param  InstalledPlugin  $chat  The transport.
     */
    private function forgetEarlierTurns(InstalledPlugin $chat): void
    {
        $this->app->make(Repository::class)->forget('notifications.chatAccountMatches.before.'.$chat->recordId);
        $this->app->make(Repository::class)->forget('notifications.chatAccountMatches.ledBy');
    }

    /**
     * Untie people's matches at a transport, as the system does, leaving no mark of an untie by hand.
     *
     * @param  InstalledPlugin  $chat  The transport.
     * @param  list<Person>  $people  The people.
     */
    private function untieEveryone(InstalledPlugin $chat, array $people): void
    {
        foreach ($people as $person) {
            $this->app->make(ChatAccountService::class)->untieMatch($person, (int) $chat->recordId);
        }
    }

    /**
     * A chat transport of the test's own that finds accounts by email address, in use.
     */
    private function finder(): InstalledPlugin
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
     * Run the part's listener for a changed sign-in address of the person's, and say whether its job failed
     * so it is tried again.
     *
     * @param  Person  $person  The person.
     * @param  ?SignInAddressChange  $change  The change the hook names; none when null.
     */
    private function jobFails(Person $person, ?SignInAddressChange $change = null): bool
    {
        try {
            $this->signInAddressChanged($person, $change);
        } catch (\RuntimeException $failed) {
            if (str_starts_with($failed::class, 'PHPUnit\\')) {
                throw $failed;
            }

            return true;
        }

        return false;
    }

    /**
     * Run the job, as the scheduler does.
     */
    private function dailyRun(): void
    {
        $this->app->call([new MatchChatAccounts, 'handle']);
    }

    /**
     * The person's chat accounts: the transport's row key, the account and how it was tied.
     *
     * @param  Person  $person  The person.
     * @return list<array{0: int, 1: string, 2: LinkedBy}>
     */
    private function tiesOf(Person $person): array
    {
        return array_map(static fn (ChatAccount $tie): array => [$tie->plugin_id, $tie->account, $tie->linked_by], $this->app->make(ChatAccounts::class)->getAccounts($person));
    }
}
