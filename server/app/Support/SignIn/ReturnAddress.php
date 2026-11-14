<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Support\Contract\DeclaresSchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The one rule for a client's return address (docs/design.md API-14, R62), where a client is registered
 * and where it is changed: an `https` address with a host, no fragment and no user part, whose host is
 * not a loopback IP address.
 *
 * The OAuth library compares a registered address exactly, but for a loopback IP address it ignores the
 * port, so such an address is never registered: then every address the authorization address accepts is
 * one registered exactly. A host name is compared like any other, `localhost` names included.
 */
final readonly class ReturnAddress implements DeclaresSchema, ValidationRule
{
    /** What the contract's pattern holds of the rule: https, a host, no user part and no fragment. */
    public const string PATTERN = '^https://[^/?#@]+(?:[/?][^#]*)?$';

    /**
     * Fail an address the rule does not allow.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<mixed>|null  $value  The address as sent.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        $refused = is_string($value) ? self::refusal($value) : 'A return address is text.';
        if ($refused !== null) {
            $fail($refused);
        }
    }

    /**
     * Why an address is not allowed; null when it is.
     *
     * @param  string  $address  The address as sent.
     */
    public static function refusal(string $address): ?string
    {
        $parts = parse_url($address);
        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || ($parts['host'] ?? '') === '') {
            return 'A return address is an https address with a host.';
        }
        if (str_contains($address, '#')) {
            return 'A return address has no fragment.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'A return address has no user part.';
        }
        if (self::isLoopbackIp($parts['host'])) {
            return 'A return address is not a loopback IP address, which would be matched whatever its port.';
        }

        return null;
    }

    /**
     * A return address as the contract writes it.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['type' => 'string', 'format' => 'uri', 'pattern' => self::PATTERN, 'description' => 'An https address with a host, no user part and no fragment, whose host is not a loopback IP address.'];
    }

    /**
     * Whether a host is a loopback IP address: any of 127.0.0.0/8, `::1`, or IPv4 loopback written as IPv6.
     *
     * @param  string  $host  The host, an IPv6 address in its brackets.
     */
    private static function isLoopbackIp(string $host): bool
    {
        $ip = trim($host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            if ($packed === inet_pton('::1')) {
                return true;
            }
            if (! str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
                return false;
            }
            $packed = substr($packed, 12);
        }

        return $packed[0] === "\x7f";
    }
}
