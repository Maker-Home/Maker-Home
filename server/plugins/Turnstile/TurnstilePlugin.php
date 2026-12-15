<?php

declare(strict_types=1);

namespace Plugins\Turnstile;

use App\Contracts\Capabilities\Challenge;
use App\Contracts\Capabilities\ChallengeAnswer;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ChallengeRequest;
use App\Contracts\Capabilities\ChallengeVerdict;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SelfTestResult;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ChallengeForm;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The check in front of a public sign-in step and a public paying page, by Cloudflare Turnstile
 * (docs/design.md SEC-12, SEC-15).
 * Every fact of Cloudflare's here is from its own pages on client-side rendering and server-side
 * validation; what is still to confirm is listed in the comment of its sandbox test.
 *
 * A challenge keeps nothing. It is a fresh random id of 22 letters and digits, and what the page needs to
 * draw the widget by Cloudflare's explicit rendering: the address of Cloudflare's script for it, the class
 * of the element the widget is drawn into, the function that draws a widget into an element and the one
 * that removes it, and the widget's options by Cloudflare's own names: the site key, the action, which is
 * the type of form the check is drawn on ({@see ChallengeForm}), and the id itself as the widget's custom
 * data. The widget gives the page a token,
 * and Cloudflare's answer about it carries the action and the custom data back, so the token is bound to
 * the id with no store.
 *
 * An answer is checked with one call to Cloudflare, with the secret key, the caller's address and a fresh
 * idempotency key. It passes only where Cloudflare says it succeeded, its custom data is the id answered
 * and its action is the type of form the answer was sent from, and it says when it was solved, not longer ago than a token
 * lasts. Cloudflare takes a token once, so an answer passes once. A token Cloudflare refuses, expired or
 * used, or one for another check or another form, is a verdict that did not pass. Cloudflare out of
 * reach, failing, or refusing the secret key is `unavailable`, logged for an admin with Cloudflare's code
 * alone. Neither the token nor the secret reaches the log, a refusal, a verdict or a fault.
 */
final readonly class TurnstilePlugin implements ChallengeInterface
{
    /** The address of Cloudflare's script for explicit rendering, which a page loads from Cloudflare itself. */
    public const string SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

    /** The class of the element the widget is drawn into; not Cloudflare's own class, which explicit rendering leaves off. */
    public const string WIDGET_CLASS = 'turnstile-widget';

    /** The function of Cloudflare's script that draws a widget into an element and answers the widget's id. */
    public const string RENDER_FUNCTION = 'turnstile.render';

    /** The function of Cloudflare's script that removes a widget by its id. */
    public const string REMOVE_FUNCTION = 'turnstile.remove';

    /** What a challenge's id looks like, as {@see issue()} makes it. */
    public const string CHALLENGE_ID = '/^[A-Za-z0-9]{22}$/';

    /** The letters a challenge's id is drawn from. */
    private const string ID_LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    /** How many letters a challenge's id has. */
    private const int ID_LENGTH = 22;

    /** The longest token Cloudflare gives. */
    public const int TOKEN_MAX_LENGTH = 2048;

    /** How long a token lasts, in seconds, with a minute more for clocks that differ. */
    public const int TOKEN_SECONDS = 360;

    /** Cloudflare's codes that refuse the secret key: the plugin's settings are wrong, not the person. */
    private const array SECRET_REFUSED = ['missing-input-secret', 'invalid-input-secret'];

    /** Cloudflare's codes for its own failure, or for a request it could not read. */
    private const array CLOUDFLARE_FAILED = ['internal-error', 'bad-request'];

    /** Cloudflare's codes for a token that is not good: not one, expired, or used already. */
    private const array TOKEN_REFUSED = ['invalid-input-response', 'timeout-or-duplicate', 'missing-input-response'];

    /** The token the self test sends, which is no real token: that Cloudflare then checks the secret key and refuses the token alone is to confirm. */
    public const string SELF_TEST_TOKEN = 'selfTestOfTheSecretKey';

    /** How long an alert of the same type is held back after one is logged, in seconds. */
    private const int ALERT_SECONDS = 900;

    /**
     * @param  PluginContext  $context  Its settings and its memory.
     * @param  TurnstileApi  $api  Cloudflare's check of an answer.
     * @param  ClockInterface  $clock  How long ago a token was solved.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PluginContext $context,
        private TurnstileApi $api,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Send Cloudflare a token that is no real one, which changes nothing, and say whether Cloudflare took
     * the key: that Cloudflare checks the key before the token is to confirm.
     *
     * @throws PluginTimedOut When Cloudflare cannot be reached in time.
     * @throws PluginFailure When Cloudflare's answer is larger than the plugin takes.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        $settings = TurnstileSettings::read($this->context->settings);
        $missing = $settings->showingRefusal() ?? $settings->checkingRefusal();
        if ($missing !== null) {
            return new SelfTestResult(false, 'Cloudflare cannot be asked yet. '.$missing->message);
        }
        [$status, $answer] = $this->api->verify(['secret' => (string) $settings->secretKey, 'response' => self::SELF_TEST_TOKEN]);
        $codes = self::codesOf($answer);
        if (array_intersect($codes, self::SECRET_REFUSED) !== []) {
            return new SelfTestResult(false, 'Cloudflare refused the secret key. Copy the secret key of the widget whose site key is set.');
        }
        if ($answer === null || ! is_bool($answer['success'] ?? null)) {
            return new SelfTestResult(false, "Cloudflare answered with status {$status}, which is not what its documentation gives.");
        }

        return new SelfTestResult(true, 'Cloudflare took the secret key.');
    }

    /**
     * Issue a challenge: a fresh id, and what the page needs to draw the widget. Nothing is kept.
     *
     * @param  ChallengeRequest  $request  The type of form, which is the widget's action, and the caller.
     * @return Challenge|Refusal A refusal with code `unavailable` while a key is not set.
     */
    #[\Override]
    public function issue(ChallengeRequest $request): Challenge|Refusal
    {
        $settings = TurnstileSettings::read($this->context->settings);
        $missing = $settings->showingRefusal() ?? $settings->checkingRefusal();
        if ($missing !== null) {
            return $missing;
        }
        $id = '';
        for ($at = 0; $at < self::ID_LENGTH; $at++) {
            $id .= self::ID_LETTERS[random_int(0, strlen(self::ID_LETTERS) - 1)];
        }

        return new Challenge($id, [
            'scriptUrl' => self::SCRIPT_URL,
            'widgetClass' => self::WIDGET_CLASS,
            'renderFunction' => self::RENDER_FUNCTION,
            'removeFunction' => self::REMOVE_FUNCTION,
            'sitekey' => (string) $settings->siteKey,
            'action' => $request->form->value,
            'cData' => $id,
        ]);
    }

    /**
     * Check an answer with Cloudflare.
     *
     * @param  ChallengeAnswer  $answer  The challenge's id, the token the widget gave, the caller's address and the type of form.
     * @return ChallengeVerdict|Refusal A refusal with code `unavailable` while the secret key is not set, and
     *                                  when Cloudflare cannot be reached, fails, or refuses the secret key.
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] ChallengeAnswer $answer): ChallengeVerdict|Refusal
    {
        $settings = TurnstileSettings::read($this->context->settings);
        $missing = $settings->checkingRefusal();
        if ($missing !== null) {
            $this->alert('settings', 'The Turnstile plugin has no secret key set, so no answer can be checked');

            return $missing;
        }
        if (preg_match(self::CHALLENGE_ID, $answer->challengeId) !== 1) {
            return new ChallengeVerdict(false, 'The answer is for a check this plugin did not show.');
        }
        $token = $answer->response;
        if ($token === '' || strlen($token) > self::TOKEN_MAX_LENGTH || preg_match('/[^\x21-\x7E]/', $token) === 1) {
            return new ChallengeVerdict(false, 'The answer is not one Cloudflare gives.');
        }
        $fields = ['secret' => (string) $settings->secretKey, 'response' => $token, 'idempotency_key' => self::idempotencyKey()];
        if (filter_var($answer->callerAddress, FILTER_VALIDATE_IP) !== false) {
            $fields['remoteip'] = $answer->callerAddress;
        }
        try {
            [$status, $body] = $this->api->verify($fields);
        } catch (PluginTimedOut|PluginFailure) {
            $this->alert('unreachable', 'Cloudflare could not be reached to check an answer, so no public sign-in or payment that asks a check can go on');

            return self::unavailable('Cloudflare could not be reached to check the answer.');
        }

        return $this->verdictOf($status, $body, $answer->challengeId, $answer->form);
    }

    /**
     * What Cloudflare's answer about a token means.
     *
     * @param  int  $status  The answer's status.
     * @param  ?array<array-key, mixed>  $body  Its body, where it is JSON.
     * @param  string  $challengeId  The id the answer was sent for.
     * @param  ChallengeForm  $form  The type of form the answer was sent from, which must be the widget's action.
     */
    private function verdictOf(int $status, ?array $body, string $challengeId, ChallengeForm $form): ChallengeVerdict|Refusal
    {
        $codes = self::codesOf($body);
        $secret = array_values(array_intersect($codes, self::SECRET_REFUSED));
        if ($secret !== []) {
            $this->alert('secretRefused', 'Cloudflare refused the Turnstile plugin\'s secret key, so no answer can be checked', ['errorCode' => $secret[0]]);

            return self::unavailable('Cloudflare refused the secret key. Check it on the plugin\'s settings.');
        }
        $failed = array_values(array_intersect($codes, self::CLOUDFLARE_FAILED));
        $success = $body['success'] ?? null;
        if ($status >= 500 || ! is_bool($success) || $failed !== [] || ($success && $status !== 200)) {
            $this->alert('failed', 'Cloudflare did not check an answer', ['status' => (string) $status, 'errorCode' => $failed[0] ?? null]);

            return self::unavailable('Cloudflare did not check the answer just now.');
        }
        if (! $success) {
            return new ChallengeVerdict(false, array_intersect($codes, self::TOKEN_REFUSED) === []
                ? 'Cloudflare did not pass the answer.'
                : 'Cloudflare did not pass the answer: it is not one, it expired, or it was used already.');
        }
        if (($body['cdata'] ?? null) !== $challengeId) {
            return new ChallengeVerdict(false, 'The answer was given for another check.');
        }
        if (($body['action'] ?? null) !== $form->value) {
            return new ChallengeVerdict(false, 'The answer was given on another form.');
        }
        $solved = is_string($body['challenge_ts'] ?? null) ? date_create_immutable($body['challenge_ts']) : false;
        if ($solved === false) {
            return new ChallengeVerdict(false, 'Cloudflare did not say when the answer was solved.');
        }
        if ($this->clock->now()->getTimestamp() - $solved->getTimestamp() > self::TOKEN_SECONDS) {
            return new ChallengeVerdict(false, 'The answer was solved too long ago.');
        }

        return new ChallengeVerdict(true);
    }

    /**
     * Cloudflare's error codes in an answer, those of their form alone.
     *
     * @param  ?array<array-key, mixed>  $body  The answer's body, where it is JSON.
     * @return list<string>
     */
    private static function codesOf(?array $body): array
    {
        $given = $body['error-codes'] ?? [];
        $codes = [];
        foreach (is_array($given) ? $given : [] as $code) {
            if (is_string($code) && preg_match('/^[a-z-]{1,40}$/', $code) === 1) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * A fresh idempotency key for one check, a version 4 UUID, as Cloudflare asks it.
     */
    private static function idempotencyKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Log an error for an admin, at most once in {@see ALERT_SECONDS} for one type.
     *
     * @param  string  $type  The type, the key it is held back under.
     * @param  string  $message  The line, which carries nothing of an answer.
     * @param  array<string, string|null>  $context  What else the line names: Cloudflare's code or status, never a token or a key.
     */
    private function alert(string $type, string $message, array $context = []): void
    {
        if ($this->context->cache->claim('alert:'.$type, self::ALERT_SECONDS)) {
            $this->log->error($message, ['plugin' => $this->context->name, ...$context]);
        }
    }

    /**
     * The refusal of an answer that cannot be checked now.
     *
     * @param  string  $why  Why, for an admin; nothing of Cloudflare's own words.
     */
    private static function unavailable(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The challenge plugin could not check the answer now.');
    }
}
