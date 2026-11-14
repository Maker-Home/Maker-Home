<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageChannel;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A working message transport in memory (docs/design.md INT-5): it carries email, text and chat to a person
 * or a shared place, keeps every message it took, and carries a repeated idempotency key only once. An
 * address the test refuses is refused as the outside system would refuse it. It finds the accounts the
 * test names by their email address.
 */
final class FakeMessageTransport implements MessageTransport
{
    /** @var array<string, array{message: OutgoingMessage, sent: SentMessage}> What it carried, by idempotency key. */
    public array $carried = [];

    /** @var list<string> The addresses it refuses. */
    private array $refused = [];

    /**
     * @param  ClockInterface  $clock  When a message is taken.
     * @param  array<string, string>  $accounts  The accounts it finds, by their email address.
     */
    public function __construct(
        private readonly ClockInterface $clock,
        public array $accounts = [],
    ) {}

    /**
     * The channels it carries.
     *
     * @return list<MessageChannel>
     */
    public static function channels(): array
    {
        return MessageChannel::cases();
    }

    /**
     * Refuse an address from now on.
     *
     * @param  string  $address  The address.
     */
    public function refuse(string $address): void
    {
        $this->refused[] = $address;
    }

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'The fake transport is ready.');
    }

    /**
     * Carry one message, once for each idempotency key.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        if (isset($this->carried[$message->idempotencyKey])) {
            return $this->carried[$message->idempotencyKey]['sent'];
        }
        if ($message->to->address !== null && in_array($message->to->address, $this->refused, true)) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'That address does not take messages.', 'The fake refuses this address.');
        }
        $sent = new SentMessage('fake-'.(count($this->carried) + 1), CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
        $this->carried[$message->idempotencyKey] = ['message' => $message, 'sent' => $sent];

        return $sent;
    }

    /**
     * The account the test named for an email address.
     *
     * @param  string  $emailAddress  The address.
     */
    #[\Override]
    public function accountFor(string $emailAddress): ?string
    {
        return $this->accounts[$emailAddress] ?? null;
    }
}
