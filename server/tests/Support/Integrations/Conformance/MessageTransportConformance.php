<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `messageTransport` contract (docs/design.md INT-5): a transport's own test
 * extends it, and the transport is accepted when it passes. It carries a message on each channel it
 * declares, to a person and, where it declares it, to a shared place; it carries a repeated idempotency
 * key once; and its own test answers without throwing.
 */
abstract class MessageTransportConformance extends TestCase
{
    /**
     * A transport to try, ready to carry messages.
     */
    abstract protected function transport(): MessageTransport;

    /**
     * The abilities its manifest declares.
     *
     * @return list<MessageTransportAbility>
     */
    abstract protected function abilities(): array;

    /**
     * A person's address on a channel that the transport carries to.
     *
     * @param  MessageChannel  $channel  The channel.
     */
    abstract protected function addressOn(MessageChannel $channel): string;

    /**
     * A shared place the transport carries to, where it declares it does.
     */
    abstract protected function sharedPlace(): string;

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->transport()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail), 'It says what it found, or why it could not test.');
    }

    public function test_it_declares_at_least_one_channel_and_carries_a_message_on_each_it_declares(): void
    {
        $transport = $this->transport();
        $carried = 0;
        foreach (MessageChannel::cases() as $channel) {
            if (! in_array($channel->ability(), $this->abilities(), true)) {
                continue;
            }
            $sent = $transport->send($this->message($channel, MessageRecipient::person($this->addressOn($channel)), 'conformance-'.$channel->value));

            $this->assertInstanceOf(SentMessage::class, $sent, "It carries {$channel->value}.");
            $this->assertNotSame('', $sent->providerMessageId);
            $carried++;
        }
        $this->assertGreaterThan(0, $carried, 'A transport carries at least one channel.');
    }

    public function test_a_repeated_idempotency_key_is_carried_once_and_answered_as_the_first(): void
    {
        $transport = $this->transport();
        $channel = $this->firstChannel();
        $message = $this->message($channel, MessageRecipient::person($this->addressOn($channel)), 'conformance-repeat');

        $first = $transport->send($message);
        $second = $transport->send($message);

        $this->assertInstanceOf(SentMessage::class, $first);
        $this->assertInstanceOf(SentMessage::class, $second);
        $this->assertSame($first->providerMessageId, $second->providerMessageId);
    }

    public function test_a_shared_place_is_carried_to_when_it_declares_it(): void
    {
        if (! in_array(MessageTransportAbility::ToSharedPlace, $this->abilities(), true)) {
            $this->addToAssertionCount(1);

            return;
        }
        $channel = $this->firstChannel();

        $sent = $this->transport()->send($this->message($channel, MessageRecipient::place($this->sharedPlace()), 'conformance-place'));

        $this->assertInstanceOf(SentMessage::class, $sent);
    }

    /**
     * The first channel it declares.
     */
    private function firstChannel(): MessageChannel
    {
        foreach (MessageChannel::cases() as $channel) {
            if (in_array($channel->ability(), $this->abilities(), true)) {
                return $channel;
            }
        }
        $this->fail('A transport carries at least one channel.');
    }

    /**
     * A message for the suite.
     *
     * @param  MessageChannel  $channel  Its channel.
     * @param  MessageRecipient  $to  Who it goes to.
     * @param  string  $key  Its idempotency key.
     */
    private function message(MessageChannel $channel, MessageRecipient $to, string $key): OutgoingMessage
    {
        return new OutgoingMessage($key, $channel, $to, 'A conformance message', 'This message checks that the transport carries messages.');
    }
}
