<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Services\Permissions\PersonMentions;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * The visibility classes of each person's fields that one request's caller sees, kept for that caller
 * while their answer is worked out and written ({@see ResponseWriter}): an answer that names one person many
 * times, as a list of a person's own records does, asks the permission function once for that person, so
 * a page is written in a fixed number of statements. What an operation asked of a person a record mentions
 * before its answer is written ({@see PersonMentions}) is kept here too, so the answer does not ask it
 * again. Whether the caller holds a permission for a record, or for every record, which a
 * field shown with one asks ({@see ShownWith}), is kept the same way, so a page whose every row carries
 * such fields asks once for each permission. What is kept is the caller's own: a caller is one
 * request's, and what one caller sees never serves another. It is emptied before and after a record is
 * written outside an answer, which may come before the operation changes what the caller sees.
 */
final class VisibleClasses
{
    /** @var \WeakMap<Caller, array<string, list<VisibilityClass>>> By the caller, then the person's public id. */
    private \WeakMap $kept;

    /** @var \WeakMap<Caller, array<string, bool>> By the caller, then the record and the permission, or, for every record, the question and the permission. */
    private \WeakMap $held;

    /**
     * Nothing kept yet.
     */
    public function __construct()
    {
        $this->kept = new \WeakMap;
        $this->held = new \WeakMap;
    }

    /**
     * Forget everything kept, for every caller.
     */
    public function forget(): void
    {
        $this->kept = new \WeakMap;
        $this->held = new \WeakMap;
    }

    /**
     * The classes the caller sees of one person, worked out by `$work` the first time for this caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @param  Closure(): list<VisibilityClass>  $work  Asks the permission function.
     * @return list<VisibilityClass>
     */
    public function of(Caller $caller, PublicId $personId, Closure $work): array
    {
        $kept = $this->kept[$caller] ?? [];
        if (! array_key_exists($personId->value, $kept)) {
            $kept[$personId->value] = $work();
            $this->kept[$caller] = $kept;
        }

        return $kept[$personId->value];
    }

    /**
     * The classes the caller sees of one person, where they were worked out already for this caller; null where
     * they were not.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return ?list<VisibilityClass>
     */
    public function known(Caller $caller, PublicId $personId): ?array
    {
        return ($this->kept[$caller] ?? [])[$personId->value] ?? null;
    }

    /**
     * Whether the caller holds a permission for one record, worked out by `$work` the first time for this
     * caller: a page of rows that name one record, as a roster's rows name its session, asks once.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  object  $record  The record: a model by its type and key, anything else by itself.
     * @param  Permission  $permission  The permission.
     * @param  Closure(): bool  $work  Asks the permission function.
     */
    public function holds(Caller $caller, object $record, Permission $permission, Closure $work): bool
    {
        $key = ($record instanceof Model ? $record::class.':'.(string) $record->getKey() : 'object:'.spl_object_id($record)).':'.$permission->value;
        $held = $this->held[$caller] ?? [];
        if (! array_key_exists($key, $held)) {
            $held[$key] = $work();
            $this->held[$caller] = $held;
        }

        return $held[$key];
    }

    /**
     * Whether the caller holds a permission for every record, worked out by `$work` the first time for this
     * caller: a page of rows that each carry fields shown with it asks once. The question that stamps a use
     * and the one that stamps nothing are kept apart, so a field that counts as a use is never answered by
     * an earlier question that stamped nothing, and the stamping question is asked, and stamps, once.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  bool  $countsAsUse  Whether `$work` is the question that stamps a use.
     * @param  Closure(): bool  $work  Asks the permission function.
     */
    public function holdsForEvery(Caller $caller, Permission $permission, bool $countsAsUse, Closure $work): bool
    {
        $key = ($countsAsUse ? 'every:' : 'everyUnstamped:').$permission->value;
        $held = $this->held[$caller] ?? [];
        if (! array_key_exists($key, $held)) {
            $held[$key] = $work();
            $this->held[$caller] = $held;
        }

        return $held[$key];
    }
}
