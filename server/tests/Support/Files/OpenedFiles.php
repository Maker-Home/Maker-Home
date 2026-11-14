<?php

declare(strict_types=1);

namespace Tests\Support\Files;

/**
 * What the jobs a test pushed read out of the files they opened, by file id, or the code of the refusal
 * they were answered with.
 */
final class OpenedFiles
{
    /** @var array<string, string> What each job read, by file id. */
    public array $read = [];
}
