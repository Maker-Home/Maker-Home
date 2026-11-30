<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use Closure;

/**
 * The hardware part's settings (docs/design.md OPS-16, SEC-68).
 *
 * `legacyHardwarePlainHttpEnabled` lets legacy hardware, which cannot speak HTTPS, call over plain HTTP,
 * for three calls and no other. This is not secure, it is known not to be, and it is kept only until the
 * legacy hardware is removed. It is off until someone turns it on, it is refused on while no legacy
 * hardware is left, and it turns itself off in the change that leaves none.
 */
final readonly class HardwareSettings
{
    /** Whether legacy hardware may call over plain HTTP. */
    public const string PLAIN_HTTP_ENABLED = 'legacyHardwarePlainHttpEnabled';

    /**
     * The lock that puts a writer of the setting and the revoke of a legacy piece's key one after the other,
     * taken before the setting's check and before the question whether any legacy hardware is left.
     */
    public const string LEGACY_LOCK = 'hardware.legacyPlainHttp';

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PLAIN_HTTP_ENABLED, SettingType::Boolean, false),
        ];
    }

    /**
     * The check of the setting: it is turned on only while legacy hardware is left. Turning it off is
     * always taken.
     *
     * @param  Closure(): bool  $left  Whether legacy hardware is left now.
     * @return Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function plainHttpCheck(Closure $left): Closure
    {
        return static fn (string|int|bool|array $value): ?string => $value === true && ! $left()
            ? 'You can\'t turn this on until a piece of legacy hardware is set up.'
            : null;
    }
}
