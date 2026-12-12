<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\ChatChannelMembersAdded;
use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ChatChannelMemberChange;
use App\Enums\Integrations\ChatChannelNotCreated;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;
use Tests\Support\Integrations\Conformance\MessageTransportInterfaceConformance;
use Tests\Support\Integrations\FakeMessageTransportPlugin;
use Tests\Support\Integrations\StoppedClock;

/**
 * The fake message transport passes its contract's conformance suite (docs/design.md INT-5), keeps
 * the plain text it is handed exactly as given, as the contract hands it over (R82), and keeps no answer
 * of its own (R101). It declares every ability, keeping an announcement in one pinned destination among them.
 */
final class FakeMessageTransportPluginTest extends MessageTransportInterfaceConformance
{
    /**
     * A fresh fake transport.
     */
    #[\Override]
    protected function transport(): MessageTransportInterface
    {
        $fake = new FakeMessageTransportPlugin(new StoppedClock(new \DateTimeImmutable('@1800000000')), ['member@example.org' => 'U0000000001', 'shared@example.org' => ['U0000000002', 'U0000000003']]);
        $fake->chatChannels['announcements'] = ['name' => 'announcements', 'private' => false, 'members' => [FakeMessageTransportPlugin::OWN_ACCOUNT]];
        $fake->descriptions['announcements'] = '';

        return $fake;
    }

    /**
     * The email address of the account the fake finds.
     */
    #[\Override]
    protected function accountEmail(): string
    {
        return 'member@example.org';
    }

    /**
     * The email address two accounts of the fake have.
     */
    #[\Override]
    protected function sharedAccountEmail(): string
    {
        return 'shared@example.org';
    }

    /**
     * The abilities the fake declares: all of them.
     *
     * @return list<MessageTransportAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return MessageTransportAbility::cases();
    }

    /**
     * An address on each channel.
     *
     * @param  MessageChannel  $channel  The channel.
     */
    #[\Override]
    protected function addressOn(MessageChannel $channel): string
    {
        return match ($channel) {
            MessageChannel::Email => 'someone@example.org',
            MessageChannel::Text => '+15555550100',
            MessageChannel::Chat => 'U0000000001',
        };
    }

    /**
     * A destination.
     */
    #[\Override]
    protected function destination(): string
    {
        return 'announcements';
    }

    public function test_it_keeps_the_plain_text_it_is_handed_as_given(): void
    {
        $fake = new FakeMessageTransportPlugin(new StoppedClock(new \DateTimeImmutable('@1800000000')));

        $fake->send(new OutgoingMessage('plain-1', MessageChannel::Chat, MessageRecipient::person('U0000000001'), 'A <b> & c', 'Hi <!channel> & *you*'));

        $this->assertSame('A <b> & c', $fake->carried[0]['message']->subject);
        $this->assertSame('Hi <!channel> & *you*', $fake->carried[0]['message']->text);
    }

    public function test_it_carries_a_message_handed_over_twice_twice_as_an_outside_system_would(): void
    {
        $fake = new FakeMessageTransportPlugin(new StoppedClock(new \DateTimeImmutable('@1800000000')));
        $message = new OutgoingMessage('twice-1', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A subject', 'A text');

        $first = $fake->send($message);
        $second = $fake->send($message);

        $this->assertCount(2, $fake->carried);
        $this->assertNotEquals($first, $second, 'It keeps no answer to give again.');
    }

    public function test_it_keeps_a_place_s_members_refuses_the_accounts_a_test_names_and_is_unavailable_while_down(): void
    {
        $fake = new FakeMessageTransportPlugin(new StoppedClock(new \DateTimeImmutable('@1800000000')));
        $fake->notAllowed[] = 'U0000000009';

        $destination = $fake->createChatChannel('members', true);
        $this->assertInstanceOf(MessageDestination::class, $destination);
        $taken = $fake->createChatChannel('members', false);
        $added = $fake->addMembers($destination->id, ['U0000000001', 'U0000000009']);
        $removed = $fake->removeMember($destination->id, FakeMessageTransportPlugin::OWN_ACCOUNT);
        $fake->down = true;
        $down = $fake->removeMember($destination->id, 'U0000000001');

        $this->assertSame(ChatChannelNotCreated::NameTaken, $taken);
        $this->assertInstanceOf(ChatChannelMembersAdded::class, $added);
        $this->assertSame([['U0000000001'], ['U0000000009']], [$added->added, $added->notAllowed]);
        $this->assertSame(ChatChannelMemberChange::Done, $removed);
        $this->assertSame(['U0000000001'], $fake->chatChannels[$destination->id]['members']);
        $this->assertInstanceOf(Refusal::class, $down);
        $this->assertSame(RefusalCode::Unavailable, $down->code);
    }
}
