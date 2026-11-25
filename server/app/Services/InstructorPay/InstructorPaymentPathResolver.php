<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\PathRecordResolver;
use App\Models\InstructorPay\InstructorPayment;

/**
 * Resolves `instructorPaymentId` in a path to its payment to an instructor (docs/design.md SEC-10): whether
 * the caller may reach it, as its instructor or by a role, is the permission function's, asked next, and
 * one the caller may not reach is answered as one that names nothing.
 */
final readonly class InstructorPaymentPathResolver implements PathRecordResolver
{
    /**
     * @param  InstructorPaymentReader  $reader  The payments.
     */
    public function __construct(private InstructorPaymentReader $reader) {}

    /**
     * The payment an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?InstructorPayment
    {
        return $this->reader->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function partOf(): ?string
    {
        return null;
    }
}
