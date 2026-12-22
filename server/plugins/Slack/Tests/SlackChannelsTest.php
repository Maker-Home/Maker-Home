<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use App\Contracts\Capabilities\ChatChannelMemberPage;
use App\Contracts\Capabilities\ChatChannelMembersAdded;
use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationPage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ChatChannelMemberChange;
use App\Enums\Integrations\ChatChannelNotCreated;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Slack plugin keeps the members of the workspace's channels (docs/design.md SLK-1, SLK-4, D288) by
 * the methods Slack's reference documents, and answers each of Slack's errors as done, not allowed there,
 * or unavailable.
 */
final class SlackChannelsTest extends TestCase
{
    /** The plugin's world, fresh for each test. */
    private SlackHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new SlackHarness;
    }

    /**
     * The channels are listed a page at a time without the general channel or one shared outside.
     */
    public function test_the_channels_are_listed_a_page_at_a_time_without_the_general_channel_or_one_shared_outside(): void
    {
        $transport = $this->harness->transport();

        $first = $transport->listChatChannels(null);
        $this->assertInstanceOf(MessageDestinationPage::class, $first);
        $second = $transport->listChatChannels($first->nextCursor);

        $this->assertEquals([new MessageDestination(RecordedSlack::CHANNEL, 'workshop', false), new MessageDestination(RecordedSlack::OTHER_CHANNEL, 'outside', false)], $first->destinations);
        $this->assertSame(RecordedSlack::SECOND_PAGE, $first->nextCursor);
        $this->assertInstanceOf(MessageDestinationPage::class, $second);
        $this->assertEquals([new MessageDestination(RecordedSlack::PRIVATE, 'admins', true)], $second->destinations);
        $this->assertNull($second->nextCursor);
        $calls = $this->harness->slack->requestsTo('conversations.list');
        $this->assertTrue($calls[0]->isForm());
        $this->assertSame(['types' => 'public_channel,private_channel', 'exclude_archived' => 'true', 'limit' => '200'], $calls[0]->data());
        $this->assertSame(RecordedSlack::SECOND_PAGE, $calls[1]->data()['cursor']);
    }

    /**
     * A cursor slack did not give is malformed.
     */
    public function test_a_cursor_slack_did_not_give_is_malformed(): void
    {
        $page = $this->harness->transport()->listChatChannels('bm90LWEtY3Vyc29y');
        $members = $this->harness->transport()->listMembers(RecordedSlack::CHANNEL, 'bm90LWEtY3Vyc29y');

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::InvalidArgument, $page->code);
        $this->assertInstanceOf(Refusal::class, $members);
        $this->assertSame(RefusalCode::InvalidArgument, $members->code);
    }

    /**
     * A channel is created with the app in it.
     */
    public function test_a_channel_is_created_with_the_app_in_it(): void
    {
        $transport = $this->harness->transport();

        $public = $transport->createChatChannel('members-lounge', false);
        $private = $transport->createChatChannel('program-laser', true);

        $this->assertInstanceOf(MessageDestination::class, $public);
        $this->assertSame(['members-lounge', false], [$public->name, $public->private]);
        $this->assertInstanceOf(MessageDestination::class, $private);
        $this->assertSame(['program-laser', true], [$private->name, $private->private]);
        $this->assertContains(RecordedSlack::APP_ACCOUNT, $this->harness->slack->members[$private->id]);
        $call = $this->harness->slack->requestsTo('conversations.create')[1];
        $this->assertTrue($call->isJson());
        $this->assertSame(['name' => 'program-laser', 'is_private' => true], $call->data());
    }

    /**
     * A name taken or refused does not create a channel.
     */
    public function test_a_name_taken_or_refused_does_not_create_a_channel(): void
    {
        $transport = $this->harness->transport();

        $this->assertSame(ChatChannelNotCreated::NameTaken, $transport->createChatChannel('workshop', false));
        $this->assertSame(ChatChannelNotCreated::NotAllowed, $transport->createChatChannel('Members Lounge', false));
    }

    /**
     * @param  string  $error  Slack's error.
     * @param  ?ChatChannelNotCreated  $expected  The answer; null for unavailable.
     */
    #[DataProvider('createErrors')]
    public function test_each_error_of_creating_a_channel_is_answered_as_documented(string $error, ?ChatChannelNotCreated $expected): void
    {
        $this->harness->slack->methodErrors['conversations.create'] = $error;

        $created = $this->harness->transport()->createChatChannel('members-lounge', false);

        $this->assertSame($expected ?? RefusalCode::Unavailable, $created instanceof Refusal ? $created->code : $created);
    }

    /**
     * @return iterable<string, array{string, ?ChatChannelNotCreated}>
     */
    public static function createErrors(): iterable
    {
        yield 'name taken' => ['name_taken', ChatChannelNotCreated::NameTaken];
        foreach (['invalid_name', 'invalid_name_maxlength', 'invalid_name_punctuation', 'invalid_name_required', 'invalid_name_specials', 'no_channel', 'cannot_create_channel', 'restricted_action'] as $error) {
            yield $error => [$error, ChatChannelNotCreated::NotAllowed];
        }
        foreach (['missing_scope', 'invalid_auth', 'token_revoked', 'internal_error', 'service_unavailable', 'an_error_not_documented'] as $error) {
            yield $error => [$error, null];
        }
    }

    /**
     * The app joins a public channel and is done when already in one.
     */
    public function test_the_app_joins_a_public_channel_and_is_done_when_already_in_one(): void
    {
        $this->harness->slack->members[RecordedSlack::OTHER_CHANNEL] = [RecordedSlack::ACCOUNT];
        $transport = $this->harness->transport();

        $joined = $transport->joinChatChannel(RecordedSlack::OTHER_CHANNEL);
        $again = $transport->joinChatChannel(RecordedSlack::OTHER_CHANNEL);

        $this->assertSame([ChatChannelMemberChange::Done, ChatChannelMemberChange::Done], [$joined, $again]);
        $this->assertContains(RecordedSlack::APP_ACCOUNT, $this->harness->slack->members[RecordedSlack::OTHER_CHANNEL]);
        $this->assertSame(['channel' => RecordedSlack::OTHER_CHANNEL], $this->harness->slack->requestsTo('conversations.join')[0]->data());
    }

    /**
     * A private channel is done when the app is in it and not allowed when it is not.
     */
    public function test_a_private_channel_is_done_when_the_app_is_in_it_and_not_allowed_when_it_is_not(): void
    {
        $transport = $this->harness->transport();

        $in = $transport->joinChatChannel(RecordedSlack::PRIVATE);
        $this->harness->slack->members[RecordedSlack::PRIVATE] = [];
        $out = $transport->joinChatChannel(RecordedSlack::PRIVATE);

        $this->assertSame([ChatChannelMemberChange::Done, ChatChannelMemberChange::NotAllowed], [$in, $out]);
        $this->assertCount(2, $this->harness->slack->requestsTo('conversations.info'));
    }

    /**
     * @param  string  $error  Slack's error.
     * @param  ?ChatChannelMemberChange  $expected  The answer; null for unavailable.
     */
    #[DataProvider('joinErrors')]
    public function test_each_error_of_joining_a_channel_is_answered_as_documented(string $error, ?ChatChannelMemberChange $expected): void
    {
        $this->harness->slack->methodErrors['conversations.join'] = $error;

        $joined = $this->harness->transport()->joinChatChannel(RecordedSlack::CHANNEL);

        $this->assertSame($expected ?? RefusalCode::Unavailable, $joined instanceof Refusal ? $joined->code : $joined);
    }

    /**
     * @return iterable<string, array{string, ?ChatChannelMemberChange}>
     */
    public static function joinErrors(): iterable
    {
        foreach (['channel_not_found', 'is_archived', 'app_cannot_join_channel', 'channel_is_limited_access', 'too_many_members'] as $error) {
            yield $error => [$error, ChatChannelMemberChange::NotAllowed];
        }
        foreach (['missing_scope', 'invalid_auth', 'account_inactive', 'ratelimited', 'fatal_error', 'an_error_not_documented'] as $error) {
            yield $error => [$error, null];
        }
    }

    /**
     * A channel's members are read a page at a time.
     */
    public function test_a_channel_s_members_are_read_a_page_at_a_time(): void
    {
        $transport = $this->harness->transport();

        $first = $transport->listMembers(RecordedSlack::CHANNEL, null);
        $this->assertInstanceOf(ChatChannelMemberPage::class, $first);
        $second = $transport->listMembers(RecordedSlack::CHANNEL, $first->nextCursor);

        $this->assertSame([RecordedSlack::APP_ACCOUNT], $first->accounts);
        $this->assertNotNull($first->nextCursor);
        $this->assertInstanceOf(ChatChannelMemberPage::class, $second);
        $this->assertSame([[RecordedSlack::ACCOUNT], null], [$second->accounts, $second->nextCursor]);
        $this->assertSame(['channel' => RecordedSlack::CHANNEL, 'limit' => '200'], $this->harness->slack->requestsTo('conversations.members')[0]->data());
    }

    /**
     * A channel slack does not show has no working channel and a failure is unavailable.
     */
    public function test_a_channel_slack_does_not_show_has_no_working_channel_and_a_failure_is_unavailable(): void
    {
        $transport = $this->harness->transport();

        $unknown = $transport->listMembers('C0000NOWHERE', null);
        $notAnId = $transport->listMembers('#workshop', null);
        $this->harness->slack->methodErrors['conversations.members'] = 'fetch_members_failed';
        $failed = $transport->listMembers(RecordedSlack::CHANNEL, null);

        $this->assertInstanceOf(Refusal::class, $unknown);
        $this->assertSame(RefusalCode::ChannelUnsupported, $unknown->code);
        $this->assertInstanceOf(Refusal::class, $notAnId);
        $this->assertSame(RefusalCode::ChannelUnsupported, $notAnId->code);
        $this->assertInstanceOf(Refusal::class, $failed);
        $this->assertSame(RefusalCode::Unavailable, $failed->code);
        $this->assertCount(2, $this->harness->slack->requestsTo('conversations.members'), 'What is not a channel\'s id is never sent.');
    }

    /**
     * Accounts are added in one call and one already in the channel counts as added.
     */
    public function test_accounts_are_added_in_one_call_and_one_already_in_the_channel_counts_as_added(): void
    {
        $added = $this->harness->transport()->addMembers(RecordedSlack::CHANNEL, [RecordedSlack::OTHER_ACCOUNT, RecordedSlack::ACCOUNT]);

        $this->assertInstanceOf(ChatChannelMembersAdded::class, $added);
        $this->assertSame([[RecordedSlack::OTHER_ACCOUNT, RecordedSlack::ACCOUNT], []], [$added->added, $added->notAllowed]);
        $this->assertContains(RecordedSlack::OTHER_ACCOUNT, $this->harness->slack->members[RecordedSlack::CHANNEL]);
        $calls = $this->harness->slack->requestsTo('conversations.invite');
        $this->assertCount(1, $calls);
        $this->assertSame(['channel' => RecordedSlack::CHANNEL, 'users' => RecordedSlack::OTHER_ACCOUNT.','.RecordedSlack::ACCOUNT, 'force' => true], $calls[0]->data());
    }

    /**
     * An account slack refuses is not allowed and the others are added.
     */
    public function test_an_account_slack_refuses_is_not_allowed_and_the_others_are_added(): void
    {
        $this->harness->slack->inviteRefused[RecordedSlack::OTHER_ACCOUNT] = 'user_is_restricted';

        $added = $this->harness->transport()->addMembers(RecordedSlack::CHANNEL, [RecordedSlack::OTHER_ACCOUNT, 'U0777NEWONE', 'someone@example.org']);

        $this->assertInstanceOf(ChatChannelMembersAdded::class, $added);
        $this->assertSame([['U0777NEWONE'], ['someone@example.org', RecordedSlack::OTHER_ACCOUNT]], [$added->added, $added->notAllowed]);
        $this->assertSame(RecordedSlack::OTHER_ACCOUNT.',U0777NEWONE', $this->harness->slack->requestsTo('conversations.invite')[0]->data()['users'], 'What is not an account\'s id is never sent.');
    }

    /**
     * A channel the app is not in refuses every account.
     */
    public function test_a_channel_the_app_is_not_in_refuses_every_account(): void
    {
        $added = $this->harness->transport()->addMembers(RecordedSlack::OTHER_CHANNEL, [RecordedSlack::OTHER_ACCOUNT]);

        $this->assertInstanceOf(ChatChannelMembersAdded::class, $added);
        $this->assertSame([[], [RecordedSlack::OTHER_ACCOUNT]], [$added->added, $added->notAllowed]);
    }

    /**
     * @param  string  $error  Slack's error, of the call or of the one account.
     * @param  bool  $ofAccount  Whether it is named for the account in `errors`.
     * @param  ?bool  $allowed  Whether the account is added; null for unavailable.
     */
    #[DataProvider('inviteErrors')]
    public function test_each_error_of_adding_an_account_is_answered_as_documented(string $error, bool $ofAccount, ?bool $allowed): void
    {
        if ($ofAccount) {
            $this->harness->slack->inviteRefused[RecordedSlack::OTHER_ACCOUNT] = $error;
        } else {
            $this->harness->slack->methodErrors['conversations.invite'] = $error;
        }

        $added = $this->harness->transport()->addMembers(RecordedSlack::CHANNEL, [RecordedSlack::OTHER_ACCOUNT]);

        $expected = match ($allowed) {
            true => [[RecordedSlack::OTHER_ACCOUNT], []],
            false => [[], [RecordedSlack::OTHER_ACCOUNT]],
            null => RefusalCode::Unavailable,
        };
        $this->assertSame($expected, $added instanceof Refusal ? $added->code : [$added->added, $added->notAllowed]);
    }

    /**
     * @return iterable<string, array{string, bool, ?bool}>
     */
    public static function inviteErrors(): iterable
    {
        foreach (['already_in_channel' => true, 'cant_invite' => false, 'cant_invite_self' => false, 'user_not_found' => false, 'user_is_restricted' => false, 'ura_max_channels' => false, 'no_permission' => false, 'no_external_invite_permission' => false, 'org_user_not_in_team' => false, 'invitee_cant_see_channel' => false, 'internal_error' => null] as $error => $allowed) {
            yield "{$error} of the account" => [$error, true, $allowed];
            yield "{$error} of the call" => [$error, false, $allowed === null ? null : $allowed];
        }
        foreach (['channel_not_found', 'not_in_channel', 'is_archived', 'method_not_supported_for_channel_type', 'app_cannot_join_channel'] as $error) {
            yield $error => [$error, false, false];
        }
        foreach (['missing_scope', 'invalid_auth', 'token_revoked', 'external_channel_migrating', 'service_unavailable', 'an_error_not_documented'] as $error) {
            yield $error => [$error, false, null];
        }
    }

    /**
     * An account refused without being named refuses every account asked for, since which one is not said.
     */
    public function test_an_account_refused_without_being_named_refuses_every_account_asked_for(): void
    {
        $this->harness->slack->inviteRefused[RecordedSlack::OTHER_ACCOUNT] = 'org_user_not_in_team';
        $this->harness->slack->inviteRefusesUnnamed = true;

        $added = $this->harness->transport()->addMembers(RecordedSlack::CHANNEL, ['U0789THIRDX', RecordedSlack::OTHER_ACCOUNT]);

        $this->assertInstanceOf(ChatChannelMembersAdded::class, $added);
        $this->assertSame([[], ['U0789THIRDX', RecordedSlack::OTHER_ACCOUNT]], [$added->added, $added->notAllowed]);
    }

    /**
     * An addition of no account too many or one twice is a mistake of the caller.
     */
    public function test_an_addition_of_no_account_too_many_or_one_twice_is_a_mistake_of_the_caller(): void
    {
        $transport = $this->harness->transport();
        foreach ([[], array_map(static fn (int $n): string => sprintf('U%010d', $n), range(1, ChatChannelMembersAdded::MOST + 1)), [RecordedSlack::ACCOUNT, RecordedSlack::ACCOUNT]] as $accounts) {
            try {
                $transport->addMembers(RecordedSlack::CHANNEL, $accounts);
                $this->fail('It is refused.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->harness->slack->requests());
    }

    /**
     * An account is removed and one not in the channel is done.
     */
    public function test_an_account_is_removed_and_one_not_in_the_channel_is_done(): void
    {
        $transport = $this->harness->transport();

        $removed = $transport->removeMember(RecordedSlack::CHANNEL, RecordedSlack::ACCOUNT);
        $again = $transport->removeMember(RecordedSlack::CHANNEL, RecordedSlack::ACCOUNT);

        $this->assertSame([ChatChannelMemberChange::Done, ChatChannelMemberChange::Done], [$removed, $again]);
        $this->assertNotContains(RecordedSlack::ACCOUNT, $this->harness->slack->members[RecordedSlack::CHANNEL]);
        $call = $this->harness->slack->requestsTo('conversations.kick')[0];
        $this->assertTrue($call->isJson());
        $this->assertSame(['channel' => RecordedSlack::CHANNEL, 'user' => RecordedSlack::ACCOUNT], $call->data());
    }

    /**
     * Nobody is removed from the general channel.
     */
    public function test_nobody_is_removed_from_the_general_channel(): void
    {
        $this->assertSame(ChatChannelMemberChange::NotAllowed, $this->harness->transport()->removeMember(RecordedSlack::GENERAL, RecordedSlack::ACCOUNT));
        $this->assertContains(RecordedSlack::ACCOUNT, $this->harness->slack->members[RecordedSlack::GENERAL]);
    }

    /**
     * @param  string  $error  Slack's error.
     * @param  ?ChatChannelMemberChange  $expected  The answer; null for unavailable.
     */
    #[DataProvider('kickErrors')]
    public function test_each_error_of_removing_an_account_is_answered_as_documented(string $error, ?ChatChannelMemberChange $expected): void
    {
        $this->harness->slack->methodErrors['conversations.kick'] = $error;

        $removed = $this->harness->transport()->removeMember(RecordedSlack::CHANNEL, RecordedSlack::ACCOUNT);

        $this->assertSame($expected ?? RefusalCode::Unavailable, $removed instanceof Refusal ? $removed->code : $removed);
    }

    /**
     * @return iterable<string, array{string, ?ChatChannelMemberChange}>
     */
    public static function kickErrors(): iterable
    {
        yield 'not_in_channel' => ['not_in_channel', ChatChannelMemberChange::Done];
        foreach (['cant_kick_from_general', 'cant_kick_self', 'restricted_action', 'channel_not_found', 'is_archived', 'method_not_supported_for_channel_type', 'no_permission', 'not_supported', 'user_not_found'] as $error) {
            yield $error => [$error, ChatChannelMemberChange::NotAllowed];
        }
        foreach (['missing_scope', 'invalid_auth', 'token_expired', 'ratelimited', 'internal_error', 'an_error_not_documented'] as $error) {
            yield $error => [$error, null];
        }
    }

    /**
     * A place or account that is not an id is not allowed without calling slack.
     */
    public function test_a_place_or_account_that_is_not_an_id_is_not_allowed_without_calling_slack(): void
    {
        $transport = $this->harness->transport();

        $this->assertSame(ChatChannelMemberChange::NotAllowed, $transport->removeMember('#workshop', RecordedSlack::ACCOUNT));
        $this->assertSame(ChatChannelMemberChange::NotAllowed, $transport->removeMember(RecordedSlack::CHANNEL, 'member@example.org'));
        $this->assertSame(ChatChannelMemberChange::NotAllowed, $transport->joinChatChannel('#workshop'));
        $this->assertSame([], $this->harness->slack->requests());
    }

    /**
     * Slack over its limit or without a token is unavailable and names no token.
     */
    public function test_slack_over_its_limit_or_without_a_token_is_unavailable_and_names_no_token(): void
    {
        $this->harness->slack->overLimit = true;
        $over = $this->harness->transport()->removeMember(RecordedSlack::CHANNEL, RecordedSlack::ACCOUNT);
        $unset = $this->harness->transport(['botToken' => null])->listChatChannels(null);
        $this->harness->slack->overLimit = false;
        $refused = $this->harness->transport(['botToken' => 'xoxb-0000000000-0000000000-RevokedRevokedRevoked'])->addMembers(RecordedSlack::CHANNEL, [RecordedSlack::ACCOUNT]);

        foreach ([$over, $unset, $refused] as $result) {
            $this->assertInstanceOf(Refusal::class, $result);
            $this->assertSame(RefusalCode::Unavailable, $result->code);
            $this->assertStringNotContainsString('Revoked', print_r($result, true));
            $this->assertStringNotContainsString(RecordedSlack::TOKEN, print_r($result, true));
        }
    }
}
