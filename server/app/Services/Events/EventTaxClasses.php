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
 * PAY-72, EVT-1): its seat (`classSeat`) and its materials fee (`materialsFee`), each through the tax table's
 * one function for setting a thing apart ({@see TaxTable::setApart()}), so a taxed class takes somebody's
 * advice, which the event's row keeps beside the key, and its audit entry carries both. A class sets none of
 * its own: its lines are its course's, as its prices are. Who acted is the audit entry's.
 *
 * The event's row is locked before the tax class, as the check of a write's `If-Match` locks it, so two
 * changes of one event always take the two locks in the same order.
 */
final readonly class EventTaxClasses
{
    /** The types of line an event bills, which it may set apart. */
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
     * Set one of a general event's own lines apart in a tax class, or put it back in the class of its type,
     * on whose advice. A change that changes nothing writes nothing. A price worked out after it is taxed by
     * it; a line already priced keeps the class and the taxes it was priced with.
     *
     * @param  Event  $event  The event; it is given the stored values after the change.
     * @param  InvoiceLineType  $lineType  Which of its lines.
     * @param  ?string  $classKey  The class's key; null for the class of the line's type.
     * @param  ?string  $advisedBy  On whose advice; null where nobody's was given. A line put back keeps none.
     * @return Event|Refusal A refusal: `malformed` naming `lineType` for a type that is not one of an event's
     *                       own lines; `setOnTheCourse` naming `lineType` for a class, whose lines are its
     *                       course's; `unknownReference` naming `taxClassKey` for a key no class has;
     *                       `malformed` naming `advisedBy` for a taxed class with nobody's advice.
     */
    public function set(Event $event, InvoiceLineType $lineType, ?string $classKey, ?string $advisedBy): Event|Refusal
    {
        if (! in_array($lineType, self::LINE_TYPES, true)) {
            return new Refusal(RefusalCode::Malformed, 'An event\'s own lines are its seat and its materials fee.', 'lineType is classSeat or materialsFee for an event.', ['lineType' => 'Only the seat or the materials fee.']);
        }

        return $this->connections->connection()->transaction(function () use ($event, $lineType, $classKey, $advisedBy): Event|Refusal {
            $stored = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($stored->course_id !== null) {
                return new Refusal(RefusalCode::SetOnTheCourse, 'A class\'s lines are taxed as its course sets them. Change them on the course.', 'The event is a class: its seat and its materials fee are set apart on its course.', ['lineType' => 'Set on the course.']);
            }

            return $this->taxTable->setApart($classKey, $advisedBy, static function (?TaxClass $class, ?string $advisedBy) use ($event, $stored, $lineType): Event {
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
                $event->setRawAttributes($stored->getAttributes(), true);

                return $event;
            });
        });
    }

    /**
     * Give a repeat of a general event the classes its lines are set apart in, with their advice, as it is
     * given the event's prices (EVT-15), so a repeat is taxed as the event it repeats. It decides nothing:
     * the classes are the ones the tax table already let the event have. A class's repeat carries none,
     * since its course's are read.
     *
     * @param  Event  $event  The event repeated, read under its lock.
     * @param  Event  $repeat  The repeat, just made in the same transaction.
     */
    public function carryToRepeat(Event $event, Event $repeat): void
    {
        if ($event->course_id !== null) {
            return;
        }
        $repeat->seat_tax_class_key = $event->seat_tax_class_key;
        $repeat->seat_tax_class_advised_by = $event->seat_tax_class_advised_by;
        $repeat->materials_fee_tax_class_key = $event->materials_fee_tax_class_key;
        $repeat->materials_fee_tax_class_advised_by = $event->materials_fee_tax_class_advised_by;
        if ($repeat->isDirty()) {
            $repeat->save();
        }
    }
}
