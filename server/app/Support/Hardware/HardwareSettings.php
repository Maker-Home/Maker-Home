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
 * hardware is in use (added and not retired), and it turns itself off in the change that revokes the last
 * working key of legacy hardware, and in the change that retires the last piece of it in use.
 *
 * `legacyHardwareServerAddress` is where legacy hardware reaches this server over plain HTTP, which the
 * server sends to a piece with its key (HW-4): empty to start, or an address that begins `http://`, with no
 * path, query or fragment.
 */
final readonly class HardwareSettings
{
    /** Whether legacy hardware may call over plain HTTP. */
    public const string PLAIN_HTTP_ENABLED = 'legacyHardwarePlainHttpEnabled';

    /** The address at which legacy hardware reaches this server over plain HTTP. */
    public const string SERVER_ADDRESS = 'legacyHardwareServerAddress';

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
            new SettingDeclaration(self::SERVER_ADDRESS, SettingType::Text, ''),
        ];
    }

    /**
     * The check of the setting: it is turned on only while legacy hardware is in use, so a piece is added
     * before it is set up by a key sent to it (HW-4). Turning it off is always taken.
     *
     * @param  Closure(): bool  $inUse  Whether legacy hardware is in use now.
     * @return Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function plainHttpCheck(Closure $inUse): Closure
    {
        return static fn (string|int|bool|array $value): ?string => $value === true && ! $inUse()
            ? 'You can\'t turn this on until a piece of legacy hardware is added.'
            : null;
    }

    /** The most bytes the server's address for legacy hardware may have: what a piece keeps of it. */
    public const int SERVER_ADDRESS_MOST = 63;

    /**
     * The check of the server's address for legacy hardware: empty, or `http://`, a host of letters, digits,
     * dots and hyphens, and a port where one is given, with nothing after them but one slash, at most
     * {@see SERVER_ADDRESS_MOST} bytes.
     *
     * @return Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function serverAddressCheck(): Closure
    {
        return static function (string|int|bool|array $value): ?string {
            if ($value === '') {
                return null;
            }
            $taken = is_string($value) && strlen($value) <= self::SERVER_ADDRESS_MOST
                && preg_match('~^http://[A-Za-z0-9.-]+(:[0-9]{1,5})?/?$~D', $value) === 1;

            return $taken ? null : 'Enter an address that begins http://, such as http://192.0.2.5:8193, with nothing after the host and port, at most 63 characters.';
        };
    }
}
