<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * A message transport as the core is handed it (docs/design.md INT-11): every call goes through the
 * guard, and a message on a channel or to a kind of recipient the plugin does not declare is refused
 * before the plugin is asked. A message the plugin took is answered as sent even when the call ran
 * past its time, since it would go twice if it were sent again (R101). An account is looked up only of a
 * transport that declares it finds one.
 */
final readonly class GuardedMessageTransportPlugin implements MessageTransportInterface
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  MessageTransportInterface  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private MessageTransportInterface $inner,
    ) {}

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->plugin, 'messageTransportInterface.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Carry one message, guarded.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        if (! $this->plugin->can($message->channel->ability()) || ($message->to->isPlace() && ! $this->plugin->can(MessageTransportAbility::ToSharedPlace))) {
            return new Refusal(
                RefusalCode::NoWorkingChannel,
                "The {$this->plugin->name()} plugin does not carry that kind of message.",
                "The plugin does not declare that it carries {$message->channel->value} to ".($message->to->isPlace() ? 'a shared place' : 'a person').'.',
            );
        }

        return $this->guard->refuseActing($this->plugin, 'messageTransportInterface.send') ?? $this->guard->call($this->plugin, 'messageTransportInterface.send', fn (): SentMessage|Refusal => $this->inner->send($message), static fn (mixed $answer): bool => $answer instanceof SentMessage, keepLateAnswer: true);
    }

    /**
     * Find the account of a person by their email address, guarded.
     *
     * @param  string  $emailAddress  The person's email address.
     *
     * @throws \LogicException When the plugin does not declare that it finds an account.
     */
    #[\Override]
    public function accountFor(string $emailAddress): string|Refusal|null
    {
        if (! $this->plugin->can(MessageTransportAbility::FindsAccountByEmail)) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not find accounts.");
        }

        return $this->guard->call($this->plugin, 'messageTransportInterface.accountFor', fn (): string|Refusal|null => $this->inner->accountFor($emailAddress), static fn (mixed $answer): bool => $answer === null || (is_string($answer) && trim($answer) !== ''));
    }
}
