<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\LinkedBy;
use App\Listeners\Joining\InviteToChatAtJoining;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Joining\JoiningNotices;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Permissions\StartingRoles;
use Tests\Feature\Notifications\NotificationsTestCase;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * A new member invited to chat at joining (docs/design.md SLK-3, SLK-2, P8): when a membership starts,
 * the person's chat account is looked up by their email address; where a chat transport is in use and
 * they still have none there, the membership role is asked by a notice to invite them by hand, once for
 * one joining; with no chat transport in use nothing is asked and nothing is sent.
 */
final class InvitedToChatAtJoiningTest extends NotificationsTestCase
{
    private const string FRONTEND = 'https://members.example.org';

    public function test_a_new_member_whose_account_is_found_is_tied_and_nobody_is_asked_to_invite_them(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat', 'findsAccountByEmail']);
        $admin = $this->membershipAdmin();
        $person = $this->knownPerson();
        $account = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->outbox->accounts[mb_strtolower($this->emailOf($person))] = $account;

        $this->joined($person);

        $this->assertSame([[$chat->recordId, $account, LinkedBy::Match]], $this->tiesOf($person));
        $this->assertSame([], $this->invitesTo($admin));
        $this->assertContains(InviteToChatAtJoining::class, $this->app->make(HookListeners::class)->of(HookName::MembershipJoined), 'The joining part listens for a person joining (MEM-24).');
    }

    public function test_a_new_member_with_no_account_is_looked_up_then_the_membership_role_is_asked_once_to_invite_them(): void
    {
        $this->app->make(MarkedFrontends::class)->onFile(self::FRONTEND);
        $this->transport();
        $this->transport(['carriesChat', 'findsAccountByEmail']);
        $admin = $this->membershipAdmin();
        $person = $this->knownPerson();
        $email = $this->emailOf($person);

        $hook = $this->hook(HookName::MembershipStarted, ['personId' => $person->public_id, 'membershipId' => $this->ids->next()->value]);
        $this->startedOn($hook);
        $this->startedOn($hook);

        $this->assertSame([$email, $email], $this->outbox->lookups, 'The account is looked for first.');
        $this->assertSame([], $this->tiesOf($person));
        $this->assertCount(1, $this->invitesTo($admin), 'A joining handed over twice asks once.');
        $sent = $this->outbox->to($this->emailOf($admin));
        $this->assertCount(1, $sent);
        $this->assertStringContainsString("{$person->display_name} has joined and has no account in ", $sent[0]->text);
        $this->assertStringContainsString("Invite {$email}. ".self::FRONTEND.'/admin/people/'.$person->public_id, $sent[0]->text);
        $this->assertSame([], $this->invitesTo($person), 'Only the role is asked.');
    }

    public function test_a_chat_transport_that_cannot_find_accounts_still_has_the_role_asked(): void
    {
        $this->transport();
        $this->transport(['carriesChat']);
        $admin = $this->membershipAdmin();
        $person = $this->knownPerson();

        $this->joined($person);

        $this->assertSame([], $this->outbox->lookups);
        $this->assertCount(1, $this->invitesTo($admin));
    }

    public function test_with_no_chat_transport_in_use_nothing_is_asked_and_nothing_is_sent(): void
    {
        $this->transport();
        $admin = $this->membershipAdmin();
        $person = $this->knownPerson();

        $this->joined($person);

        $this->assertSame([], $this->outbox->lookups);
        $this->assertSame([], $this->invitesTo($admin));
        $this->assertSame([], $this->tiesOf($person));
    }

    public function test_the_membership_role_is_never_retired_since_it_is_asked_to_invite(): void
    {
        $this->assertContains(StartingRoles::MEMBERSHIP, StartingRoles::TOLD);
        $entry = $this->app->make(NotificationCatalogue::class)->find(JoiningNotices::INVITE_TO_CHAT);
        $this->assertNotNull($entry);
        $this->assertSame([StartingRoles::keyOf(StartingRoles::MEMBERSHIP)], $entry->startingRoleKeys);
    }

    /**
     * A person known by their sign-in address who holds the membership role.
     */
    private function membershipAdmin(): Person
    {
        $person = $this->knownPerson();
        $role = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::MEMBERSHIP))->whereNull('retired_at')->firstOrFail();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system()));

        return $person;
    }

    /**
     * Run the listener for the start of a membership of the person's.
     *
     * @param  Person  $person  The person.
     */
    private function joined(Person $person): void
    {
        $this->startedOn($this->hook(HookName::MembershipStarted, ['personId' => $person->public_id, 'membershipId' => $this->ids->next()->value]));
    }

    /**
     * Run the listener on a hook, in a worker as the system.
     *
     * @param  HookAnnouncement  $hook  The hook.
     */
    private function startedOn(HookAnnouncement $hook): void
    {
        $this->asJob(function () use ($hook): void {
            $this->app->make(InviteToChatAtJoining::class)->handle($hook);
        });
    }

    /**
     * The notices asking to invite a new member to chat that a person was sent.
     *
     * @param  Person  $person  The person.
     * @return list<Message>
     */
    private function invitesTo(Person $person): array
    {
        return array_values(array_filter($this->messagesOf($person), static fn (Message $message): bool => $message->notification_key === JoiningNotices::INVITE_TO_CHAT));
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
