<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * The visibility classes of each person's fields that one answer's caller sees, kept while that answer
 * is written ({@see AnswerWriter}): an answer that names one person many times, as a list of a person's
 * own records does, asks the permission function once for that person, so a page is written in a fixed
 * number of statements. Whether the caller holds a permission for a record, which a field shown with one
 * asks ({@see ShownWith}), is kept the same way. It is emptied as each answer starts.
 */
final class SeenClasses
{
    /** @var array<string, list<VisibilityClass>> By the person's public id. */
    private array $kept = [];

    /** @var array<string, bool> Whether the caller holds a permission for a record, by the record and the permission. */
    private array $held = [];

    /**
     * Forget what was kept: a new answer starts.
     */
    public function forget(): void
    {
        $this->kept = [];
        $this->held = [];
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

    /**
     * Whether the caller holds a permission for one record, worked out by `$work` the first time in this
     * answer: a page of rows that name one record, as a roster's rows name its event, asks once.
     *
     * @param  object  $record  The record: a model by its type and key, anything else by itself.
     * @param  Permission  $permission  The permission.
     * @param  Closure(): bool  $work  Asks the permission function.
     */
    public function holds(object $record, Permission $permission, Closure $work): bool
    {
        $key = ($record instanceof Model ? $record::class.':'.(string) $record->getKey() : 'object:'.spl_object_id($record)).':'.$permission->value;

        return $this->held[$key] ??= $work();
    }
}
