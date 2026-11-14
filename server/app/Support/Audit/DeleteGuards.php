<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Services\Audit\AuditPath;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Model;

/**
 * What must hold before a record of a kind is deleted, asked by the audited delete itself
 * ({@see AuditPath::write()}), once the record's row is locked: so every delete is asked, a quiet one
 * with no model events among them, and what a guard counts cannot change under it. A part adds a guard
 * for the kinds of record it cares about; a guard refuses by throwing, and nothing is written.
 */
#[Singleton]
final class DeleteGuards
{
    /** @var array<string, list<Closure(Model): void>> */
    private array $guards = [];

    /**
     * Add a guard for one kind of record.
     *
     * @param  class-string  $kind  The kind of record, a model's class.
     * @param  Closure(Model): void  $guard  Throws when the record must not be deleted.
     */
    public function add(string $kind, Closure $guard): void
    {
        $this->guards[$kind][] = $guard;
    }

    /**
     * Ask every guard of a record's kind.
     *
     * @param  Model  $record  The record being deleted, its row locked.
     */
    public function check(Model $record): void
    {
        foreach ($this->guards[$record::class] ?? [] as $guard) {
            $guard($record);
        }
    }
}
