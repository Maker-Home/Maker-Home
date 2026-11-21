<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\Pricing\SetEventTaxClassRequest;
use App\Models\Events\Event;
use App\Services\Events\EventTaxClasses;
use App\Support\Pricing\LineTypeInPath;
use App\Support\Refusal;

/**
 * Set one of a general event's own lines, its seat (`classSeat`) or its materials fee (`materialsFee`),
 * apart in a tax class, or put it back in the class of its type (docs/design.md PAY-66, PAY-67, PAY-72,
 * EVT-1): the line is taxed from then on as that class is, wherever the event's seat is priced. Setting it
 * apart in a taxed class takes the advice it was set apart on, which the event's row keeps, so its audit
 * entry carries it. A price already worked out keeps the taxes it was worked out with, and a line already
 * invoiced keeps the class it was priced in. A class's lines are its course's, set on the course.
 *
 * Whether an event's lines are taxed is a decision of the tax table, so it is made under the tax table's
 * permission, `money.taxTable.manage`, with a standing reauthentication, and never by the operations that
 * make or change an event. It answers nothing of the event, to any caller, and a caller reads it again for
 * its new version. A keeper of the tax table reads a published event as any caller does, and sends the tag
 * of that read with the change; a draft or a private event they do not read, unless they read every event,
 * and its change carries no tag.
 */
final readonly class SetEventTaxClass
{
    /**
     * @param  EventTaxClasses  $taxClasses  The classes an event's lines are set apart in.
     */
    public function __construct(
        private EventTaxClasses $taxClasses,
    ) {}

    /**
     * Set it apart.
     *
     * @param  SetEventTaxClassRequest  $request  The class's key, or null, and the advice.
     * @param  Event  $eventId  The event the path names.
     * @param  LineTypeInPath  $lineType  The type of line the path names.
     * @return ?Refusal Null where it is set, answered with no body. A refusal: `malformed` naming `lineType`
     *                  for a type that is not the seat or the materials fee; `setOnTheCourse` naming
     *                  `lineType` for a class; `unknownReference` naming `taxClassKey` for a key no class has;
     *                  `malformed` naming `advisedBy` for a taxed class with nobody's advice.
     */
    public function __invoke(SetEventTaxClassRequest $request, Event $eventId, LineTypeInPath $lineType): ?Refusal
    {
        $event = $this->taxClasses->set($eventId, $lineType->type, $request->taxClassKey(), $request->advisedBy());

        return $event instanceof Refusal ? $event : null;
    }
}
