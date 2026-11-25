<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginProblem;

/**
 * One problem with a plugin's settings on its page (docs/design.md INT-6), in the plugin's own words: what
 * cannot be done, and what to change. It names a setting, never its value, and never a key.
 */
final readonly class PluginProblemLine
{
    /**
     * @param  string  $title  What cannot be done, in plain words.
     * @param  string  $detail  Why, and what to change, and where, in plain words.
     * @param  ?\DateTimeInterface  $since  When the plugin last met it; null for none.
     */
    public function __construct(
        public string $title,
        public string $detail,
        public ?\DateTimeInterface $since,
    ) {}

    /**
     * The line of a problem.
     *
     * @param  PluginProblem  $problem  The problem.
     */
    public static function of(PluginProblem $problem): self
    {
        return new self($problem->title, $problem->detail, $problem->since);
    }
}
