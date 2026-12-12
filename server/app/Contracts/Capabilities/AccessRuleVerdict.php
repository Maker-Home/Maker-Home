<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\AccessRuleDecision;
use App\Support\Stubs\RuleCalls;

/**
 * An access rule's answer (docs/design.md INT-10): allow, deny with a reason code of the rule's own, or no
 * opinion. A denial's code is 1 to {@see CODE_MAX_LENGTH} characters, a letter and then letters and
 * digits, and its words, for the log alone, are at most {@see WORDS_MAX_LENGTH} printable characters, with
 * no control character and no line break: a denial that
 * breaks either is nonsense ({@see PluginNonsense}). That a rule failed is said only by the rules' caller
 * ({@see self::failed()}, {@see RuleCalls::access()}).
 */
final readonly class AccessRuleVerdict
{
    /** The most characters of a denial's code. */
    public const int CODE_MAX_LENGTH = 64;

    /** The most characters of a denial's words. */
    public const int WORDS_MAX_LENGTH = 200;

    /**
     * @param  AccessRuleDecision  $outcome  What the rule answered.
     * @param  ?string  $code  The rule's reason code for a denial; null for any other answer.
     * @param  ?string  $words  Why, in words for the log, for a denial or a failure; null for any other answer.
     */
    private function __construct(
        public AccessRuleDecision $outcome,
        public ?string $code,
        public ?string $words,
    ) {}

    /**
     * The rule lets the person in, as far as it is concerned.
     */
    public static function allow(): self
    {
        return new self(AccessRuleDecision::Allow, null, null);
    }

    /**
     * The rule has nothing to say about this request.
     */
    public static function noOpinion(): self
    {
        return new self(AccessRuleDecision::NoOpinion, null, null);
    }

    /**
     * The rule keeps the person out.
     *
     * @param  string  $code  Its reason code: 1 to 64 characters, a letter and then letters and digits.
     * @param  string  $words  Why, in words for the log: at most 200 printable characters, no control character and no line break, never shown to the person.
     *
     * @throws PluginNonsense When the code or the words are not of that form.
     */
    public static function deny(string $code, string $words): self
    {
        if (! self::isCode($code)) {
            throw new PluginNonsense('An access rule denied with a reason code that is not a letter and then letters and digits, of at most '.self::CODE_MAX_LENGTH.' characters.');
        }
        if (mb_strlen($words) > self::WORDS_MAX_LENGTH) {
            throw new PluginNonsense('An access rule denied with words of more than '.self::WORDS_MAX_LENGTH.' characters.');
        }
        if (preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $words) !== 0) {
            throw new PluginNonsense('An access rule denied with words that hold a control character or a line break, or are not text.');
        }

        return new self(AccessRuleDecision::Deny, $code, $words);
    }

    /**
     * The rule failed, which counts as a denial. Given only by the rules' caller, for a rule that threw,
     * took too long, answered nonsense, changed the level of transactions or answered this itself.
     *
     * @param  string  $words  What failed, in words for the log: the plugin's name, never what it threw.
     */
    public static function failed(string $words): self
    {
        return new self(AccessRuleDecision::Failed, null, $words);
    }

    /**
     * Whether a reason code is of the form a denial's must be.
     *
     * @param  string  $code  The code.
     */
    public static function isCode(string $code): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9]{0,'.(self::CODE_MAX_LENGTH - 1).'}\z/', $code) === 1;
    }

    /**
     * Whether the rule failed.
     */
    public function isFailed(): bool
    {
        return $this->outcome === AccessRuleDecision::Failed;
    }
}
