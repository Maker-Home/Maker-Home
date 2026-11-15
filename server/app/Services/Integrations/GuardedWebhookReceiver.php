<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\KeptCallCardCheck;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PaymentFields;
use App\Support\Refusal;
use Illuminate\Database\QueryException;

/**
 * A webhook receiver as the core is handed it (docs/design.md INT-11, SEC-26, R103): every call goes
 * through the guard. Asking back is never asked of a receiver that does not declare it, and a receiver
 * that answers "ask back" without declaring it, or answers it to an ask-back, is answering nonsense; so is
 * one that gives a text to answer a call with without declaring that it answers so, and one that proves a
 * call by asking back and names no sender's id for it: with no age rule on that path, the sender's id is
 * what stops a call captured and posted again from being worked twice (R205, PAY-54). Of a payment
 * plugin, its own words are held on every call as its payment calls hold them
 * ({@see PaymentPluginWords}), so a refusal or a thrown message of its keeps nothing of a card on the
 * call's row, in the fault record or in the log; and a proof of its whose reason is not plain words, or
 * whose sender's id holds what could be a card's number, is nonsense, since both are written to the
 * call's row unencrypted.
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
        $payments = $this->words !== null;

        return $this->guard->call(
            $this->plugin,
            'webhookReceiver.prove',
            $this->held('webhookReceiver.prove', fn (): CallProof|Refusal => $this->inner->prove($call)),
            static fn (mixed $answer): bool => $answer instanceof CallProof && ($asksBack || $answer->verdict !== CallProofVerdict::AskBack) && ($answersWithText || $answer->answer === null)
                && (! $payments || self::holdsNoCard($answer)),
        );
    }

    /**
     * What of a call is kept, guarded. Of a payment plugin, what it keeps is held to the card check a
     * plugin's own text is held to, so an answer that could hold a card's number is nonsense and
     * nothing of the call is stored.
     *
     * Of a call nobody has proven, one the door is to store for its sender to be asked back, the bytes
     * are a stranger's: what its plugin keeps of them that fails the card check, or a keep that throws
     * on them, is the caller's doing and not the plugin's (SEC-26, INT-11). It is answered as a refusal
     * with code `noCredential`, no fault is recorded, and the door stores the call refused and counts it
     * against its address. A throw of the database is the plugin's fault whatever the call, since it
     * leaves the transaction unusable.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     * @param  bool  $proven  Whether it was proven at the door; false for one to be asked back.
     */
    #[\Override]
    public function keep(IncomingCall $call, bool $proven = true): string|Refusal
    {
        $payments = $this->words !== null;
        $keeps = fn (mixed $answer): bool => is_string($answer) && (! $payments || ! KeptCallCardCheck::holds($answer, $call, $this->inner));
        $kept = $this->held('webhookReceiver.keep', fn (): string|Refusal => $this->inner->keep($call));

        return $this->guard->call(
            $this->plugin,
            'webhookReceiver.keep',
            $proven ? $kept : self::keptOfAStranger($kept, $keeps),
            $keeps,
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
        $payments = $this->words !== null;

        return $this->guard->call(
            $this->plugin,
            'webhookReceiver.askBack',
            $this->held('webhookReceiver.askBack', fn (): CallProof|Refusal => $this->inner->askBack($call)),
            static fn (mixed $answer): bool => $answer instanceof CallProof && $answer->verdict !== CallProofVerdict::AskBack && $answer->answer === null
                && ($answer->verdict !== CallProofVerdict::Proven || $answer->senderCallId !== null)
                && (! $payments || self::holdsNoCard($answer)),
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
     * Whether a payment plugin's proof keeps nothing of a card where it is written down: its reason, which
     * a refused call's row keeps as its last error and the log page lists, is short plain words, and the
     * sender's id, which outlives the call's body, holds nothing the card check reads as a card's number
     * (PAY-1, R313, R317). A proof that fails either is nonsense.
     *
     * @param  CallProof  $proof  The proof.
     */
    private static function holdsNoCard(CallProof $proof): bool
    {
        return PaymentFields::isWords($proof->reason) && ($proof->senderCallId === null || ! PaymentCardDigits::otherText()->holds($proof->senderCallId));
    }

    /**
     * A keep of a call nobody has proven, as the guard makes it: what fails the check of what may be
     * kept, or a throw that is not the database's, is answered as the caller's refused credential, so
     * the guard records no fault of the plugin's for a stranger's bytes.
     *
     * @param  \Closure(): mixed  $kept  The keep.
     * @param  \Closure(mixed): bool  $keeps  Whether text the plugin keeps may be stored.
     * @return \Closure(): mixed
     */
    private static function keptOfAStranger(\Closure $kept, \Closure $keeps): \Closure
    {
        return static function () use ($kept, $keeps): mixed {
            try {
                $answer = $kept();
            } catch (QueryException|\PDOException $thrown) {
                throw $thrown;
            } catch (\Throwable) {
                return self::notKept();
            }

            return is_string($answer) && ! $keeps($answer) ? self::notKept() : $answer;
        };
    }

    /**
     * The answer for a call nobody has proven of which what its plugin keeps cannot be kept.
     */
    private static function notKept(): Refusal
    {
        return new Refusal(RefusalCode::NoCredential, 'The call could not be proven.', 'What its plugin keeps of a call nobody has proven could not be kept.');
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
