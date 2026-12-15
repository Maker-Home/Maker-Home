<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Pricing\TaxClass;
use App\Models\Programs\Program;
use App\Services\Pricing\TaxTable;
use App\Services\Sessions\PricingLevels;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The one writer of the tax class the lines of every session of a program are set apart in (docs/design.md
 * PAY-67, PAY-72, EVT-1, EVT-43): the seat (`classSeat`) and the materials fee (`materialsFee`) of each of
 * its pricing levels, kept on the level as its prices are, each through the tax table's one function for
 * setting a thing apart ({@see TaxTable::setApart()}), so a taxed class takes somebody's advice, which the
 * level's row keeps beside the key, and its audit entry carries both. Who acted is the audit entry's.
 *
 * The program's row is locked, then its levels, before the tax class, as the check of a write's `If-Match` locks it, so two
 * changes of one program always take the two locks in the same order.
 */
final readonly class ProgramTaxClasses
{
    /** The types of line a session of a program bills, which the program may set apart. */
    public const array LINE_TYPES = [InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the change is made in. Its default connection is asked at each call.
     * @param  TaxTable  $taxTable  The tax table, which sets a line apart.
     * @param  PricingLevels  $levels  The pricing level whose line is set apart.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private TaxTable $taxTable,
        private PricingLevels $levels,
    ) {}

    /**
     * Set one of the lines of every session of a program apart in a tax class, or put it back in the class of
     * its type, on whose advice. A change that changes nothing writes nothing. A price worked out after it,
     * at any session of the program, is taxed by it; a line already priced keeps the class and the taxes it
     * was priced with.
     *
     * @param  Program  $program  The program; it is given the stored values after the change.
     * @param  ?string  $levelId  The pricing level whose line it is; null for the program's one level (EVT-43).
     * @param  InvoiceLineType  $lineType  Which of the lines.
     * @param  ?string  $classKey  The class's key; null for the class of the line's type.
     * @param  ?string  $advisedBy  On whose advice; null where nobody's was given. A line put back keeps none.
     * @return Program|Refusal A refusal: `invalidArgument` naming `lineType` for a type that is not one of a
     *                         program's own lines; `unknownReference` naming `pricingLevelId` for none of its
     *                         levels, or `invalidArgument` naming it where none is named and it offers several;
     *                         `unknownReference` naming `taxClassKey` for a key no class
     *                         has; `invalidArgument` naming `advisedBy` for a taxed class with nobody's advice.
     */
    public function set(Program $program, ?string $levelId, InvoiceLineType $lineType, ?string $classKey, ?string $advisedBy): Program|Refusal
    {
        if (! in_array($lineType, self::LINE_TYPES, true)) {
            return new Refusal(RefusalCode::InvalidArgument, 'A program\'s own lines are its seat and its materials fee.', 'lineType is classSeat or materialsFee for a program.', ['lineType' => 'Only the seat or the materials fee.']);
        }

        return $this->connections->connection()->transaction(function () use ($program, $levelId, $lineType, $classKey, $advisedBy): Program|Refusal {
            $stored = Program::query()->whereKey($program->id)->lockForUpdate()->firstOrFail();
            $level = $this->levels->lockedToSetApart($stored->id, $levelId);
            if ($level instanceof Refusal) {
                return $level;
            }

            return $this->taxTable->setApart($classKey, $advisedBy, static function (?TaxClass $class, ?string $advisedBy) use ($program, $stored, $level, $lineType): Program {
                if ($lineType === InvoiceLineType::ClassSeat) {
                    $level->seat_tax_class_key = $class?->key;
                    $level->seat_tax_class_advised_by = $class === null ? null : $advisedBy;
                } else {
                    $level->materials_fee_tax_class_key = $class?->key;
                    $level->materials_fee_tax_class_advised_by = $class === null ? null : $advisedBy;
                }
                if ($level->isDirty()) {
                    $level->save();
                }
                $program->setRawAttributes($stored->getAttributes(), true);

                return $program;
            });
        });
    }
}
