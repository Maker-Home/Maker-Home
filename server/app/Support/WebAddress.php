<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Contract\DeclaresSchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use Uri\WhatWg\Url;

/**
 * The one rule for a web address a person is sent to by a link (docs/design.md CNT-7): a document that is a
 * link, and an event's links. An address is read by the parser the browsers follow, the WHATWG URL standard, so
 * the host checked here is the host a browser goes to: a backslash is a slash to a browser, and to this reader
 * too. It is taken only where it parses, its scheme is http or https, it names a host, it carries no user name and
 * no password, and it is at most {@see MAX} characters, as sent and as kept. It is kept and answered as the parser
 * writes it in ASCII, a host in another script written as its punycode. Nothing fetches it.
 */
final readonly class WebAddress implements DeclaresSchema, ValidationRule
{
    /** The longest address taken, in characters, as sent and as kept. */
    public const int MAX = 2_000;

    /** What a person reads when an address is refused. */
    public const string REFUSED = 'Enter a web address that starts with http:// or https://.';

    /**
     * What the contract's pattern holds of the rule: the scheme, http or https in any case, after the spaces and
     * control characters a browser drops from the start.
     */
    public const string PATTERN = '^[\\u0000-\\u0020]*[Hh][Tt][Tt][Pp][Ss]?:';

    /** The schemes taken. */
    private const array SCHEMES = ['http', 'https'];

    /**
     * Fail an address the rule does not take.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The address as sent; anything but text is refused.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_string($value) || self::read($value) === null) {
            $fail(self::REFUSED);
        }
    }

    /**
     * An address as it is kept: the parser's ASCII text of it; null where the rule does not take it.
     *
     * @param  string  $address  The address as sent.
     */
    public static function read(string $address): ?string
    {
        if (mb_strlen($address) > self::MAX) {
            return null;
        }
        $url = Url::parse($address);
        if ($url === null
            || ! in_array($url->getScheme(), self::SCHEMES, true)
            || ($url->getAsciiHost() ?? '') === ''
            || ($url->getUsername() ?? '') !== ''
            || ($url->getPassword() ?? '') !== '') {
            return null;
        }
        $kept = $url->toAsciiString();

        return strlen($kept) <= self::MAX ? $kept : null;
    }

    /**
     * An address as the contract writes it.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['type' => 'string', 'maxLength' => self::MAX, 'pattern' => self::PATTERN, 'description' => 'An http or https address with a host and no user name or password, read as a browser reads it.'];
    }
}
