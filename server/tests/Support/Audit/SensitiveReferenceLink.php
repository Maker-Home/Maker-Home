<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Enums\AuditClass;

/**
 * The link record with its reference to a thing declared sensitive: a column no name may be read through.
 */
final class SensitiveReferenceLink extends AuditedLink
{
    /**
     * The link's classes, with the reference to a thing sensitive.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return ['audited_thing_id' => AuditClass::Sensitive] + parent::auditClasses();
    }
}
