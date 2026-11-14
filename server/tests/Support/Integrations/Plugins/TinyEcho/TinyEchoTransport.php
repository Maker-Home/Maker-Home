<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Plugins\TinyEcho;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The smallest plugin there is, to prove the registry (docs/design.md INT-2): a message transport that
 * carries email nowhere, numbering each message in its own store. Its test passes once its key is set.
 */
final readonly class TinyEchoTransport implements MessageTransportInterface
{
    /**
     * @param  PluginContext  $context  Its settings and its own store.
     * @param  ClockInterface  $clock  When a message is taken.
     */
    public function __construct(
        private PluginContext $context,
        private ClockInterface $clock,
    ) {}

    /**
     * Pass once the key is set.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return $this->context->settings->text('apiKey') === null
            ? new SelfTestOutcome(false, 'No key is set.')
            : new SelfTestOutcome(true, 'The key is set.');
    }

    /**
     * Take a message, numbering it in the store, once for each idempotency key.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage
    {
        $known = $this->context->store->get('sent:'.$message->idempotencyKey);
        if (is_int($known)) {
            return new SentMessage('echo-'.$known, CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
        }
        $count = $this->context->store->get('count');
        $next = (is_int($count) ? $count : 0) + 1;
        $this->context->store->put('count', $next);
        $this->context->store->put('sent:'.$message->idempotencyKey, $next);

        return new SentMessage('echo-'.$next, CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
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
