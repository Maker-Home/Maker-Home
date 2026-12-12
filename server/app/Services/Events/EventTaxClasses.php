<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Events\Event;
use App\Models\Pricing\TaxClass;
use App\Services\Pricing\TaxTable;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The one writer of the tax class a general event's own lines are set apart in (docs/design.md PAY-67,
 * PAY-72, EVT-1, EVT-43): the seat (`classSeat`) and the materials fee (`materialsFee`) of each of its
 * pricing levels, each through the tax table's one function for setting a thing apart
 * ({@see TaxTable::setApart()}), so a taxed class takes somebody's advice, which the level's row keeps
 * beside the key, and its audit entry carries both. A class sets none of
 * its own: its lines are its course's, as its prices are. Who acted is the audit entry's.
 *
 * The event's row is locked, then its levels, before the tax class, as the check of a write's `If-Match` locks it, so two
 * changes of one event always take the two locks in the same order.
 */
final readonly class EventTaxClasses
{
    /** The types of line an event bills, which it may set apart. */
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
     * Set one of a general event's own lines apart in a tax class, or put it back in the class of its type,
     * on whose advice. A change that changes nothing writes nothing. A price worked out after it is taxed by
     * it; a line already priced keeps the class and the taxes it was priced with.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  ?string  $levelId  The pricing level whose line it is; null for the event's one level (EVT-43).
     * @param  InvoiceLineType  $lineType  Which of its lines.
     * @param  ?string  $classKey  The class's key; null for the class of the line's type.
     * @param  ?string  $advisedBy  On whose advice; null where nobody's was given. A line put back keeps none.
     * @return Event|Refusal A refusal: `invalidArgument` naming `lineType` for a type that is not one of an event's
     *                       own lines; `eventCanceled` for a canceled event, which changes no more;
     *                       `setOnTheCourse` naming `lineType` for a class, whose lines are its course's;
     *                       `unknownReference` naming `pricingLevelId` for none of its levels, or
     *                       `invalidArgument` naming it where none is named and it offers several;
     *                       `unknownReference` naming `taxClassKey` for a key no class has;
     *                       `invalidArgument` naming `advisedBy` for a taxed class with nobody's advice.
     */
    public function set(Event $event, ?string $levelId, InvoiceLineType $lineType, ?string $classKey, ?string $advisedBy): Event|Refusal
    {
        if (! in_array($lineType, self::LINE_TYPES, true)) {
            return new Refusal(RefusalCode::InvalidArgument, 'An event\'s own lines are its seat and its materials fee.', 'lineType is classSeat or materialsFee for an event.', ['lineType' => 'Only the seat or the materials fee.']);
        }

        return $this->connections->connection()->transaction(function () use ($event, $levelId, $lineType, $classKey, $advisedBy): Event|Refusal {
            $stored = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($stored->canceled_at !== null) {
                return EventRepository::canceled();
            }
            if ($stored->course_id !== null) {
                return new Refusal(RefusalCode::SetOnTheCourse, 'A class\'s lines are taxed as its course sets them. Change them on the course.', 'The event is a class: its seat and its materials fee are set apart on its course.', ['lineType' => 'Set on the course.']);
            }
            $level = $this->levels->lockedToSetApart(null, $stored->id, $levelId);
            if ($level instanceof Refusal) {
                return $level;
            }

            return $this->taxTable->setApart($classKey, $advisedBy, static function (?TaxClass $class, ?string $advisedBy) use ($event, $stored, $level, $lineType): Event {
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
                $event->setRawAttributes($stored->getAttributes(), true);

                return $event;
            });
        });
    }
}
