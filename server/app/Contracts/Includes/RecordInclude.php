<?php

declare(strict_types=1);

namespace App\Contracts\Includes;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Services\Includes\RecordIncludes;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * One include of a record's read (docs/design.md API-25, R577, R578, P12): a part of the record that a
 * client asks for by name and that is answered beside the record. It declares itself as an operation
 * does, and the part that keeps its records adds it to {@see RecordIncludes} from its own
 * service provider, so the read names no other part.
 *
 * An include is one of two types. A list is the first page of a list that has an operation of its own,
 * in that operation's answer and order, which continues it with the page's `nextCursor`. An object is
 * one resource, given whole. It reads and never writes: whatever it wrote is rolled back.
 */
interface RecordInclude
{
    /**
     * Its name, which a caller sends in `include`.
     */
    public function name(): RecordIncludeName;

    /**
     * The permissions that give it, asked of the caller for the record, either one answering: for a list, its
     * list's own, the every-record key first and its mine twin where a relationship gives it; none for a list that
     * is public, which its read's own gate and {@see GrantedToSome} decide.
     *
     * @return list<Permission>
     */
    public function permissions(): array;

    /**
     * The reauthentication it asks: none, or a recent one. Never a reauthentication for each call, which the layer
     * claims before the read's code runs.
     */
    public function reauthentication(): Reauthentication;

    /**
     * The scopes of a person's token that include it: for a list, its list's own; none for a public one, which asks
     * no scope.
     *
     * @return list<TokenScope>
     */
    public function scopes(): array;

    /**
     * For an include of a person, the private class of that person a caller must be shown to be given it, as
     * the list that continues it names that class of the person its path names; null where it names none.
     * A caller not shown the class is not given it, nor told it may be: the read's own gate, or the
     * permission, already decides the rest.
     */
    public function getVisibilityClass(): ?VisibilityClass;

    /**
     * The most statements {@see resolve()} runs, whatever the record holds.
     *
     * @return positive-int
     */
    public function statements(): int;

    /**
     * For a list, the operation id of the list that continues it; null for an object.
     */
    public function getListOperationId(): ?string;

    /**
     * For a list, how many items its first page holds, from 1 to 200; null for an object.
     */
    public function size(): ?int;

    /**
     * For an object, the resource class it answers; null for a list.
     *
     * @return ?class-string
     */
    public function resource(): ?string;

    /**
     * What it gives for a record, read and never written: the first page of its list, or its object.
     *
     * @param  object  $record  The record its read answers, which the caller may read.
     * @param  Caller  $caller  Who is calling, who holds its permission for the record.
     * @return object The page or the resource; a {@see Refusal} where it cannot be given, which leaves it out.
     */
    public function resolve(object $record, Caller $caller): object;
}
