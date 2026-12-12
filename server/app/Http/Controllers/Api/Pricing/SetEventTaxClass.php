<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Pricing\SetEventTaxClassRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventReadResources;
use App\Services\Events\EventRecordResource;
use App\Services\Events\EventTaxClasses;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use App\Support\Pricing\LineTypeInPath;
use App\Support\Refusal;

/**
 * Set one of a general event's own lines, the seat (`classSeat`) or the materials fee (`materialsFee`) of
 * one of its pricing levels (EVT-43),
 * apart in a tax class, or put it back in the class of its type (docs/design.md PAY-66, PAY-67, PAY-72,
 * EVT-1): the line is taxed from then on as that class is, wherever the event's seat is priced. Setting it
 * apart in a taxed class takes the advice it was set apart on, which the event's row keeps, so its audit
 * entry carries it. A price already worked out keeps the taxes it was worked out with, and a line already
 * invoiced keeps the class it was priced in. A class's lines are its course's, set on the course. A canceled
 * event changes no more, its lines' classes among them.
 *
 * Whether an event's lines are taxed is a decision of the tax table, so it is made under the tax table's
 * permission, `money.taxClass.edit`, with a standing reauthentication, and never by the operations that
 * make or change an event. It is made from the event as the caller read it, with the tag of that read, and
 * answers the event as reading it now gives it to the caller, with its new tag, so a client saves again without
 * reading (API-26). A keeper of the tax table reads a published event as any caller does; a draft or a private
 * event they do not read, unless they read every event, and its change is refused for the permission to view
 * events before anything is looked for (SEC-10), since a write takes only what its caller is given.
 */
final readonly class SetEventTaxClass
{
    /**
     * @param  EventTaxClasses  $taxClasses  The classes an event's lines are set apart in.
     * @param  EventRecordResource  $events  Whether reading the event gives it to the caller.
     * @param  EventReadResources  $resources  The event as reading it gives it to the caller.
     */
    public function __construct(
        private EventTaxClasses $taxClasses,
        private EventRecordResource $events,
        private EventReadResources $resources,
    ) {}

    /**
     * Set it apart.
     *
     * @param  SetEventTaxClassRequest  $request  The class's key, or null, and the advice.
     * @param  Event  $eventId  The event the path names.
     * @param  LineTypeInPath  $lineType  The type of line the path names.
     * @return CalendarEvent|Refusal The event as reading it gives it to the caller now. A refusal:
     *                               `permissionMissing` naming `events.event.view` for an event the caller does
     *                               not read; `notFound` for one gone by the time it is locked; `invalidArgument` naming `lineType` for a
     *                               type that is not the seat or the materials fee; `eventCanceled` for a canceled
     *                               event, which changes no more; `setOnTheCourse` naming
     *                               `lineType` for a class; `unknownReference` naming `pricingLevelId` for none
     *                               of its levels, or `invalidArgument` naming it where none is named and it offers
     *                               several; `unknownReference` naming `taxClassKey` for a key no
     *                               class has; `invalidArgument` naming `advisedBy` for a taxed class with nobody's
     *                               advice.
     */
    public function __invoke(SetEventTaxClassRequest $request, Event $eventId, LineTypeInPath $lineType): CalendarEvent|Refusal
    {
        $caller = Caller::of($request);
        if ($this->resources->readable($eventId, $caller) === null) {
            return RecordPermissions::notPermitted($request, Permission::EventsEventView);
        }
        if ($this->events->lockAndGet(ResolvedPath::of($request), $caller) === null) {
            return StandardRefusals::notFound();
        }
        $event = $this->taxClasses->set($eventId, $request->pricingLevelId(), $lineType->type, $request->taxClassKey(), $request->advisedBy());

        return $event instanceof Refusal ? $event : $this->resources->of([$eventId->refresh()], $caller)[0];
    }
}
