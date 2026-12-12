<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Enums\Integrations\WebhookVerificationStatus;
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
     * Verify a call at the door, guarded.
     *
     * @param  IncomingWebhook  $call  The call.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification|Refusal
    {
        $verifiesWithSender = $this->plugin->can(WebhookReceiverAbility::VerifiesWithSender);
        $respondsWithBody = $this->plugin->can(WebhookReceiverAbility::RespondsWithBody);
        $payments = $this->words !== null;

        return $this->guard->call(
            $this->plugin,
            'webhookReceiver.verify',
            $this->held('webhookReceiver.verify', fn (): WebhookVerification|Refusal => $this->inner->verify($call)),
            static fn (mixed $response): bool => $response instanceof WebhookVerification && ($verifiesWithSender || $response->status !== WebhookVerificationStatus::VerifyWithSender) && ($respondsWithBody || $response->response === null)
                && (! $payments || self::holdsNoCard($response)),
        );
    }

    /**
     * What of a call is kept, guarded. Of a payment plugin, what it keeps is held to the card check a
     * plugin's own text is held to, so an answer that could hold a card's number is nonsense and
     * nothing of the call is stored.
     *
     * Of a call nobody has verified, one the door is to store for its sender to be asked back, the bytes
     * are a stranger's: what its plugin keeps of them that fails the card check, or a keep that throws
     * on them, is the caller's doing and not the plugin's (SEC-26, INT-11). It is answered as a refusal
     * with code `noCredential`, no fault is recorded, and the door stores the call refused and counts it
     * against its address. A throw of the database is the plugin's fault whatever the call, since it
     * leaves the transaction unusable.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     * @param  bool  $verified  Whether it was verified at the door; false for one to be verified with its sender.
     */
    #[\Override]
    public function redact(IncomingWebhook $call, bool $verified = true): string|Refusal
    {
        $payments = $this->words !== null;
        $keeps = fn (mixed $response): bool => is_string($response) && (! $payments || ! KeptCallCardCheck::holds($response, $call, $this->inner));
        $kept = $this->held('webhookReceiver.redact', fn (): string|Refusal => $this->inner->redact($call));

        return $this->guard->call(
            $this->plugin,
            'webhookReceiver.redact',
            $verified ? $kept : self::keptOfAStranger($kept, $keeps),
            $keeps,
        );
    }

    /**
     * Verify a stored call by asking its sender, guarded.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     *
     * @throws \LogicException When the plugin does not declare that it asks back.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification|Refusal
    {
        if (! $this->plugin->can(WebhookReceiverAbility::VerifiesWithSender)) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not ask back.");
        }
        $payments = $this->words !== null;

        return $this->guard->call(
            $this->plugin,
            'webhookReceiver.verifyWithSender',
            $this->held('webhookReceiver.verifyWithSender', fn (): WebhookVerification|Refusal => $this->inner->verifyWithSender($call)),
            static fn (mixed $response): bool => $response instanceof WebhookVerification && $response->status !== WebhookVerificationStatus::VerifyWithSender && $response->response === null
                && ($response->status !== WebhookVerificationStatus::Verified || $response->eventId !== null)
                && (! $payments || self::holdsNoCard($response)),
        );
    }

    /**
     * Handle a verified call, guarded.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult|Refusal
    {
        return $this->guard->call($this->plugin, 'webhookReceiver.handle', $this->held('webhookReceiver.handle', fn (): WebhookResult|Refusal => $this->inner->handle($call)), fn (mixed $response): bool => $response instanceof WebhookResult && PaymentReportHandOver::fits($this->plugin, $response));
    }

    /**
     * Whether a payment plugin's proof keeps nothing of a card where it is written down: its reason, which
     * a refused call's row keeps as its last error and the log page lists, is short plain words, and the
     * sender's id, which outlives the call's body, holds nothing the card check reads as a card's number
     * (PAY-1, R313, R317). A proof that fails either is nonsense.
     *
     * @param  WebhookVerification  $proof  The proof.
     */
    private static function holdsNoCard(WebhookVerification $proof): bool
    {
        return PaymentFields::isWords($proof->reason) && ($proof->eventId === null || ! PaymentCardDigits::otherText()->holds($proof->eventId));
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
                $response = $kept();
            } catch (QueryException|\PDOException $thrown) {
                throw $thrown;
            } catch (\Throwable) {
                return self::notKept();
            }

            return is_string($response) && ! $keeps($response) ? self::notKept() : $response;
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
