<?php

declare(strict_types=1);

namespace App\Contracts\Tasks;

use App\Services\Tasks\TaskListSummaries;
use App\Support\Tasks\TaskListDeclaration;

/**
 * A task list's own daily summary, which its declaration may name ({@see TaskListDeclaration}) and which is
 * posted in place of the plain line of the task list's name and count (docs/design.md QUE-4, SLK-6, SLK-9).
 * {@see TaskListSummaries} asks it, once a day for each place the task list posts its summary to, for its notice
 * and the values of that day's post, and adds the link to the task list's page as `link`.
 *
 * The values are worked out when they are asked for and nothing is stored for them (P6). They name
 * nobody: a post goes to a shared place, where a person's payment state is never posted (SLK-9).
 */
interface TaskListSummary
{
    /**
     * The key of its notice in the catalogue of notifications: a post to a shared place, sent by the
     * daily summary and caused by no hook, whose wording may name `link`.
     */
    public function notificationKey(): string;

    /**
     * The values of the post of a day; null when there is nothing to say, and then nothing is posted.
     *
     * @param  string  $date  The day of the post, `Y-m-d` in the organization's time zone.
     * @return ?array<string, string> Each value by the name its notice's wording gives it, `link` aside.
     */
    public function getValues(string $date): ?array;
}
