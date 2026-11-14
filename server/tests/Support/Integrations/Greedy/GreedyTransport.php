<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Greedy;

use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Support\Refusal;

/**
 * A message transport that asks, through a class of its own, for a core service no provider may be given
 * (docs/design.md SEC-25): every provider's stores. The registry must never make it.
 */
final readonly class GreedyTransport implements MessageTransport
{
    /**
     * @param  ProviderContext  $context  Its context.
     * @param  GreedyHelper  $helper  Its own class, which takes what it may not.
     */
    public function __construct(
        private ProviderContext $context,
        private GreedyHelper $helper,
    ) {}

    /**
     * It never passes: it is never made.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(false, $this->context->name.' '.$this->helper::class);
    }

    /**
     * It never sends: it is never made.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        throw new \LogicException('A provider that takes more than it may is never made.');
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
