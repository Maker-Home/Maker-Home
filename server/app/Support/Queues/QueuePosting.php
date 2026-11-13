<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\Queues\PostingMode;
use App\Support\Notifications\SharedPlace;

/**
 * Whether and where a queue posts to an admin channel (docs/design.md QUE-4, SLK-6): what it posts, and
 * the shared places it posts to, each at a message transport. Nothing personal goes to one (SLK-9).
 */
final readonly class QueuePosting
{
    /** The most shared places a queue posts to. */
    public const int MOST_PLACES = 10;

    /**
     * @param  PostingMode  $mode  What it posts.
     * @param  list<SharedPlace>  $places  Where, in the order they were chosen.
     */
    public function __construct(
        public PostingMode $mode,
        public array $places,
    ) {}

    /**
     * A queue that posts nothing, nowhere.
     */
    public static function none(): self
    {
        return new self(PostingMode::None, []);
    }
}
