<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

/**
 * The queue the sign-in pages push their jobs onto (docs/design.md SEC-16, MEM-21): the job queue's
 * default queue, which the worker drains; a test gives a queue of its own, so that its worker takes
 * only its own jobs.
 */
final readonly class SignInPagesQueue
{
    /**
     * @param  string  $name  The queue's name.
     */
    public function __construct(public string $name = 'default') {}
}
