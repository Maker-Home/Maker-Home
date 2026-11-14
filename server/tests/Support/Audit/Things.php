<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

/**
 * Makes the audit tests' records by saving a new model, as a service would.
 */
final class Things
{
    /**
     * Save a new audited thing.
     *
     * @param  array<string, mixed>  $attributes  Its columns.
     */
    public static function create(array $attributes): AuditedThing
    {
        $thing = new AuditedThing($attributes);
        $thing->save();

        return $thing;
    }

    /**
     * Load a stored thing afresh, as another caller would, with only the columns asked for.
     *
     * @param  int  $id  Its row key.
     * @param  list<string>  $columns  The columns loaded.
     */
    public static function find(int $id, array $columns = ['*']): AuditedThing
    {
        return (new AuditedThing)->newQuery()->select($columns)->findOrFail($id);
    }

    /**
     * Save a new thing whose model leaves a column undeclared.
     *
     * @param  array<string, mixed>  $attributes  Its columns.
     */
    public static function createUndeclared(array $attributes): UndeclaredThing
    {
        $thing = new UndeclaredThing($attributes);
        $thing->save();

        return $thing;
    }

    /**
     * Save a new link.
     *
     * @param  array<string, mixed>  $attributes  Its columns.
     */
    public static function link(array $attributes): AuditedLink
    {
        $link = new AuditedLink($attributes);
        $link->save();

        return $link;
    }

    /**
     * Save a new link whose model leaves its references undeclared.
     *
     * @param  array<string, mixed>  $attributes  Its columns.
     */
    public static function unreferencedLink(array $attributes): UnreferencedLink
    {
        $link = new UnreferencedLink($attributes);
        $link->save();

        return $link;
    }

    /**
     * Save a new note.
     *
     * @param  array<string, mixed>  $attributes  Its columns.
     */
    public static function note(array $attributes): AuditedNote
    {
        $note = new AuditedNote($attributes);
        $note->save();

        return $note;
    }
}
