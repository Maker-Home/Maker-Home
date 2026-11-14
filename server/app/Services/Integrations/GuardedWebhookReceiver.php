<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Refusal;

/**
 * A webhook receiver as the core is handed it (docs/design.md INT-11, SEC-26, R103): every call goes
 * through the guard. Asking back is never asked of a receiver that does not declare it, and a receiver
 * that answers "ask back" without declaring it, or answers it to an ask-back, is answering nonsense; so is
 * one that gives a text to answer a call with without declaring that it answers so, and one that proves a
 * call by asking back and names no sender's id for it: with no age rule on that path, the sender's id is
 * what stops a call captured and posted again from being worked twice (R205, PAY-54). Of a payment
 * plugin, its own words are held on every call as its payment calls hold them
 * ({@see PaymentPluginWords}), so a refusal or a thrown message of its keeps nothing of a card on the
 * call's row, in the fault record or in the log.
 */
final readonly class GuardedWebhookReceiver implements WebhookReceiver
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  WebhookReceiver  $inner  The plugin itself.
     * @param  ?PaymentPluginWords  $words  Holds its own words, for a payment plugin; none for any other.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private WebhookReceiver $inner,
        private ?PaymentPluginWords $words = null,
    ) {}

    /**
     * Prove a call at the door, guarded.
     *
     * @param  IncomingCall  $call  The call.
     */
    #[\Override]
    public function prove(IncomingCall $call): CallProof|Refusal
    {
        $asksBack = $this->plugin->can(WebhookReceiverAbility::AsksBack);
        $answersWithText = $this->plugin->can(WebhookReceiverAbility::AnswersWithText);

        return $this->guard->call(
            $this->plugin,
            'webhookReceiver.prove',
            $this->held('webhookReceiver.prove', fn (): CallProof|Refusal => $this->inner->prove($call)),
            static fn (mixed $answer): bool => $answer instanceof CallProof && ($asksBack || $answer->verdict !== CallProofVerdict::AskBack) && ($answersWithText || $answer->answer === null),
        );
    }

    /**
     * What of a call is kept, guarded. Of a payment plugin, what it keeps is held to the card check a
     * plugin's own text is held to, so an answer that could hold a card's number is nonsense and
     * nothing of the call is stored.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    #[\Override]
    public function keep(IncomingCall $call): string|Refusal
    {
        $payments = $this->words !== null;

        return $this->guard->call(
            $this->plugin,
            'webhookReceiver.keep',
            $this->held('webhookReceiver.keep', fn (): string|Refusal => $this->inner->keep($call)),
            static fn (mixed $answer): bool => is_string($answer) && (! $payments || ! PaymentCardDigits::otherText()->holds($answer)),
        );
    }

    /**
     * Prove a stored call by asking its sender back, guarded.
     *
     * @param  IncomingCall  $call  The call as stored.
     *
     * @throws \LogicException When the plugin does not declare that it asks back.
     */
    #[\Override]
    public function askBack(IncomingCall $call): CallProof|Refusal
    {
        if (! $this->plugin->can(WebhookReceiverAbility::AsksBack)) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not ask back.");
        }

        return $this->guard->call(
            $this->plugin,
            'webhookReceiver.askBack',
            $this->held('webhookReceiver.askBack', fn (): CallProof|Refusal => $this->inner->askBack($call)),
            static fn (mixed $answer): bool => $answer instanceof CallProof && $answer->verdict !== CallProofVerdict::AskBack && $answer->answer === null
                && ($answer->verdict !== CallProofVerdict::Proven || $answer->senderCallId !== null),
        );
    }

    /**
     * Process a proven call, guarded.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function process(IncomingCall $call): ProcessedCall|Refusal
    {
        return $this->guard->call($this->plugin, 'webhookReceiver.process', $this->held('webhookReceiver.process', fn (): ProcessedCall|Refusal => $this->inner->process($call)), fn (mixed $answer): bool => $answer instanceof ProcessedCall && PaymentReportHandOver::fits($this->plugin, $answer));
    }

    /**
     * The call as the guard makes it: with a payment plugin's own words held, and as it is for any other.
     *
     * @param  string  $action  What it is asked to do, as `webhookReceiver.<call>`.
     * @param  \Closure(): mixed  $call  The call.
     * @return \Closure(): mixed
     */
    private function held(string $action, \Closure $call): \Closure
    {
        $words = $this->words;

        return $words === null ? $call : static fn (): mixed => $words->call($action, $call);
    }
}
