<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Tasks\PostingMode;
use App\Http\Resources\Messages\SharedPlace;
use App\Support\Tasks\TaskListPosting as Posting;

/**
 * Whether and where a task list posts to an admin channel, as the API gives it (docs/design.md QUE-4).
 */
final readonly class TaskListPosting
{
    /**
     * @param  PostingMode  $mode  What it posts.
     * @param  list<SharedPlace>  $sharedPlaces  Where.
     */
    public function __construct(
        public PostingMode $mode,
        public array $sharedPlaces,
    ) {}

    /**
     * The answer for a task list's posting.
     *
     * @param  Posting  $posting  The posting.
     */
    public static function of(Posting $posting): self
    {
        return new self($posting->mode, array_map(SharedPlace::of(...), $posting->places));
    }
}
