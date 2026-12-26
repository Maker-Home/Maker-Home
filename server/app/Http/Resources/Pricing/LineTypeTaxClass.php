<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;
use App\Support\Sessions\PricingLevelDetails;

/**
 * The tax class a type of invoice line is in, or the class one thing's own line of that type is set apart
 * in, as the API gives it (PAY-65, PAY-66, PAY-67).
 */
#[Example(['lineType' => 'membershipTerm', 'taxClassKey' => 'standard'])]
final readonly class LineTypeTaxClass
{
    /**
     * @param  InvoiceLineType  $lineType  The type.
     * @param  ?string  $taxClassKey  The key of its class; null for none, so its lines are not taxed.
     * @param  ?PublicId  $pricingLevelId  The pricing level whose line it is, for a line of a session or of every class of a program set apart (EVT-43); left out for a type of line.
     */
    public function __construct(
        public InvoiceLineType $lineType,
        public ?string $taxClassKey,
        #[MayBeLeftOut] public ?PublicId $pricingLevelId = null,
    ) {}

    /**
     * The lines of an event, or of every class of a program, that are set apart, level by level in the
     * levels' order, the seat before the materials fee; none where none is.
     *
     * @param  list<PricingLevelDetails>  $levels  The levels.
     * @return list<self>
     */
    public static function setApart(array $levels): array
    {
        $lines = [];
        foreach ($levels as $level) {
            $id = $level->publicId();
            if ($level->seatTaxClassKey !== null) {
                $lines[] = new self(InvoiceLineType::ClassSeat, $level->seatTaxClassKey, $id);
            }
            if ($level->materialsFeeTaxClassKey !== null) {
                $lines[] = new self(InvoiceLineType::MaterialsFee, $level->materialsFeeTaxClassKey, $id);
            }
        }

        return $lines;
    }
}
