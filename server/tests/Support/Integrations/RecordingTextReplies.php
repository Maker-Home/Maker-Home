<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\TextReplies;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The core's taker of replies to texts, in memory, as its contract says: a stop taken twice at one
 * number has no further effect, and each is answered with fixed words; and it can be told to refuse, as
 * the core does when it cannot take one now.
 */
final class RecordingTextReplies implements TextReplies
{
    /** The words a stop is answered with. */
    public const string STOP_WORDS = 'You will get no more texts.';

    /** The words a request for help is answered with. */
    public const string HELP_WORDS = 'Reply STOP to stop these texts.';

    /** @var list<string> The numbers stopped, each once. */
    public array $stopped = [];

    /** @var list<string> The numbers that asked for help, in order. */
    public array $helped = [];

    /** How many times it was handed a stop, repeats included. */
    public int $stopsHanded = 0;

    /** Whether it refuses every reply. */
    public bool $refusing = false;

    /**
     * Take a stop.
     *
     * @param  string  $from  The number.
     */
    #[\Override]
    public function stop(string $from): string|Refusal
    {
        $this->stopsHanded++;
        if ($this->refusing) {
            return self::refused();
        }
        if (! in_array($from, $this->stopped, true)) {
            $this->stopped[] = $from;
        }

        return self::STOP_WORDS;
    }

    /**
     * Take a request for help.
     *
     * @param  string  $from  The number.
     */
    #[\Override]
    public function help(string $from): string|Refusal
    {
        if ($this->refusing) {
            return self::refused();
        }
        $this->helped[] = $from;

        return self::HELP_WORDS;
    }

    /**
     * What it has taken, as something to compare.
     */
    public function effects(): string
    {
        return 'stopped:'.implode(',', $this->stopped).';helped:'.count($this->helped);
    }

    /**
     * The refusal of a reply it cannot take now.
     */
    private static function refused(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Replies to texts cannot be taken now.', 'The test refuses replies.');
    }
}
