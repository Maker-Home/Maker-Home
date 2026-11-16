<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Integrations\PluginFaultType;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PaymentFields;
use App\Support\Refusal;

/**
 * A payment plugin's own words, held before the fault record, the log, an alert or a stored call sees
 * them (docs/design.md LOG-3, PAY-1), on every call the core makes of it: the payment wrapper's and the
 * webhook receiver's alike. A refusal keeps its code, so a refusal given in time still says that nothing
 * was done; where any of its texts is not short plain words, or carries what could be a card's number,
 * its words are replaced by fixed ones and a fault is recorded. The message of a contract exception it
 * throws is replaced by fixed words when it is not such words.
 */
final readonly class PaymentPluginWords
{
    /** What the fault record says in place of a plugin's own words that are not held to be safe. */
    public const string HELD_BACK = 'Its own words were held back: they were not short plain text, or held what could be a card\'s number.';

    /** What a refusal whose words were held back says to the person who asked. */
    public const string REFUSED = 'The payment company refused this.';

    /**
     * @param  PluginFaults  $faults  Records a refusal whose words were held back.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     */
    public function __construct(
        private PluginFaults $faults,
        private InstalledPlugin $plugin,
    ) {}

    /**
     * Make a call of the plugin with its words held: what it answered, a refusal of it with fixed words
     * in place of its own where those were not plain, or the throw of a contract exception with fixed words
     * in place of a message that was not plain. Any other throw passes as it came.
     *
     * @param  string  $action  What it is asked to do, as `<capability>.<call>`.
     * @param  \Closure(): mixed  $call  The call.
     *
     * @throws PluginFailure|PluginTimedOut|PluginNonsense When the plugin threw one, with its message held.
     */
    public function call(string $action, \Closure $call): mixed
    {
        try {
            $answer = $call();
        } catch (PluginFailure|PluginTimedOut|PluginNonsense $thrown) {
            if (PaymentFields::isWords($thrown->getMessage())) {
                throw $thrown;
            }
            throw match (true) {
                $thrown instanceof PluginFailure => new PluginFailure(self::HELD_BACK),
                $thrown instanceof PluginTimedOut => new PluginTimedOut(self::HELD_BACK),
                default => new PluginNonsense(self::HELD_BACK),
            };
        }
        if ($answer instanceof Refusal && ! self::isPlainRefusal($answer)) {
            $this->faults->record($this->plugin, $action, PluginFaultType::Nonsense, 'It refused with code '.$answer->code->value.'. '.self::HELD_BACK);

            return new Refusal($answer->code, self::REFUSED, 'The plugin refused with code '.$answer->code->value.'. '.self::HELD_BACK);
        }

        return $answer;
    }

    /**
     * Whether every text of a plugin's own refusal is short plain words.
     *
     * @param  Refusal  $refusal  The refusal.
     */
    private static function isPlainRefusal(Refusal $refusal): bool
    {
        foreach ([$refusal->message, $refusal->devMessage, ...array_keys($refusal->fields), ...array_values($refusal->fields)] as $text) {
            if (! PaymentFields::isWords((string) $text)) {
                return false;
            }
        }

        return true;
    }
}
