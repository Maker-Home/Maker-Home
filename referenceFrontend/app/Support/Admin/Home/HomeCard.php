<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

/**
 * One card of the admin's home under Needs Attention (docs/design.md QUE-1, D262): how many wait, what
 * they are, a second line, and where they are worked. A card leads nowhere where its page cannot be
 * opened here, as for a task list a newer server lists.
 */
final readonly class HomeCard
{
    /**
     * @param  string  $key  What the card is of, for its test id: a task list's key, or `setUp`.
     * @param  int  $count  How many wait.
     * @param  string  $title  What they are.
     * @param  string  $line  The second line.
     * @param  ?string  $href  Where they are worked; null where it leads nowhere.
     */
    public function __construct(
        public string $key,
        public int $count,
        public string $title,
        public string $line,
        public ?string $href,
    ) {}
}
