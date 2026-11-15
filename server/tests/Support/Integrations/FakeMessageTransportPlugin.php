<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFactReporter;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageChannel;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A working message transport in memory (docs/design.md INT-5): it carries email, text and chat to a person
 * or a shared place, and keeps every message it is handed, a repeated idempotency key included, since a
 * transport keeps no answer of its own (R101): a core that handed one message over twice shows two. An
 * address the test refuses is refused as the outside system would refuse it. It finds the accounts the
 * test names by their email address, and none for an address the test gives two accounts.
 */
final class FakeMessageTransportPlugin implements MessageTransportInterface, PluginFactReporter
{
    /** @var list<array{message: OutgoingMessage, sent: SentMessage}> Every message it carried, in order. */
    public array $carried = [];

    /** @var list<string> The addresses it refuses. */
    private array $refused = [];

    /**
     * @param  ClockInterface  $clock  When a message is taken.
     * @param  array<string, string|list<string>>  $accounts  The accounts it finds, by their email address; an address
     *                                                        more than one account has is given them all.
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
     * Carry one message, every time it is handed one.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        if ($message->to->address !== null && in_array($message->to->address, $this->refused, true)) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'That address does not take messages.', 'The fake refuses this address.');
        }
        $sent = new SentMessage('fake-'.(count($this->carried) + 1), CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
        $this->carried[] = ['message' => $message, 'sent' => $sent];

        return $sent;
    }

    /**
     * The account the test named for an email address; none for an address more than one account has.
     *
     * @param  string  $emailAddress  The address.
     */
    #[\Override]
    public function accountFor(string $emailAddress): ?string
    {
        $found = $this->accounts[$emailAddress] ?? null;

        return is_array($found) ? null : $found;
    }

    /**
     * It says one line of itself, as a plugin that declares it may.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function facts(): array
    {
        return [new PluginFact('Kind', 'A fake transport in memory')];
    }
}
