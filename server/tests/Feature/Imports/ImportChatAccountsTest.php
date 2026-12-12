<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\LinkedBy;
use App\Models\Imports\ImportLink;
use App\Models\Notifications\ChatAccount;
use App\Models\People\Person;
use App\Services\Imports\HandLinks;
use App\Services\Imports\ImportComparison;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\ChatAccountService;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\UndoneLinks;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;

/**
 * The id of a person's chat account that a source keeps is tied to the person by the import, through the
 * notifications part, as a tie made by an import (docs/design.md SLK-2, MIG-2, D193), at the chat
 * transport the setting names for the source, or, where it names none, at the one chat transport in use
 * that carries chat; with two in use and none named, nothing is tied and the comparison says so. A chat
 * account belongs to one person: an id another person
 * here holds, or one in place of an account tied here by hand, is listed with the record and nothing is
 * tied.
 */
final class ImportChatAccountsTest extends ImportsTestCase
{
    public function test_a_record_with_a_chat_account_ties_the_person_to_it_as_a_tie_made_by_an_import(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source);
        $account = self::account();
        $this->held->hold($source->name(), self::personRecord('s1', 'Sage Sample', [ImportFields::CHAT_ACCOUNT => $account]));

        $run = $this->importFrom($source);
        $this->assertNull($run->failure);

        $tied = $this->tiedTo($this->person($source, 's1'));
        $this->assertNotNull($tied);
        $this->assertSame([$chat->recordId, $account, LinkedBy::Import], [$tied->plugin_id, $tied->account, $tied->linked_by]);
        $this->assertContains(['chat accounts', 1, 1], $this->comparison($run));

        $again = $this->importFrom($source);

        $this->assertSame([0, 0, 1], [$again->madeCount, $again->changedCount, $again->unchangedCount], 'A second run ties nothing again.');
    }

    public function test_an_account_an_admin_untied_after_the_import_tied_it_is_not_tied_again_and_another_one_is(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source);
        $account = self::account();
        $this->held->hold($source->name(), self::personRecord('u1', 'Umber Sample', [ImportFields::CHAT_ACCOUNT => $account]));
        $this->importFrom($source);
        $person = $this->person($source, 'u1');
        $this->actors->actingAs(FakeActorContext::person(), fn (): bool => DB::transaction(fn (): bool => $this->app->make(ChatAccounts::class)->unlink($person, $chat)));

        $again = $this->importFrom($source);

        $this->assertNull($this->tiedTo($person), 'An account untied by hand is not tied again from the same record.');
        $this->assertEquals([new UnplacedEntry('people', 'u1', 'Its chat account was unlinked from this person here manually, so it is not linked again; another account the source names would be.')], $this->unplacedOf($again));
        $this->held->clear($source->name());
        $other = self::account();
        $this->held->hold($source->name(), self::personRecord('u1', 'Umber Sample', [ImportFields::CHAT_ACCOUNT => $other]));

        $this->importFrom($source);

        $this->assertSame($other, $this->tiedTo($person)?->account, 'Another account the source names is tied.');
    }

    public function test_a_person_who_signs_in_here_matched_by_a_record_naming_a_chat_account_is_not_tied(): void
    {
        $source = $this->source();
        $this->chatTransport($source);
        $person = $this->signsInHere();
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value;
        $this->held->hold($source->name(), self::personRecord('w1', 'Wren Sample', [ImportFields::EMAIL => $email, ImportFields::CHAT_ACCOUNT => self::account()]));

        $run = $this->importFrom($source);

        $this->assertSame($person->id, $this->person($source, 'w1')->id, 'Matched and linked.');
        $this->assertNull($this->tiedTo($person), 'A person who signs in here is in charge of their own chat account.');
        $this->assertSame(1, $run->refusedCount);
    }

    public function test_an_account_another_person_holds_is_listed_with_the_record_and_nothing_is_tied(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source);
        $account = self::account();
        $holder = $this->people->person();
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->link($holder, $chat, $account, LinkedBy::Hand)));
        $this->held->hold($source->name(), self::personRecord('s2', 'Sorrel Sample', [ImportFields::CHAT_ACCOUNT => $account]));

        $run = $this->importFrom($source);

        $this->assertSame(1, $run->madeCount, 'The person is still placed.');
        $this->assertNull($this->tiedTo($this->person($source, 's2')));
        $this->assertSame($holder->id, $this->stored(ChatAccount::class)->where('plugin_id', $chat->recordId)->where('account', $account)->sole()->person_id);
        $this->assertEquals([new UnplacedEntry('people', 's2', 'Its chat account is linked to another person here, so it is not linked to this one.')], $this->unplacedOf($run));
        $this->assertSame(0, $run->unplacedCount);
        $this->assertContains(['chat accounts', 1, 0], $this->comparison($run));
    }

    public function test_an_account_tied_here_by_hand_is_kept_and_one_the_import_tied_follows_the_source(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source);
        $first = self::account();
        $this->held->hold($source->name(), self::personRecord('s3', 'Savory Sample', [ImportFields::CHAT_ACCOUNT => $first]), self::personRecord('s4', 'Senna Sample'));
        $this->importFrom($source);
        $byHand = self::account();
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->link($this->person($source, 's4'), $chat, $byHand, LinkedBy::Hand)));
        $moved = self::account();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('s3', 'Savory Sample', [ImportFields::CHAT_ACCOUNT => $moved]), self::personRecord('s4', 'Senna Sample', [ImportFields::CHAT_ACCOUNT => self::account()]));

        $run = $this->importFrom($source);

        $this->assertSame($moved, $this->tiedTo($this->person($source, 's3'))?->account, 'The import\'s own tie follows the source.');
        $this->assertSame($byHand, $this->tiedTo($this->person($source, 's4'))?->account, 'A tie made by hand is kept.');
        $this->assertEquals([new UnplacedEntry('people', 's4', 'Its chat account differs from the one linked to this person here, which is kept.')], $this->unplacedOf($run));
    }

    public function test_an_account_found_by_a_match_gives_way_to_the_one_the_import_brings(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source);
        $this->held->hold($source->name(), self::personRecord('s5', 'Sorrel Sample'));
        $this->importFrom($source);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->link($this->person($source, 's5'), $chat, self::account(), LinkedBy::Match)));
        $brought = self::account();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('s5', 'Sorrel Sample', [ImportFields::CHAT_ACCOUNT => $brought]));

        $run = $this->importFrom($source);

        $tied = $this->tiedTo($this->person($source, 's5'));
        $this->assertSame([$brought, LinkedBy::Import], [$tied?->account, $tied?->linked_by], 'The import ties over a match.');
        $this->assertSame([], $this->unplacedOf($run));
    }

    public function test_an_account_another_person_holds_by_a_match_is_taken_and_the_run_lists_it_for_an_admin_to_look_at(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source);
        $account = self::account();
        $holder = $this->people->person();
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->link($holder, $chat, $account, LinkedBy::Match)));
        $this->held->hold($source->name(), self::personRecord('t1', 'Tansy Sample', [ImportFields::CHAT_ACCOUNT => $account]));

        $run = $this->importFrom($source);

        $this->assertSame([$account, LinkedBy::Import], [$this->tiedTo($this->person($source, 't1'))?->account, $this->tiedTo($this->person($source, 't1'))?->linked_by]);
        $this->assertNull($this->tiedTo($holder));
        $this->assertEquals([new UnplacedEntry('people', 't1', 'Its chat account was linked to another person here by a match, and is now linked to this one: look at whether the source holds the right account for this record.')], $this->unplacedOf($run));
        $this->assertContains(['chat accounts', 1, 1], $this->comparison($run));
    }

    public function test_an_account_the_person_holds_by_a_match_becomes_the_import_s_so_a_sign_in_holder_s_match_cannot_take_it(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source);
        $this->held->hold($source->name(), self::personRecord('t2', 'Teasel Sample'));
        $this->importFrom($source);
        $person = $this->person($source, 't2');
        $account = self::account();
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->link($person, $chat, $account, LinkedBy::Match)));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('t2', 'Teasel Sample', [ImportFields::CHAT_ACCOUNT => $account]));

        $run = $this->importFrom($source);

        $this->assertSame([$account, LinkedBy::Import], [$this->tiedTo($person)?->account, $this->tiedTo($person)?->linked_by], 'The tie is the import\'s now.');
        $this->assertSame([], $this->unplacedOf($run));
        $signsIn = $this->signsInHere();
        $refused = DB::transaction(fn (): mixed => $this->app->make(ChatAccountService::class)->tieMatch($signsIn, $chat, $account, true));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::ChatAccountTaken, $refused->code);
        $this->assertSame($person->id, $this->tiedTo($person)?->person_id);
    }

    public function test_a_match_found_by_the_address_the_import_brought_is_untied_when_the_import_brings_another_address(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source);
        $first = 'first-'.bin2hex(random_bytes(4)).'@example.org';
        $this->held->hold($source->name(), self::personRecord('t3', 'Thyme Sample', [ImportFields::EMAIL => $first]));
        $this->importFrom($source);
        $person = $this->person($source, 't3');
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->link($person, $chat, self::account(), LinkedBy::Match)));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('t3', 'Thyme Sample', [ImportFields::EMAIL => 'second-'.bin2hex(random_bytes(4)).'@example.org']));

        $this->importFrom($source);

        $this->assertNull($this->tiedTo($person), 'The match the old address found is gone, so the run asks by the new one.');
    }

    public function test_an_undone_link_unties_the_account_its_record_tied_and_the_right_person_is_tied_once_linked_again(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source);
        $account = self::account();
        $this->held->hold($source->name(), self::personRecord('v1', 'Vetch Sample', [ImportFields::CHAT_ACCOUNT => $account]));
        $this->importFrom($source);
        $wrong = $this->person($source, 'v1');
        $right = $this->people->person();
        $links = $this->app->make(HandLinks::class);

        $this->assertInstanceOf(UndoneLinks::class, $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $links->unlinkPerson($source, $wrong))));

        $this->assertNull($this->tiedTo($wrong), 'The account the undone record tied is untied from the wrong person.');
        $this->assertFalse($this->app->make(ChatAccounts::class)->wasUnlinkedManually($wrong, (int) $chat->recordId, $account), 'Nothing is kept as untied by hand.');
        $this->assertInstanceOf(ImportLink::class, $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $links->linkPerson($source, 'v1', $right))));
        $run = $this->importFrom($source);

        $tied = $this->tiedTo($right);
        $this->assertSame([$account, LinkedBy::Import], [$tied?->account, $tied?->linked_by], 'The right person is tied.');
        $this->assertSame([], $this->unplacedOf($run), 'And nothing differs.');
        $this->assertContains(['chat accounts', 1, 1], $this->comparison($run));
    }

    public function test_an_undone_link_leaves_an_account_tied_by_hand_since(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source);
        $account = self::account();
        $this->held->hold($source->name(), self::personRecord('v2', 'Violet Sample', [ImportFields::CHAT_ACCOUNT => $account]));
        $this->importFrom($source);
        $person = $this->person($source, 'v2');
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->link($person, $chat, $account, LinkedBy::Hand)));
        $links = $this->app->make(HandLinks::class);

        $this->assertInstanceOf(UndoneLinks::class, $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $links->unlinkPerson($source, $person))));

        $this->assertSame([$account, LinkedBy::Hand], [$this->tiedTo($person)?->account, $this->tiedTo($person)?->linked_by], 'A tie made by hand is the person\'s own.');
    }

    public function test_with_no_transport_named_the_one_chat_transport_in_use_is_taken(): void
    {
        $source = $this->source();
        $chat = $this->chatTransport($source, named: false);
        $account = self::account();
        $this->held->hold($source->name(), self::personRecord('s5', 'Sumac Sample', [ImportFields::CHAT_ACCOUNT => $account]));

        $run = $this->importFrom($source);

        $tied = $this->tiedTo($this->person($source, 's5'));
        $this->assertNotNull($tied);
        $this->assertSame([$chat->recordId, $account], [$tied->plugin_id, $tied->account]);
        $this->assertContains(['chat accounts', 1, 1], $this->comparison($run));
        $this->assertSame([], array_values(array_filter($this->comparison($run), static fn (array $line): bool => $line[0] === ImportComparison::CHAT_TRANSPORTS_UNNAMED)));
    }

    public function test_with_no_transport_named_and_two_in_use_nothing_is_tied_and_the_comparison_says_so(): void
    {
        $source = $this->source();
        $this->chatTransport($source, named: false);
        $this->chatTransport($source, named: false);
        $this->held->hold($source->name(), self::personRecord('s6', 'Sorrel Sample', [ImportFields::CHAT_ACCOUNT => self::account()]));

        $run = $this->importFrom($source);

        $this->assertNull($this->tiedTo($this->person($source, 's6')));
        $this->assertContains(['chat accounts', 1, 0], $this->comparison($run));
        $this->assertContains([ImportComparison::CHAT_TRANSPORTS_UNNAMED, 2, 0], $this->comparison($run));
        $this->assertSame([], $this->unplacedOf($run));
    }

    /**
     * A chat transport of the test's own, in use, named in the setting as the one the source's chat
     * accounts are at unless told otherwise.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  bool  $named  Whether the setting names it.
     */
    private function chatTransport(InstalledPlugin $source, bool $named = true): InstalledPlugin
    {
        $name = $this->folders->place(['abilities' => ['carriesChat'], 'webhook' => null]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $installed = $plugin;
            }
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);
        $chat = $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($installed, PluginState::InUse)));
        $this->assertInstanceOf(InstalledPlugin::class, $chat);
        if (! $named) {
            return $chat;
        }
        $map = $this->settings->structured(ImportSettings::CHAT_TRANSPORT);
        $map[$source->name()] = $chat->id->value;
        $this->settings->set(ImportSettings::CHAT_TRANSPORT, $map);

        return $chat;
    }

    /**
     * The chat account a person is tied to at any transport, or null.
     *
     * @param  Person  $person  The person.
     */
    private function tiedTo(Person $person): ?ChatAccount
    {
        return $this->stored(ChatAccount::class)->where('person_id', $person->id)->first();
    }

    /**
     * The person a source's record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function person(InstalledPlugin $source, string $externalId): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }

    /**
     * An account id of a chat transport's shape, of the test's own.
     */
    private static function account(): string
    {
        return 'U'.strtoupper(bin2hex(random_bytes(5)));
    }
}
