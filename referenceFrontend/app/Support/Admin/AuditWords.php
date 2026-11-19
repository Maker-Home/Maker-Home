<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\AuditEntryType;

/**
 * The words of the audit trail (docs/design.md AUD-7): each type of entry in an admin's words, which the
 * list's bar offers as its choices and each entry's badge reads. A type a newer server sends that this
 * frontend does not know is read as its key in words ({@see Words::of()}).
 */
final class AuditWords
{
    /**
     * A type of audit entry.
     *
     * @param  AuditEntryType|string  $type  The type, as the API answers it.
     */
    public static function entryType(AuditEntryType|string $type): string
    {
        return match ($type) {
            AuditEntryType::Change => 'Change',
            AuditEntryType::SensitiveRead => 'Sensitive details viewed',
            AuditEntryType::SignIn => 'Sign-in',
            AuditEntryType::Security => 'Security alert',
            default => Words::of($type),
        };
    }

    /**
     * Every type of audit entry, by the value the address holds, in its words.
     *
     * @return array<string, string>
     */
    public static function entryTypes(): array
    {
        $types = [];
        foreach (AuditEntryType::cases() as $type) {
            $types[$type->value] = self::entryType($type);
        }

        return $types;
    }
}
