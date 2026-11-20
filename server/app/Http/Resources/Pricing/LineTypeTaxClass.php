<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Enums\Ledger\InvoiceLineType;

/**
 * The tax class a type of invoice line is in, or the class one thing's own line of that type is set apart
 * in, as the API gives it (docs/design.md PAY-65, PAY-66, PAY-67).
 */
final readonly class LineTypeTaxClass
{
    /**
     * @param  InvoiceLineType  $lineType  The type.
     * @param  ?string  $taxClassKey  The key of its class; null for none, so its lines are not taxed.
     */
    public function __construct(
        public InvoiceLineType $lineType,
        public ?string $taxClassKey,
    ) {}

    /**
     * The lines of an event, or of every class of a course, that are set apart, the seat before the
     * materials fee; none where neither is.
     *
     * @param  ?string  $seatKey  The class the seat is set apart in; null for none.
     * @param  ?string  $materialsFeeKey  The class the materials fee is set apart in; null for none.
     * @return list<self>
     */
    public static function setApart(?string $seatKey, ?string $materialsFeeKey): array
    {
        $lines = [];
        if ($seatKey !== null) {
            $lines[] = new self(InvoiceLineType::ClassSeat, $seatKey);
        }
        if ($materialsFeeKey !== null) {
            $lines[] = new self(InvoiceLineType::MaterialsFee, $materialsFeeKey);
        }

        return $lines;
    }
}
