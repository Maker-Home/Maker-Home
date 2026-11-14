<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A message transport for the notifications part's tests (docs/design.md INT-5): placed as a provider
 * folder of the test's own, so it is found, guarded and handed out by the real registry, and keeping
 * what it carried in the test's {@see TransportOutbox}. It carries each idempotency key once and refuses
 * the addresses the test names, as an outside system refuses a recipient; it cannot take a message now
 * to an address the test says is unavailable, for as many tries as the test says, and throws for an
 * address the test names, so the provider guard sees a fault.
 */
final readonly class RecordingTransport implements MessageTransport
{
    /**
     * @param  ProviderContext  $context  Its name and its settings.
     * @param  TransportOutbox  $outbox  Where it keeps what it carried.
     * @param  ClockInterface  $clock  When it took a message.
     */
    public function __construct(
        private ProviderContext $context,
        private TransportOutbox $outbox,
        private ClockInterface $clock,
    ) {}

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'The recording transport is ready.');
    }

    /**
     * Carry one message, once for each idempotency key.
     *
     * @param  OutgoingMessage  $message  The message.
     *
     * @throws \RuntimeException For an address the test makes it throw for.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        $this->outbox->attempts++;
        $to = (string) ($message->to->address ?? $message->to->place);
        if (in_array($to, $this->outbox->refused, true)) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'That address does not take messages.', 'The recording transport refuses this address.');
        }
        if (in_array($to, $this->outbox->throwing, true)) {
            throw new \RuntimeException('The recording transport failed for this address.');
        }
        if (($this->outbox->unavailable[$to] ?? 0) > 0) {
            $this->outbox->unavailable[$to]--;

            return new Refusal(RefusalCode::Unavailable, 'The outside system cannot take it now.', 'The recording transport is unavailable for this address.');
        }
        foreach ($this->outbox->carried as $index => $carried) {
            if ($carried['message']->idempotencyKey === $message->idempotencyKey) {
                return new SentMessage($this->context->name.'-'.$index, CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
            }
        }
        $this->outbox->carried[] = ['provider' => $this->context->name, 'message' => $message];

        return new SentMessage($this->context->name.'-'.(count($this->outbox->carried) - 1), CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
    }

    /**
     * It finds no account: it does not declare that it finds one.
     *
     * @param  string  $emailAddress  The address.
     */
    #[\Override]
    public function accountFor(string $emailAddress): string|Refusal|null
    {
        return null;
    }
}
