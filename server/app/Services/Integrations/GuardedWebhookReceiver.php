<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * A webhook receiver as the core is handed it (docs/design.md INT-11, SEC-26, R103): every call goes
 * through the guard. Asking back is never asked of a receiver that does not declare it, and a receiver
 * that answers "ask back" without declaring it, or answers it to an ask-back, is answering nonsense; so is
 * one that gives a text to answer a call with without declaring that it answers so. Of a payment
 * provider, its own words are held on every call as its payment calls hold them
 * ({@see PaymentProviderWords}), so a refusal or a thrown message of its keeps nothing of a card on the
 * call's row, in the fault record or in the log.
 */
final readonly class GuardedWebhookReceiver implements WebhookReceiver
{
    /**
     * @param  ProviderGuard  $guard  The boundary.
     * @param  InstalledProvider  $provider  Which provider it is.
     * @param  WebhookReceiver  $inner  The provider itself.
     * @param  ?PaymentProviderWords  $words  Holds its own words, for a payment provider; none for any other.
     */
    public function __construct(
        private ProviderGuard $guard,
        private InstalledProvider $provider,
        private WebhookReceiver $inner,
        private ?PaymentProviderWords $words = null,
    ) {}

    /**
     * Prove a call at the door, guarded.
     *
     * @param  IncomingCall  $call  The call.
     */
    #[\Override]
    public function prove(IncomingCall $call): CallProof|Refusal
    {
        $asksBack = $this->provider->can(WebhookReceiverAbility::AsksBack);
        $answersWithText = $this->provider->can(WebhookReceiverAbility::AnswersWithText);

        return $this->guard->call(
            $this->provider,
            'webhookReceiver.prove',
            $this->held('webhookReceiver.prove', fn (): CallProof|Refusal => $this->inner->prove($call)),
            static fn (mixed $answer): bool => $answer instanceof CallProof && ($asksBack || $answer->verdict !== CallProofVerdict::AskBack) && ($answersWithText || $answer->answer === null),
        );
    }

    /**
     * Prove a stored call by asking its sender back, guarded.
     *
     * @param  IncomingCall  $call  The call as stored.
     *
     * @throws \LogicException When the provider does not declare that it asks back.
     */
    #[\Override]
    public function askBack(IncomingCall $call): CallProof|Refusal
    {
        if (! $this->provider->can(WebhookReceiverAbility::AsksBack)) {
            throw new \LogicException("The provider {$this->provider->name()} does not ask back.");
        }

        return $this->guard->call(
            $this->provider,
            'webhookReceiver.askBack',
            $this->held('webhookReceiver.askBack', fn (): CallProof|Refusal => $this->inner->askBack($call)),
            static fn (mixed $answer): bool => $answer instanceof CallProof && $answer->verdict !== CallProofVerdict::AskBack && $answer->answer === null,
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
        return $this->guard->call($this->provider, 'webhookReceiver.process', $this->held('webhookReceiver.process', fn (): ProcessedCall|Refusal => $this->inner->process($call)), fn (mixed $answer): bool => $answer instanceof ProcessedCall && PaymentReportHandOver::fits($this->provider, $answer));
    }

    /**
     * The call as the guard makes it: with a payment provider's own words held, and as it is for any other.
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
