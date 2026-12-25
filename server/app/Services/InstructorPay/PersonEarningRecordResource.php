<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\NamedReadPathRecordResource;
use App\Http\Controllers\Api\InstructorPay\ListPersonPersonEarnings;
use App\Http\Resources\InstructorPay\PersonEarning as PersonEarningResource;
use App\Models\InstructorPay\PersonEarning;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A person earning as a row of the lists gives it to the caller, built again under its
 * row's lock, for the check of an approval's or a correction's `If-Match`
 * (API-26, PAY-21): its session's row locked `FOR UPDATE` and then its own, the order an approval
 * and a correction take them in, and the row the person's list of lines gives, since a line has no read
 * of one. A caller who may not read the line, as the person's list asks, drew no version, and is asked
 * no tag.
 */
final readonly class PersonEarningRecordResource implements NamedReadPathRecordResource
{
    /** The path parameter that names a line. */
    public const string PARAMETER = 'personEarningId';

    /**
     * @param  PersonEarningResources  $resources  The list's row.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares for the line.
     */
    public function __construct(
        private PersonEarningResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * The person's list of lines, whose row is the line.
     *
     * @return class-string
     */
    #[\Override]
    public function read(): string
    {
        return ListPersonPersonEarnings::class;
    }

    /**
     * Lock the line the path names, after its class, and answer it as a row of the list; nothing where the
     * list would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the line among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?PersonEarningResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof PersonEarning || ! $this->reads->isGrantedFor($caller, ListPersonPersonEarnings::class, $named)) {
            return null;
        }
        Session::query()->whereKey($named->session_id)->lockForUpdate()->first();
        $locked = PersonEarning::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked instanceof PersonEarning ? $this->resources->one($locked) : null;
    }
}
