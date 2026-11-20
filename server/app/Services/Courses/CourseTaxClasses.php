<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Courses\Course;
use App\Models\Pricing\TaxClass;
use App\Services\Pricing\TaxTable;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The one writer of the tax class the lines of every class of a course are set apart in (docs/design.md
 * PAY-67, PAY-72, EVT-1): their seat (`classSeat`) and their materials fee (`materialsFee`), kept on the
 * course as their prices are, each through the tax table's one function for setting a thing apart
 * ({@see TaxTable::setApart()}), so a taxed class takes somebody's advice, which the course's row keeps
 * beside the key, and its audit entry carries both. Who acted is the audit entry's.
 *
 * The course's row is locked before the tax class, as the check of a write's `If-Match` locks it, so two
 * changes of one course always take the two locks in the same order.
 */
final readonly class CourseTaxClasses
{
    /** The types of line a class of a course bills, which the course may set apart. */
    public const array LINE_TYPES = [InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the change is made in. Its default connection is asked at each call.
     * @param  TaxTable  $taxTable  The tax table, which sets a line apart.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private TaxTable $taxTable,
    ) {}

    /**
     * Set one of the lines of every class of a course apart in a tax class, or put it back in the class of
     * its type, on whose advice. A change that changes nothing writes nothing. A price worked out after it,
     * at any class of the course, is taxed by it; a line already priced keeps the class and the taxes it
     * was priced with.
     *
     * @param  Course  $course  The course; it is given the stored values after the change.
     * @param  InvoiceLineType  $lineType  Which of the lines.
     * @param  ?string  $classKey  The class's key; null for the class of the line's type.
     * @param  ?string  $advisedBy  On whose advice; null where nobody's was given. A line put back keeps none.
     * @return Course|Refusal A refusal: `malformed` naming `lineType` for a type that is not one of a
     *                        course's own lines; `unknownReference` naming `taxClassKey` for a key no class
     *                        has; `malformed` naming `advisedBy` for a taxed class with nobody's advice.
     */
    public function set(Course $course, InvoiceLineType $lineType, ?string $classKey, ?string $advisedBy): Course|Refusal
    {
        if (! in_array($lineType, self::LINE_TYPES, true)) {
            return new Refusal(RefusalCode::Malformed, 'A course\'s own lines are its seat and its materials fee.', 'lineType is classSeat or materialsFee for a course.', ['lineType' => 'Only the seat or the materials fee.']);
        }

        return $this->connections->connection()->transaction(function () use ($course, $lineType, $classKey, $advisedBy): Course|Refusal {
            $stored = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();

            return $this->taxTable->setApart($classKey, $advisedBy, static function (?TaxClass $class, ?string $advisedBy) use ($course, $stored, $lineType): Course {
                if ($lineType === InvoiceLineType::ClassSeat) {
                    $stored->seat_tax_class_key = $class?->key;
                    $stored->seat_tax_class_advised_by = $class === null ? null : $advisedBy;
                } else {
                    $stored->materials_fee_tax_class_key = $class?->key;
                    $stored->materials_fee_tax_class_advised_by = $class === null ? null : $advisedBy;
                }
                if ($stored->isDirty()) {
                    $stored->save();
                }
                $course->setRawAttributes($stored->getAttributes(), true);

                return $course;
            });
        });
    }
}
