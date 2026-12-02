<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\EventState;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\CurrentPerson;

/**
 * Which groups of an event's page are open to the person, the one place the page ({@see ShowEvent}) and its
 * Save ({@see ChangeEvent}) both ask, so a group drawn disabled is never read from what is posted, and a
 * change of one posted anyway by a person known not to be allowed it is answered as its disabled controls
 * would be, before anything is sent:
 *
 * - `own`: the event's own fields, its times and location, how it repeats, its access, where it is posted
 *   and its picture, for a person who may call `changeEvent`;
 * - `tax`: the tax classes of a general event's lines and on whose advice, for one who may also call
 *   `setEventTaxClass`;
 * - `items`: a general event's Store items, for one who may also choose among them
 *   ({@see ListedItemsChoice::mayChoose()});
 * - `pay`: a class's Instructor pay, for one who may call `setEventPayArrangement`, as the group says
 *   ({@see InstructorPayGroup});
 * - `links`: its links, where the event's answer says the person may set them (`yours.maySetLinks`).
 *
 * A canceled event opens nothing.
 */
final readonly class EventFieldsOpen
{
    /**
     * @param  CurrentPerson  $person  What the person may call.
     * @param  ListedItemsChoice  $items  Whether the person may choose the Store items.
     */
    public function __construct(
        private CurrentPerson $person,
        private ListedItemsChoice $items,
    ) {}

    /**
     * Every group of the page, as it is drawn for this event.
     *
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     * @param  ?array{whyOff: ?string}  $pay  A class's group Instructor pay; null where it is not drawn.
     * @return array{own: bool, tax: bool, items: bool, pay: bool, links: bool}
     */
    public function of(CalendarEvent $event, ?array $pay): array
    {
        if ($event->state === EventState::Canceled) {
            return ['own' => false, 'tax' => false, 'items' => false, 'pay' => false, 'links' => false];
        }

        return [
            'own' => $this->own(),
            'tax' => $this->tax(),
            'items' => $this->items(),
            'pay' => InstructorPayGroup::mayChange($pay) && $this->pay(),
            'links' => self::links($event),
        ];
    }

    /**
     * Whether the event's own fields, its times, location, access, posting and picture are open.
     */
    public function own(): bool
    {
        return $this->person->mayCall('changeEvent');
    }

    /**
     * Whether a general event's tax classes are open: its own fields are, and the person may set them.
     */
    public function tax(): bool
    {
        return $this->own() && $this->person->mayCall('setEventTaxClass');
    }

    /**
     * Whether a general event's Store items are open: its own fields are, and the person may choose them.
     */
    public function items(): bool
    {
        return $this->own() && $this->items->mayChoose();
    }

    /**
     * Whether a class's Instructor pay may be set by the person.
     */
    public function pay(): bool
    {
        return $this->person->mayCall('setEventPayArrangement');
    }

    /**
     * Whether the person is known not to be allowed to change the event's own fields, its times, location,
     * access, posting and picture ({@see CurrentPerson::knownNotPermitted()}): a Save that sends a change of
     * them anyway is answered as their disabled controls would be.
     */
    public function ownKnownNotPermitted(): bool
    {
        return $this->person->knownNotPermitted('changeEvent');
    }

    /**
     * Whether the person is known not to be allowed to choose a general event's Store items: its own fields,
     * or the items, which a person chooses among only where they manage them ({@see ListedItemsChoice::mayChoose()}).
     */
    public function itemsKnownNotPermitted(): bool
    {
        return $this->ownKnownNotPermitted() || $this->person->knownNotPermitted('changeItem');
    }

    /**
     * Whether the person is known not to be allowed to set a class's Instructor pay.
     */
    public function payKnownNotPermitted(): bool
    {
        return $this->person->knownNotPermitted('setEventPayArrangement');
    }

    /**
     * Whether the event's links are open, as its answer says.
     *
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     */
    public static function links(CalendarEvent $event): bool
    {
        return $event->state !== EventState::Canceled && $event->yours?->maySetLinks === true;
    }
}
