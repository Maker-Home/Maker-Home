<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\NamedReadPathRecordResource;
use App\Http\Controllers\Api\Pricing\ReadTaxTable;
use App\Http\Resources\Pricing\TaxClass;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Pricing\TaxClassInPath;

/**
 * A tax class as the tax table's read gives it, built again under the locks setting a class takes
 * ({@see TaxTable::lockClassToSet()}), for the check of a write's `If-Match` (API-26, PAY-66):
 * the session's lock on its key, then its row, then what {@see ReadTaxTable} answers of it. A key no class has
 * yet names no record a caller drew, so setting it makes one and is asked no tag; nor is a caller without the
 * permission the read declares ({@see ReadPermission}).
 */
final readonly class TaxClassResource implements NamedReadPathRecordResource
{
    /** The path parameter that names a tax class. */
    public const string PARAMETER = 'taxClassKey';

    /**
     * @param  TaxTable  $table  The tax table, under its locks.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private TaxTable $table,
        private ReadPermission $reads,
    ) {}

    /**
     * The tax table's read, among whose classes a class is given.
     *
     * @return class-string
     */
    #[\Override]
    public function read(): string
    {
        return ReadTaxTable::class;
    }

    /**
     * Take the class's locks, and answer it as the tax table's read would; nothing for a key no class has.
     *
     * @param  ResolvedPath  $path  The path's records, the key among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \RuntimeException When another request setting the same session holds it past the wait.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?TaxClass
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof TaxClassInPath || ! $this->reads->isGranted($caller, ReadTaxTable::class)) {
            return null;
        }
        $class = $this->table->lockClassToSet($named->key);

        return $class === null ? null : TaxClass::of($class, $this->table->ratesOf($class));
    }
}
