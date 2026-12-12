<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentMethodType;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PaymentFields;

/**
 * A saved payment method as a payment plugin gives it (docs/design.md PAY-1, PAY-3): the payment company's
 * token, which charges it later, and the hints a person recognises it by. It is never a card number, a
 * security code or a bank account number: the token is the payment company's, and the one number kept is the
 * last four digits. The core keeps the token encrypted, and no dump, log or JSON of the value shows it:
 * the logger writes an object as its JSON, so both say `(hidden)` in its place.
 */
final readonly class SavedPaymentMethod implements \JsonSerializable
{
    /** The most characters a token has. */
    public const int TOKEN_MAX_LENGTH = 500;

    /** The most characters a brand has. */
    public const int BRAND_MAX_LENGTH = 40;

    /**
     * @param  string  $token  The payment company's token for the method.
     * @param  PaymentMethodType  $type  What it draws on.
     * @param  ?string  $brand  Its brand as the payment company names it, such as the card's network.
     * @param  ?string  $lastFour  The last four digits of its number.
     * @param  ?int  $expiryMonth  The month it expires, 1 to 12; with its year, or neither.
     * @param  ?int  $expiryYear  The year it expires, in four digits.
     *
     * @throws PluginNonsense When the token is empty, too long or a card number, or a hint is not of its shape.
     */
    public function __construct(
        #[\SensitiveParameter] public string $token,
        public PaymentMethodType $type,
        public ?string $brand = null,
        public ?string $lastFour = null,
        public ?int $expiryMonth = null,
        public ?int $expiryYear = null,
    ) {
        if (! self::isToken($token)) {
            throw new PluginNonsense('A saved method\'s token has 1 to '.self::TOKEN_MAX_LENGTH.' printable characters, no space and no card number.');
        }
        if ($brand !== null && (! PaymentFields::isWords($brand) || mb_strlen($brand) > self::BRAND_MAX_LENGTH || preg_match('/\d{5,}/', $brand) === 1)) {
            throw new PluginNonsense('A saved method\'s brand is a short name.');
        }
        if ($lastFour !== null && preg_match('/^\d{4}\z/', $lastFour) !== 1) {
            throw new PluginNonsense('A saved method\'s hint is its last four digits and nothing more.');
        }
        if (($expiryMonth === null) !== ($expiryYear === null)
            || ($expiryMonth !== null && ($expiryMonth < 1 || $expiryMonth > 12))
            || ($expiryYear !== null && ($expiryYear < 1000 || $expiryYear > 9999))) {
            throw new PluginNonsense('A saved method expires in a month from 1 to 12 of a four-digit year, or is given no expiry.');
        }
    }

    /**
     * Whether a text can be a saved method's token: 1 to {@see TOKEN_MAX_LENGTH} printable characters, no
     * space, and no card number. The core holds a token it sends to one, so a card number is never sent
     * as a token.
     *
     * @param  string  $token  The text.
     */
    public static function isToken(#[\SensitiveParameter] string $token): bool
    {
        return $token !== '' && strlen($token) <= self::TOKEN_MAX_LENGTH && preg_match('/[\x00-\x20\x7F]/', $token) !== 1
            && ! PaymentCardDigits::otherText()->holds($token);
    }

    /**
     * The same method with its token hidden, for a dump or a log: the token is a credential at its payment company.
     *
     * @return array<string, string|int|null>
     */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /**
     * The same method with its token hidden, as JSON and as the logger writes it.
     *
     * @return array<string, string|int|null>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['token' => '(hidden)', 'type' => $this->type->value, 'brand' => $this->brand, 'lastFour' => $this->lastFour, 'expiryMonth' => $this->expiryMonth, 'expiryYear' => $this->expiryYear];
    }
}
