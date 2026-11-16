<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentOutcome;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * A charge the payment company holds by its own id, as {@see PaymentChargeMadeElsewhereReader} reads it
 * (docs/design.md PAY-10, D217): what the system holds a payment that an import brought to before it gives
 * any of it back. It says what it took, whether it was taken and since voided, when, the card's last four
 * digits where the company gives them, and whether it carries one of the system's own ids, as a charge the
 * system made does.
 */
final readonly class PaymentChargeMadeElsewhere
{
    /**
     * @param  string  $companyReference  The payment company's own id for it.
     * @param  Money  $amount  What it charged.
     * @param  PaymentOutcome  $outcome  Where it stands: succeeded where the money was taken.
     * @param  bool  $voided  Whether it was taken and since voided, so nothing of it is kept.
     * @param  \DateTimeImmutable  $at  When it was taken, or came to stand where it does, by the payment company's time.
     * @param  ?string  $cardLastFour  The card's last four digits; null where the company gives none.
     * @param  bool  $madeHere  Whether it carries one of the system's own ids, as a charge the system made does.
     *
     * @throws PluginNonsense When a value is not of its shape.
     */
    public function __construct(
        public string $companyReference,
        public Money $amount,
        public PaymentOutcome $outcome,
        public bool $voided,
        public \DateTimeImmutable $at,
        public ?string $cardLastFour,
        public bool $madeHere,
    ) {
        if (! PaymentFields::isCompanyRecordId($companyReference)) {
            throw new PluginNonsense('A charge\'s id at the payment company has 1 to '.PaymentFields::REFERENCE_MAX_LENGTH.' printable characters.');
        }
        if ($amount->amount < 0) {
            throw new PluginNonsense('A charge takes nothing below nothing.');
        }
        if ($cardLastFour !== null && preg_match('/^\d{4}$/', $cardLastFour) !== 1) {
            throw new PluginNonsense('A card\'s last digits are four digits.');
        }
    }
}
