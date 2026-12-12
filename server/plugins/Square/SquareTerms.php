<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;
use App\Support\Money\Currencies;
use App\Support\Money\Rounding;
use Square\Exceptions\SquareApiException;
use Square\Types\Card as SquareCard;
use Square\Types\Currency;
use Square\Types\Error as SquareError;
use Square\Types\Money as SquareMoney;
use Square\Types\Payment as SquarePayment;
use Square\Types\PaymentRefund as SquareRefund;

/**
 * Square's objects in the system's own terms (docs/design.md section 8.2, PAY-21), as its API reference
 * gives them and its SDK reads them into its types, or as a notification carries them: a payment's `status` (`APPROVED`, `PENDING`, `COMPLETED`, `CANCELED`, `FAILED`) and the
 * error codes that say why one failed; a refund's (`PENDING`, `COMPLETED`, `REJECTED`, `FAILED`); a card
 * on file; an amount, which Square writes as `amount` with `currency`, and in the payouts API with
 * `currency_code`; and a moment in RFC 3339.
 *
 * Every payment is made to complete at once, so one that is only approved has taken nothing yet and is
 * read as pending. Each of Square's codes for a declined card maps to exactly one of the four reasons.
 * A code of the payer's method that is not on the lists is "try again later", which never asks a payer
 * for a new card on a guess; any other failure is a payment company fault. A refund Square failed or rejected
 * says no code, and the same refund may be made later, so it is "try again later" too; one of more than
 * is left of its payment never works. A saved method's token is the customer's id and the card's id
 * together, since a card on file is charged only with its customer.
 *
 * Square keeps 40 characters of a payment's `reference_id`, and the system's own reference may be
 * longer, so a longer one is sent as its digest ({@see squareReference()}), which is found again by the
 * same digest and is never read back as the system's own reference.
 */
final class SquareTerms
{
    /** What joins a customer's id and a card's id in a saved method's token. */
    public const string TOKEN_SEPARATOR = '|';

    /** The most characters Square keeps of a payment's reference_id. */
    public const int REFERENCE_MAX_LENGTH = 40;

    /** What a digest sent in place of a reference longer than Square keeps begins with: a mark no reference of the system's holds. */
    private const string DIGEST_MARK = '~';

    /** The code Square refuses a refund of more than is left of its payment with. */
    public const string REFUND_PAST_WHAT_IS_LEFT = 'REFUND_AMOUNT_INVALID';

    /**
     * The codes Square refuses a refund with that it will never make: more than is left of the payment, a
     * payment too old to refund, one under dispute, and a refund the card's bank declined.
     */
    public const array REFUND_NEVER_WORKS = [self::REFUND_PAST_WHAT_IS_LEFT, 'PAYMENT_NOT_REFUNDABLE', 'PAYMENT_NOT_REFUNDABLE_DUE_TO_DISPUTE', 'REFUND_DECLINED'];

    /** What the mark a card on file of this plugin's carries as its reference_id begins with. */
    private const string CARD_MARK = 'mh-';

    /** The codes that say the payer's entry cannot be used: a token that ran out or was used already. */
    public const array ENTRY_UNUSABLE = ['CARD_TOKEN_EXPIRED', 'CARD_TOKEN_USED', 'SOURCE_USED', 'SOURCE_EXPIRED'];

    /** The codes for which the same charge may work later. */
    private const array TRY_AGAIN_LATER = ['INSUFFICIENT_FUNDS', 'TRANSACTION_LIMIT', 'GENERIC_DECLINE', 'CARD_DECLINED'];

    /** The codes for which the payer must act first. */
    private const array PAYER_MUST_ACT = [
        'CARD_DECLINED_CALL_ISSUER', 'CARD_DECLINED_VERIFICATION_REQUIRED', 'CARD_EXPIRED', 'CVV_FAILURE', 'VERIFY_CVV_FAILURE',
        'ADDRESS_VERIFICATION_FAILURE', 'VERIFY_AVS_FAILURE', 'VOICE_FAILURE', 'INVALID_PIN', 'MISSING_PIN', 'ALLOWABLE_PIN_TRIES_EXCEEDED',
        'EXPIRATION_FAILURE', 'BAD_EXPIRATION', 'INVALID_EXPIRATION', 'INVALID_EXPIRATION_YEAR', 'INVALID_EXPIRATION_DATE',
    ];

    /** The codes for which the method will never work. */
    private const array NEVER_WORKS = [
        'INVALID_CARD', 'INVALID_CARD_DATA', 'INVALID_ENCRYPTED_CARD', 'PAN_FAILURE', 'UNSUPPORTED_CARD_BRAND', 'CARD_NOT_SUPPORTED',
        'CARDHOLDER_INSUFFICIENT_PERMISSIONS', 'CHIP_INSERTION_REQUIRED', 'CARD_PRESENCE_REQUIRED', 'MANUALLY_ENTERED_PAYMENT_NOT_SUPPORTED',
        'UNSUPPORTED_ENTRY_METHOD', 'CARD_MISMATCH', 'CURRENCY_MISMATCH', 'BUYER_REFUSED_PAYMENT', 'INVALID_ACCOUNT', 'REFUND_DECLINED',
    ];

    /** The codes that are the payment company's own failing, whatever their category. */
    private const array COMPANY_FAULT = ['PAYMENT_LIMIT_EXCEEDED', 'CARD_PROCESSING_NOT_ENABLED', 'TEMPORARY_ERROR'];

    /**
     * The key Square is called under for one step of a request: made from the system's key and the step,
     * the same each time, and short enough for Square, which takes 45 characters at most.
     *
     * @param  string  $step  The step, such as payment or card.
     * @param  string  $key  The system's idempotency key.
     */
    public static function key(string $step, string $key): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $step."\n".$key, true)), '+/', '-_'), '=');
    }

    /**
     * The system's reference as Square keeps it on a payment and a customer: the reference itself where
     * Square keeps it whole, and otherwise the mark and as much of its digest as fills Square's 40
     * characters, the same each time.
     *
     * @param  string  $reference  The system's own id.
     */
    public static function squareReference(string $reference): string
    {
        if (strlen($reference) <= self::REFERENCE_MAX_LENGTH) {
            return $reference;
        }
        $digest = rtrim(strtr(base64_encode(hash('sha256', $reference, true)), '+/', '-_'), '=');

        return self::DIGEST_MARK.substr($digest, 0, self::REFERENCE_MAX_LENGTH - strlen(self::DIGEST_MARK));
    }

    /**
     * Whether a reference_id a payment carries is the digest this plugin sends in place of a reference
     * longer than Square keeps ({@see squareReference()}): its mark first, which no reference of the
     * system's holds.
     *
     * @param  ?string  $reference  The reference_id, as Square keeps it.
     */
    public static function isDigest(?string $reference): bool
    {
        return $reference !== null && str_starts_with($reference, self::DIGEST_MARK);
    }

    /**
     * The mark a card this plugin saves carries as its `reference_id`, by which a notification of a card
     * is known to be of one this application saved and not of one saved at the register: made from the
     * application and the card's customer, the same each time, so it is read again with no call and no
     * memory.
     *
     * @param  string  $applicationId  The application's id.
     * @param  string  $customerId  The card's customer.
     */
    public static function cardMark(string $applicationId, string $customerId): string
    {
        return self::CARD_MARK.substr(rtrim(strtr(base64_encode(hash('sha256', "card\n".$applicationId."\n".$customerId, true)), '+/', '-_'), '='), 0, 40);
    }

    /**
     * Whether a card on file is one this plugin's application saved: it carries the mark made from the
     * application and its customer.
     *
     * @param  SquareCard|array<array-key, mixed>  $card  The card, as Square's SDK reads it or a notification carries it.
     * @param  ?string  $applicationId  The application's id in the settings.
     */
    public static function ownCard(SquareCard|array $card, ?string $applicationId): bool
    {
        $customer = $card instanceof SquareCard ? self::filled($card->getCustomerId()) : self::text($card, 'customer_id');
        $mark = $card instanceof SquareCard ? self::filled($card->getReferenceId()) : self::text($card, 'reference_id');

        return $applicationId !== null && $customer !== null && $mark !== null && hash_equals(self::cardMark($applicationId, $customer), $mark);
    }

    /**
     * One part of a whole shared among several by their weights, in whole minor units: each part but the
     * last is its weight's share rounded toward nothing, and the last is what is left, so the parts add up
     * to the whole exactly. With no weight above nothing, the last takes it all. It is not the one allocation:
     * the whole may be below nothing and the last may weigh nothing, and each payment is read in by itself,
     * so its share stays what earlier readings recorded (docs/codingStandards.md, Database and data).
     *
     * @param  Money  $whole  The whole, such as an order's tax.
     * @param  list<int>  $weights  The weights, such as each payment's amount, in their order.
     * @param  int  $at  The place of the part asked for in that order.
     */
    public static function share(Money $whole, array $weights, int $at): Money
    {
        $last = count($weights) - 1;
        $sum = array_sum(array_map(static fn (int $weight): int => max(0, $weight), $weights));
        if ($at < 0 || $at > $last) {
            throw new \LogicException('A share is asked of a place among the weights.');
        }
        if ($sum === 0) {
            return $at === $last ? $whole : new Money(0, $whole->currency);
        }
        // Toward nothing: down for a whole above nothing, up for one below it.
        $rounding = $whole->amount < 0 ? Rounding::Ceiling : Rounding::Floor;
        $part = static fn (int $place): Money => $whole->fraction(max(0, $weights[$place]), $sum, $rounding);
        if ($at < $last) {
            return $part($at);
        }
        $left = $whole;
        for ($place = 0; $place < $last; $place++) {
            $left = $left->minus($part($place));
        }

        return $left;
    }

    /**
     * An amount as Square's SDK takes it, in a currency of the SDK's list, which is ISO 4217's.
     *
     * @param  Money  $money  The amount.
     *
     * @throws \ValueError When its currency is not one Square names.
     */
    public static function squareMoney(Money $money): SquareMoney
    {
        return new SquareMoney(['amount' => $money->amount, 'currency' => Currency::from($money->currency)->value]);
    }

    /**
     * An amount as Square's SDK reads it; null where it is missing or not of its form.
     *
     * @param  ?SquareMoney  $money  The amount.
     */
    public static function moneyOf(?SquareMoney $money): ?Money
    {
        // The payouts API names the currency `currency_code`, which the SDK's type keeps beside its own fields.
        return $money === null ? null : self::money(['amount' => $money->getAmount(), 'currency' => $money->getCurrency() ?? ($money->getAdditionalProperties()['currency_code'] ?? null)]);
    }

    /**
     * An amount as a payment form shows it: in major units, with as many decimals as its currency has.
     *
     * @param  Money  $money  The amount.
     */
    public static function amountText(Money $money): string
    {
        $decimals = Currencies::decimals($money->currency);
        // The digits of the minor units, at least one before the point, so the point is placed by counting.
        $digits = str_pad((string) abs($money->amount), $decimals + 1, '0', STR_PAD_LEFT);
        $sign = $money->amount < 0 ? '-' : '';

        return $decimals === 0 ? $sign.$digits : $sign.substr($digits, 0, -$decimals).'.'.substr($digits, -$decimals);
    }

    /**
     * An amount as Square writes it; null where it is missing or not of its form.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The object: amount with currency, or with currency_code.
     */
    public static function money(mixed $value): ?Money
    {
        if (! is_array($value) || ! is_int($value['amount'] ?? null)) {
            return null;
        }
        $currency = $value['currency'] ?? $value['currency_code'] ?? null;

        return is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) === 1 ? new Money($value['amount'], $currency) : null;
    }

    /**
     * A moment as Square writes it, RFC 3339; null where it is missing or not of that form.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The text.
     */
    public static function time(mixed $value): ?\DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * A moment as Square takes it in a query.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public static function timeText(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * Text of an object's field; null where it is missing, empty or not text.
     *
     * @param  array<array-key, mixed>  $object  The object.
     * @param  string  $field  The field.
     */
    public static function text(array $object, string $field): ?string
    {
        $value = $object[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * An object of an object, by its field; an empty one where it is missing.
     *
     * @param  array<array-key, mixed>  $object  The object.
     * @param  string  $field  The field.
     * @return array<array-key, mixed>
     */
    public static function part(array $object, string $field): array
    {
        $value = $object[$field] ?? null;

        return is_array($value) ? $value : [];
    }

    /**
     * The codes of a list of Square's errors.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $errors  The list, as an answer or a payment's card details carry it, of objects or of the SDK's errors.
     * @return list<string>
     */
    public static function errorCodes(mixed $errors): array
    {
        $codes = [];
        foreach (is_array($errors) ? $errors : [] as $error) {
            $code = match (true) {
                $error instanceof SquareError => $error->getCode(),
                is_array($error) => $error['code'] ?? null,
                default => null,
            };
            if (is_string($code) && preg_match('/^[A-Z0-9_]{1,80}$/', $code) === 1) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Why a charge failed, from Square's codes: the first that a list names; a payment company fault where
     * none is the payer's method's.
     *
     * @param  list<string>  $codes  The codes.
     * @param  bool  $ofMethod  Whether Square said the error is of the payer's method.
     */
    public static function reasonOf(array $codes, bool $ofMethod): PaymentFailureReason
    {
        foreach ($codes as $code) {
            $reason = match (true) {
                in_array($code, self::TRY_AGAIN_LATER, true) => PaymentFailureReason::TryAgainLater,
                in_array($code, self::PAYER_MUST_ACT, true) => PaymentFailureReason::PayerMustAct,
                in_array($code, self::NEVER_WORKS, true) => PaymentFailureReason::NeverWorks,
                in_array($code, self::COMPANY_FAULT, true) => PaymentFailureReason::CompanyFault,
                default => null,
            };
            if ($reason !== null) {
                return $reason;
            }
        }

        return $ofMethod ? PaymentFailureReason::TryAgainLater : PaymentFailureReason::CompanyFault;
    }

    /**
     * Where a payment stands, by its status; null for a status Square does not document.
     *
     * @param  ?string  $status  The payment's status.
     */
    public static function paymentOutcome(?string $status): ?PaymentOutcome
    {
        return match ($status) {
            'COMPLETED' => PaymentOutcome::Succeeded,
            'APPROVED', 'PENDING' => PaymentOutcome::Pending,
            'FAILED', 'CANCELED' => PaymentOutcome::Failed,
            default => null,
        };
    }

    /**
     * Why a payment failed, from the errors its card details carry, or the answer's.
     *
     * @param  array<array-key, mixed>  $payment  The payment.
     * @param  list<string>  $answerCodes  The codes of the answer it came in, if any.
     */
    public static function paymentReason(array $payment, array $answerCodes = []): PaymentFailureReason
    {
        $codes = [...self::errorCodes(self::part($payment, 'card_details')['errors'] ?? null), ...$answerCodes];

        return self::reasonOf($codes, $codes !== []);
    }

    /**
     * A payment as a charge, under the system's own reference for it.
     *
     * @param  SquarePayment  $payment  The payment, as Square's SDK reads it.
     * @param  string  $reference  The system's own id for the charge.
     * @param  \DateTimeImmutable  $now  The time now, for a payment that does not say when.
     * @param  list<string>  $answerCodes  The codes of the answer it came in, if any.
     *
     * @throws PluginNonsense When it is not a payment of the form Square documents.
     */
    public static function charge(SquarePayment $payment, string $reference, \DateTimeImmutable $now, array $answerCodes = []): PaymentCharge
    {
        $id = self::filled($payment->getId());
        $status = self::filled($payment->getStatus());
        $outcome = self::paymentOutcome($status);
        $amount = self::moneyOf($payment->getAmountMoney());
        if ($id === null || $outcome === null || $amount === null) {
            throw new PluginNonsense('Square\'s payment does not carry its id, a status it documents and its amount.');
        }
        $codes = [...self::errorCodes($payment->getCardDetails()?->getErrors()), ...$answerCodes];
        $reason = $outcome === PaymentOutcome::Failed ? self::reasonOf($codes, $codes !== []) : null;
        $at = self::time($payment->getUpdatedAt()) ?? self::time($payment->getCreatedAt()) ?? $now;

        return new PaymentCharge($reference, $id, $outcome, $reason, $amount, $at, true, $codes[0] ?? $status);
    }

    /**
     * A refund in the system's terms.
     *
     * @param  SquareRefund  $refund  The refund, as Square's SDK reads it.
     * @param  string  $reference  The system's own id for the refund.
     * @param  \DateTimeImmutable  $now  The time now, for a refund that does not say when.
     *
     * @throws PluginNonsense When it is not a refund of the form Square documents.
     */
    public static function refund(SquareRefund $refund, string $reference, \DateTimeImmutable $now): PaymentRefund
    {
        $id = self::filled($refund->getId());
        $outcome = self::refundOutcome(self::filled($refund->getStatus()));
        $amount = self::moneyOf($refund->getAmountMoney());
        if ($id === null || $outcome === null || $amount === null) {
            throw new PluginNonsense('Square\'s refund does not carry its id, a status it documents and its amount.');
        }
        // Square documents no errors on a refund; the SDK keeps any it carries beside the fields it reads.
        $reason = $outcome === PaymentOutcome::Failed ? self::reasonOf(self::errorCodes($refund->getAdditionalProperties()['errors'] ?? null), true) : null;

        return new PaymentRefund($reference, $id, $outcome, $reason, $amount, self::time($refund->getUpdatedAt()) ?? self::time($refund->getCreatedAt()) ?? $now);
    }

    /**
     * Why a refund Square failed or rejected failed: by a code it carries, and otherwise "try again later",
     * since Square gives none and the same refund may be made later.
     *
     * @param  array<array-key, mixed>  $refund  The refund, as Square gives it.
     */
    public static function refundReason(array $refund): PaymentFailureReason
    {
        return self::reasonOf(self::errorCodes($refund['errors'] ?? null), true);
    }

    /**
     * Where a refund stands, by its status; null for a status Square does not document.
     *
     * @param  ?string  $status  The refund's status.
     */
    public static function refundOutcome(?string $status): ?PaymentOutcome
    {
        return match ($status) {
            'COMPLETED' => PaymentOutcome::Succeeded,
            'PENDING' => PaymentOutcome::Pending,
            'REJECTED', 'FAILED' => PaymentOutcome::Failed,
            default => null,
        };
    }

    /**
     * Where a dispute stands, by its state; null for a state Square does not document. An inquiry closed
     * with no chargeback leaves the money where it was, as a dispute won does; one the seller accepted
     * gives it back, as one lost does.
     *
     * @param  ?string  $state  The dispute's state.
     */
    public static function disputeStatus(?string $state): ?PaymentDisputeState
    {
        return match ($state) {
            'INQUIRY_EVIDENCE_REQUIRED', 'INQUIRY_PROCESSING', 'EVIDENCE_REQUIRED', 'PROCESSING' => PaymentDisputeState::Opened,
            'WON', 'INQUIRY_CLOSED' => PaymentDisputeState::Won,
            'LOST', 'ACCEPTED' => PaymentDisputeState::Lost,
            default => null,
        };
    }

    /**
     * A card on file as a saved method, with its hints.
     *
     * @param  SquareCard|array<array-key, mixed>  $card  The card, as Square's SDK reads it or a notification carries it.
     * @param  ?string  $customerId  Its customer, where the card does not name one.
     *
     * @throws PluginNonsense When it is not a card of the form Square documents.
     */
    public static function method(SquareCard|array $card, ?string $customerId = null): SavedPaymentMethod
    {
        if ($card instanceof SquareCard) {
            $card = ['id' => $card->getId(), 'customer_id' => $card->getCustomerId(), 'card_brand' => $card->getCardBrand(), 'last_4' => $card->getLast4(), 'exp_month' => $card->getExpMonth(), 'exp_year' => $card->getExpYear()];
        }
        $id = self::text($card, 'id');
        $customer = self::text($card, 'customer_id') ?? $customerId;
        if ($id === null || $customer === null || str_contains($id.$customer, self::TOKEN_SEPARATOR)) {
            throw new PluginNonsense('Square\'s card on file does not name itself and its customer.');
        }
        $brand = self::text($card, 'card_brand');
        $lastFour = self::text($card, 'last_4');
        $month = $card['exp_month'] ?? null;
        $year = $card['exp_year'] ?? null;
        $expires = is_int($month) && is_int($year) && $month >= 1 && $month <= 12 && $year >= 1000 && $year <= 9999;

        return new SavedPaymentMethod(
            self::token($customer, $id),
            PaymentMethodType::Card,
            $brand === null || preg_match('/^[A-Z_]{1,40}$/', $brand) !== 1 ? null : ucwords(strtolower(str_replace('_', ' ', $brand))),
            $lastFour !== null && preg_match('/^\d{4}$/', $lastFour) === 1 ? $lastFour : null,
            $expires ? $month : null,
            $expires ? $year : null,
        );
    }

    /**
     * A saved method's token, from its customer and its card.
     *
     * @param  string  $customerId  The customer's id.
     * @param  string  $cardId  The card's id.
     */
    public static function token(string $customerId, string $cardId): string
    {
        return $customerId.self::TOKEN_SEPARATOR.$cardId;
    }

    /**
     * The customer and the card a token names; null for a token this plugin did not give.
     *
     * @param  string  $token  The token.
     * @return ?array{0: string, 1: string}
     */
    public static function tokenParts(#[\SensitiveParameter] string $token): ?array
    {
        $parts = explode(self::TOKEN_SEPARATOR, $token);
        if (count($parts) !== 2 || preg_match('/^[A-Za-z0-9_-]{1,191}$/', $parts[0]) !== 1 || preg_match('/^[A-Za-z0-9:_-]{1,191}$/', $parts[1]) !== 1) {
            return null;
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * Whether a payment was made through this plugin's application: Square names the application
     * that took each payment, and a register's is another.
     *
     * @param  SquarePayment|array<array-key, mixed>  $payment  The payment, as Square's SDK reads it or a notification carries it.
     * @param  ?string  $applicationId  The application's id in the settings.
     */
    public static function ownPayment(SquarePayment|array $payment, ?string $applicationId): bool
    {
        $application = $payment instanceof SquarePayment ? self::filled($payment->getApplicationDetails()?->getApplicationId()) : self::text(self::part($payment, 'application_details'), 'application_id');

        return $applicationId !== null && $application === $applicationId;
    }

    /**
     * The system's own reference a payment carries, for one this plugin made; null otherwise.
     *
     * @param  SquarePayment|array<array-key, mixed>  $payment  The payment, as Square's SDK reads it or a notification carries it.
     * @param  ?string  $applicationId  The application's id in the settings.
     */
    public static function ownReference(SquarePayment|array $payment, ?string $applicationId): ?string
    {
        $reference = $payment instanceof SquarePayment ? self::filled($payment->getReferenceId()) : self::text($payment, 'reference_id');

        return $reference !== null && self::ownPayment($payment, $applicationId) && PaymentFields::isReference($reference) ? $reference : null;
    }

    /**
     * A text the SDK read that is set and not empty, else null, as {@see text()} reads one of an object.
     *
     * @param  ?string  $value  The text.
     */
    public static function filled(?string $value): ?string
    {
        return $value === null || $value === '' ? null : $value;
    }

    /**
     * Whether an id Square gave, or one the system holds of Square's, is of the form Square's ids take, so
     * it can stand in an address: letters, digits and the few marks Square's ids carry.
     *
     * @param  ?string  $id  The id.
     */
    public static function isId(?string $id): bool
    {
        return $id !== null && preg_match('/^[A-Za-z0-9:_-]{1,255}$/', $id) === 1;
    }

    /**
     * The codes of the errors an answer Square refused names, in order.
     *
     * @param  SquareApiException  $refused  The SDK's exception, which carries the answer.
     * @return list<string>
     */
    public static function refusedCodes(SquareApiException $refused): array
    {
        return self::errorCodes($refused->getErrors());
    }

    /**
     * Whether any error an answer Square refused names is of a category.
     *
     * @param  SquareApiException  $refused  The SDK's exception, which carries the answer.
     * @param  string  $category  The category, such as PAYMENT_METHOD_ERROR.
     */
    public static function refusedWith(SquareApiException $refused, string $category): bool
    {
        foreach ($refused->getErrors() as $error) {
            if ($error->getCategory() === $category) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Square answered that something was not found, and named, as the error's `field`, one of
     * the request's fields given: a not-found that names none of them, or no field at all, is not.
     *
     * @param  SquareApiException  $refused  The SDK's exception, which carries the answer.
     * @param  list<string>  $fields  The request's fields, such as source_id.
     */
    public static function notFoundOf(SquareApiException $refused, array $fields): bool
    {
        foreach ($refused->getErrors() as $error) {
            if ($error->getCode() === 'NOT_FOUND' && in_array($error->getField(), $fields, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Square answered that something was not found and named no field: as it answers a payment
     * of a card on file whose customer it no longer has, and a payment of a single-use token it does not
     * know.
     *
     * @param  SquareApiException  $refused  The SDK's exception, which carries the answer.
     */
    public static function notFoundOfNoField(SquareApiException $refused): bool
    {
        foreach ($refused->getErrors() as $error) {
            if ($error->getCode() === 'NOT_FOUND' && $error->getField() === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Square refused the payer's card: an error of the category `PAYMENT_METHOD_ERROR`, as a
     * payment's decline carries, or the code `INVALID_CARD_DATA` about the field `source_id`, which is
     * how Square refuses to save a card it will not keep on file.
     *
     * @param  SquareApiException  $refused  The SDK's exception, which carries the answer.
     */
    public static function refusesTheCard(SquareApiException $refused): bool
    {
        if (self::refusedWith($refused, 'PAYMENT_METHOD_ERROR')) {
            return true;
        }
        foreach ($refused->getErrors() as $error) {
            if ($error->getCode() === 'INVALID_CARD_DATA' && $error->getField() === 'source_id') {
                return true;
            }
        }

        return false;
    }

    /**
     * An answer Square refused, in words for an admin: its status and its codes, nothing of its details.
     *
     * @param  SquareApiException  $refused  The SDK's exception, which carries the answer.
     */
    public static function describe(SquareApiException $refused): string
    {
        $codes = self::refusedCodes($refused);

        return "status {$refused->getStatusCode()}".($codes === [] ? '' : ' ('.implode(', ', $codes).')');
    }
}
