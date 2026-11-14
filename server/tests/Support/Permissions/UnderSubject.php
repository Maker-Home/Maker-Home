<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\ScopedRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * A record that says it is under one record, as a case's charge is under its case.
 */
final readonly class UnderSubject implements ScopedRecord
{
    /**
     * @param  Model  $subject  The record it is under.
     */
    public function __construct(private Model $subject) {}

    /**
     * Whether the subject is the one it is under.
     *
     * @param  Model  $subject  The record a token was issued for.
     */
    #[\Override]
    public function isUnder(Model $subject): bool
    {
        return $this->subject->is($subject);
    }
}
