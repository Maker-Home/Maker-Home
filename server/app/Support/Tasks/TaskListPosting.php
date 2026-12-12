<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\Tasks\PostingMode;
use App\Support\Notifications\TransportDestination;

/**
 * Whether and where a task list posts to an admin channel (docs/design.md QUE-4, SLK-6): what it posts, and
 * the destinations it posts to, each at a message transport. Nothing personal goes to one (SLK-9).
 */
final readonly class TaskListPosting
{
    /** The most destinations a task list posts to. */
    public const int MOST_DESTINATIONS = 10;

    /**
     * @param  PostingMode  $mode  What it posts.
     * @param  list<TransportDestination>  $destinations  Where, in the order they were chosen.
     */
    public function __construct(
        public PostingMode $mode,
        public array $destinations,
    ) {}

    /**
     * A task list that posts nothing, nowhere.
     */
    public static function none(): self
    {
        return new self(PostingMode::None, []);
    }
}
