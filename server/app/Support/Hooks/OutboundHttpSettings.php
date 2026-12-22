<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use Closure;

/**
 * The settings of calls out (docs/design.md SEC-65): how long a call may take, how large an answer may
 * be, and the host names a person has named as allowed to resolve to a private address, such as a
 * listener on the building's own network. The list starts empty, so nothing private is reached until
 * someone names it on purpose.
 */
final class OutboundHttpSettings
{
    /** The seconds a call may take, connecting included. */
    public const string TIMEOUT_SECONDS = 'outboundHttpTimeoutSeconds';

    /**
     * The most seconds the setting may give: well inside the worker's own time limit for a job (60) and
     * the queue's retry_after, with the name lookups that run before the call, so a call is never
     * killed part way, nor taken by a second worker while the first still sends.
     */
    public const int MOST_TIMEOUT_SECONDS = 30;

    /** The seconds until the setting is changed. */
    public const int DEFAULT_TIMEOUT_SECONDS = 10;

    /** The most bytes a body sent or an answer received may have. */
    public const string MAX_BYTES = 'outboundHttpMaxBytes';

    /** The bytes until the setting is changed: one mebibyte. */
    public const int DEFAULT_MAX_BYTES = 1_048_576;

    /** The host names allowed to resolve to a private, loopback or link-local address: a list of text. */
    public const string PRIVATE_HOSTS = 'outboundHttpPrivateHosts';

    /**
     * Every setting of calls out, as it is declared.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::TIMEOUT_SECONDS, SettingType::Integer, self::DEFAULT_TIMEOUT_SECONDS),
            new SettingDeclaration(self::MAX_BYTES, SettingType::Integer, self::DEFAULT_MAX_BYTES),
            new SettingDeclaration(self::PRIVATE_HOSTS, SettingType::Structured, [], itemType: SettingType::Text),
        ];
    }

    /**
     * The check of the time limit: a whole number of seconds from 1 to {@see MOST_TIMEOUT_SECONDS}.
     *
     * @return Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function timeoutCheck(): Closure
    {
        return static fn (string|int|bool|array $value): ?string => is_int($value) && $value >= 1 && $value <= self::MOST_TIMEOUT_SECONDS
            ? null : 'This setting is a whole number of seconds from 1 to '.self::MOST_TIMEOUT_SECONDS.'.';
    }

    /**
     * The check of the list of private hosts: a list of host names, each written in lower case.
     *
     * @return Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function privateHostsCheck(): Closure
    {
        return static function (string|int|bool|array $value): ?string {
            if (! is_array($value) || ! array_is_list($value)) {
                return 'This setting is a list of host names.';
            }
            foreach ($value as $host) {
                if (! is_string($host) || preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) !== 1) {
                    return 'Each host is a host name in lower case, such as listener.example.org.';
                }
            }

            return null;
        };
    }
}
