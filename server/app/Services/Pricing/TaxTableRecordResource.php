<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Pricing\ReadTaxTable;
use App\Http\Resources\Pricing\TaxTable as TaxTableResource;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Pricing\LineTypeInPath;

/**
 * The tax table as its read gives it, built again under the lock a placing of the type of line the write's
 * path names is made under ({@see TaxTable::lockTypeToPlace()}), for the check of a write's `If-Match`
 * (docs/design.md API-26, PAY-66): a type of line is answered only within the table, the one record that
 * names it, so the table is answered under its type, `taxTable`. Nothing to a caller without the permission the
 * read declares ({@see ReadPermission}).
 */
final readonly class TaxTableRecordResource implements PathRecordResource
{
    /** The name the table is answered under. */
    public const string NAME = 'taxTable';

    /** The path parameter that names a type of line. */
    private const string LINE_TYPE = 'lineType';

    /**
     * @param  TaxTable  $table  The tax table, under its locks.
     * @param  TaxTableResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private TaxTable $table,
        private TaxTableResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Take the lock of the type the path names, where it names one, and answer the table as its read would.
     *
     * @param  ResolvedPath  $path  The path's records, the type among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \RuntimeException When another request placing the same type holds it past the wait.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?TaxTableResource
    {
        if (! $this->reads->isGranted($caller, ReadTaxTable::class)) {
            return null;
        }
        $type = $path->records[self::LINE_TYPE] ?? null;
        if ($type instanceof LineTypeInPath) {
            $this->table->lockTypeToPlace($type->type);
        }

        return $this->resources->whole();
    }
}
