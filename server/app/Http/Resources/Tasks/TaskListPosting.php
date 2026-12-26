<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Tasks\PostingMode;
use App\Http\Resources\Messages\TransportDestination;
use App\Support\Contract\Example;
use App\Support\Tasks\TaskListPosting as Posting;

/**
 * Whether and where a task list posts to an admin channel, as the API gives it (QUE-4).
 */
#[Example(['mode' => 'none'])]
final readonly class TaskListPosting
{
    /**
     * @param  PostingMode  $mode  What it posts.
     * @param  list<TransportDestination>  $destinations  Where.
     */
    public function __construct(
        public PostingMode $mode,
        public array $destinations,
    ) {}

    /**
     * The answer for a task list's posting.
     *
     * @param  Posting  $posting  The posting.
     */
    public static function of(Posting $posting): self
    {
        return new self($posting->mode, array_map(TransportDestination::of(...), $posting->destinations));
    }
}
