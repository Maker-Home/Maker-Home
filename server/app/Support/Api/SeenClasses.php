<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\PublicId;
use Closure;

/**
 * The visibility classes of each person's fields that one answer's caller sees, kept while that answer
 * is written ({@see AnswerWriter}): an answer that names one person many times, as a list of a person's
 * own records does, asks the permission function once for that person, so a page is written in a fixed
 * number of statements. It is emptied as each answer starts.
 */
final class SeenClasses
{
    /** @var array<string, list<VisibilityClass>> By the person's public id. */
    private array $kept = [];

    /**
     * Forget what was kept: a new answer starts.
     */
    public function forget(): void
    {
        $this->kept = [];
    }

    /**
     * The classes the caller sees of one person, worked out by `$work` the first time in this answer.
     *
     * @param  PublicId  $personId  The person.
     * @param  Closure(): list<VisibilityClass>  $work  Asks the permission function.
     * @return list<VisibilityClass>
     */
    public function of(PublicId $personId, Closure $work): array
    {
        return $this->kept[$personId->value] ??= $work();
    }
}
