<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What a plugin did with a press of one of its actions (INT-6): one sentence, in its words, which the
 * page shows as its notice.
 */
final readonly class PluginActionDone
{
    /** The most characters the sentence has. */
    public const int MESSAGE_MAX_LENGTH = 200;

    /**
     * @param  string  $message  What was done, in plain words.
     *
     * @throws PluginNonsense When it is empty or too long.
     */
    public function __construct(
        public string $message,
    ) {
        PluginPageLimits::requireWords($message, self::MESSAGE_MAX_LENGTH, 'sentence of what was done');
    }
}
