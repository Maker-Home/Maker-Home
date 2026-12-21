<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Contracts\Capabilities\MessageDestinations;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * A message transport for the notifications part's tests (docs/design.md INT-5): placed as a plugin
 * folder of the test's own, so it is found, guarded and handed out by the real registry, and keeping
 * what it carried in the test's {@see TransportOutbox}. It keeps no answer of its own, as the contract
 * says a transport keeps none (R101): every message it is handed is carried and kept, a repeated
 * idempotency key included, so a test that counts what was carried sees a message handed over twice. It
 * refuses the addresses the test names, as an outside system refuses a recipient; it cannot take a
 * message now to an address the test says is unavailable, for as many tries as the test says, and throws
 * for an address the test names, so the plugin guard sees a fault. A message to an address the test says
 * opted out at the outside system is refused; the transport that carries text
 * ({@see RecordingTextTransport}) also takes it as a stop, from inside the send. Where its manifest
 * declares that it finds accounts, it finds those the test names by their email address. It lists the
 * destinations a post may go to that the test names for it, answers what the test gives in their destination, and
 * throws when the test says so.
 */
readonly class RecordingTransport implements MessageDestinations, MessageTransportInterface
{
    /** The core services its constructor takes, which every manifest that destinations it names. */
    public const array SERVICES = [ClockInterface::class];

    /**
     * @param  PluginContext  $context  Its name and its settings.
     * @param  TransportOutbox  $outbox  Where it keeps what it carried.
     * @param  ClockInterface  $clock  When it took a message.
     */
    public function __construct(
        private PluginContext $context,
        protected TransportOutbox $outbox,
        private ClockInterface $clock,
    ) {}

    /**
     * The class that a placement with these abilities is made of, and the core services its manifest
     * names: the transport that carries text where the abilities say it does, since only such a
     * transport is given the core's taker of replies; else the transport that keeps pinned destinations
     * where they say it does.
     *
     * @param  list<string>  $abilities  What the placement declares it carries.
     * @return array{class: class-string<self>, services: list<class-string>}
     */
    public static function placedWith(array $abilities): array
    {
        return match (true) {
            in_array('carriesText', $abilities, true) => ['class' => RecordingTextTransport::class, 'services' => RecordingTextTransport::SERVICES],
            in_array('managesChatChannelDescriptions', $abilities, true) => ['class' => RecordingPinTransport::class, 'services' => self::SERVICES],
            default => ['class' => self::class, 'services' => self::SERVICES],
        };
    }

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        return new SelfTestResult(true, 'The recording transport is ready.');
    }

    /**
     * Carry one message, every time it is handed one.
     *
     * @param  OutgoingMessage  $message  The message.
     *
     * @throws \RuntimeException For an address the test makes it throw for.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        $this->outbox->attempts++;
        $to = (string) ($message->to->address ?? $message->to->destination);
        if (in_array($to, $this->outbox->refused, true)) {
            return new Refusal(RefusalCode::ChannelUnsupported, 'That address does not take messages.', 'The recording transport refuses this address.');
        }
        if (in_array($to, $this->outbox->optedOut, true)) {
            return $this->optedOut($to);
        }
        if (in_array($to, $this->outbox->throwing, true)) {
            throw new \RuntimeException('The recording transport failed for this address.');
        }
        if (($this->outbox->unavailable[$to] ?? 0) > 0) {
            $this->outbox->unavailable[$to]--;

            return new Refusal(RefusalCode::Unavailable, 'The outside system cannot take it now.', 'The recording transport is unavailable for this address.');
        }
        $this->outbox->carried[] = ['plugin' => $this->context->name, 'message' => $message];

        return new SentMessage($this->context->name.'-'.(count($this->outbox->carried) - 1), CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
    }

    /**
     * The account the test named for an email address, as an outside system finds one; it cannot be asked
     * now while the test says the transports are unavailable for finding.
     *
     * @param  string  $email  The address.
     */
    #[\Override]
    public function findAccountByEmail(string $email): string|Refusal|null
    {
        $this->outbox->lookups[] = $email;
        if ($this->outbox->onLookup !== null) {
            ($this->outbox->onLookup)($email);
        }
        if ($this->outbox->findingUnavailable) {
            return new Refusal(RefusalCode::Unavailable, 'The outside system cannot be asked now.', 'The recording transport is unavailable for finding accounts.');
        }

        $found = $this->outbox->accounts[mb_strtolower($email)] ?? null;

        return is_array($found) ? null : $found;
    }

    /**
     * The destinations a post may go to that the test names for this transport, or what the test gives every
     * transport to answer in their destination, counting each time it is asked and noting how many transactions
     * were open on the database then.
     *
     * @throws \RuntimeException When the test makes it throw.
     */
    #[\Override]
    public function listDestinations(): MessageDestinationList|Refusal
    {
        $this->outbox->destinationsAsked++;
        $this->outbox->destinationsLevels[] = DB::transactionLevel();
        if ($this->outbox->destinationsThrow) {
            throw new \RuntimeException('The recording transport failed to list its destinations.');
        }

        if ($this->outbox->destinationsAnswer !== null) {
            /** @var list<MessageDestination> $answer What the test gives, whatever the contract allows, for the guard to judge. */
            $answer = $this->outbox->destinationsAnswer;

            return new MessageDestinationList($answer);
        }

        return new MessageDestinationList($this->outbox->destinations[$this->context->name] ?? []);
    }

    /**
     * The answer to a message to an address that opted out at the outside system: refused.
     *
     * @param  string  $to  The address.
     */
    protected function optedOut(string $to): Refusal
    {
        return new Refusal(RefusalCode::ChannelUnsupported, 'That number opted out of texts.', 'The recording transport says the address opted out at the outside system.');
    }
}
