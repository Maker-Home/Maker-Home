<?php

declare(strict_types=1);

namespace App\Support\IdentityChecks;

use App\Enums\IdentityChecks\IdentityDocumentKeep;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The setting the identity checks part declares (docs/design.md MEM-18, D114, SEC-35): what is kept of an
 * identity document that was checked, the record alone or an image as well. It starts at the record
 * alone, and a change holds from then on.
 */
final class IdentityCheckSettings
{
    /** What is kept of a document checked: one of {@see IdentityDocumentKeep}. */
    public const string DOCUMENT_KEEP = 'identityDocumentKeep';

    /**
     * The settings the part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::DOCUMENT_KEEP, SettingType::Text, IdentityDocumentKeep::Record->value)];
    }

    /**
     * What each setting must be beyond its type, by name.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        return [
            self::DOCUMENT_KEEP => static fn (string|int|bool|array $keep): ?string => is_string($keep) && IdentityDocumentKeep::tryFrom($keep) !== null
                ? null : 'What is kept of an identity document is record or image.',
        ];
    }
}
