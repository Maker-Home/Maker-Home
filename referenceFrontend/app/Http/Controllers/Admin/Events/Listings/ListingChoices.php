<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events\Listings;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\ChangeEventRequestListingChoices;
use App\ApiClient\CreateEventRequestListingChoices;
use App\ApiClient\EventListing;
use App\ApiClient\EventPublisher;
use App\ApiClient\EventPublisherDefaults;
use App\ApiClient\EventPublisherList;
use App\ApiClient\Omitted;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Http\Request;

/**
 * The event's form's "Post to" (createEvent and changeEvent's `listingChoices`, docs/design.md EVT-38): a
 * tick for each place listEventPublishers gives, by its name.
 *
 * A new event's ticks start as each place's default for the type of event says, or, started from another
 * event, as that event's listings say for its own type; since the form may make a class or a general
 * event, a tick is drawn for each, and the one of the type chosen is read. An event's ticks on its edit
 * form start as its listings say. A repeat, which is posted with the first event of its run, draws no
 * tick, and nor does a form for a person who may not read the places (`listEventPublishers`).
 *
 * Each place's tick is sent beside its defaults, as the form drew them, so the form sends `listingChoices`
 * whole: each place whose tick differs from its default for the type of event the form is sent as, with
 * whether it is posted there. A place whose default is not known is always sent. The edit form sends it
 * only where a tick was changed from how it was drawn, so a save of the other fields leaves where the
 * event is posted as it is.
 */
final readonly class ListingChoices
{
    /** The field the ticks are sent under, by the place's id. */
    public const string FIELD = 'listing';

    /** The type of event of a class, as the defaults name it. */
    public const string CLASS_TYPE = 'class';

    /** The type of event of a general event, as the defaults name it. */
    public const string GENERAL_TYPE = 'generalEvent';

    /** The most places read: the largest page the API gives. */
    private const int MOST = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  Whether the person may read the places.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the places fit to show.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The ticks of a new event's form.
     *
     * @param  ?CalendarEvent  $from  The event it starts from, as readEvent answered it; null for none.
     * @param  bool  $classOnly  Whether the form makes a class alone, its course known as it is drawn.
     * @param  ?PendingCall<EventPublisherList>  $asked  The places, asked ({@see askForNew()}); null to read them here.
     */
    public function forNew(?CalendarEvent $from, bool $classOnly, ?PendingCall $asked = null): ListingFieldset
    {
        $places = $this->places($asked);
        if (! $places instanceof ListingFieldset) {
            $types = $classOnly ? [self::CLASS_TYPE] : [self::GENERAL_TYPE, self::CLASS_TYPE];
            $fromType = $from === null ? null : self::typeOf($from);
            $listed = $from === null ? [] : self::byPlace($from->listings ?? []);
            $ticks = [];
            foreach ($places as $place) {
                $posted = [];
                foreach ($types as $type) {
                    $posted[$type] = $type === $fromType && isset($listed[$place->id]) ? $listed[$place->id]->posted : self::defaultOf($place->defaults, $type);
                }
                $ticks[] = new ListingTick($place->id, $place->name, $place->defaults, $posted);
            }

            return new ListingFieldset(true, $ticks, $types);
        }

        return $places;
    }

    /**
     * The ticks of an event's edit form, as its listings say.
     *
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     */
    public function forChange(CalendarEvent $event): ListingFieldset
    {
        return $this->forChangeAnswered($event, $this->readsForChange($event) ? $this->pool->listEventPublishers(limit: self::MOST)->answer() : null);
    }

    /**
     * Ask, in the request's pool, for the places an event's edit form ticks, where it draws them
     * ({@see forChange()}). It sends nothing.
     *
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     * @return ?PendingCall<EventPublisherList> Null where the form reads no place, and nothing was asked.
     */
    public function askForChange(ApiPool $pool, CalendarEvent $event): ?PendingCall
    {
        return $this->readsForChange($event) ? $pool->listEventPublishers(limit: self::MOST) : null;
    }

    /**
     * The ticks of an event's edit form, from the places as they were answered ({@see forChange()}).
     *
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     * @param  EventPublisherList|Refusal|null  $answered  listEventPublishers's answer; null where it was not read.
     */
    public function forChangeAnswered(CalendarEvent $event, EventPublisherList|Refusal|null $answered): ListingFieldset
    {
        if (! $this->person->mayCall('listEventPublishers')) {
            return new ListingFieldset(false);
        }
        if ($event->firstOfRunId !== null && $event->firstOfRunId !== $event->id) {
            return new ListingFieldset(true, firstOfRunId: $event->firstOfRunId);
        }
        $places = $this->placesOf($answered ?? $this->pool->listEventPublishers(limit: self::MOST)->answer());
        if ($places instanceof ListingFieldset) {
            return $places;
        }
        $type = self::typeOf($event);
        $defaults = [];
        foreach ($places as $place) {
            $defaults[$place->id] = $place->defaults;
        }
        $ticks = [];
        if ($event->listings === null) {
            foreach ($places as $place) {
                $ticks[] = new ListingTick($place->id, $place->name, $place->defaults, [$type => self::defaultOf($place->defaults, $type)]);
            }
        } else {
            foreach ($event->listings as $listing) {
                $ticks[] = new ListingTick($listing->publisher->id, $listing->publisher->name, $defaults[$listing->publisher->id] ?? null, [$type => $listing->posted]);
            }
        }

        return new ListingFieldset(true, $ticks, [$type]);
    }

    /**
     * The choices a new event's form sends: each place drawn whose tick differs from its default for the
     * type of event the form is sent as.
     *
     * @param  Request  $request  The form's request.
     * @param  bool  $general  Whether the form is sent as a general event.
     * @return list<CreateEventRequestListingChoices>|Omitted Omitted where the form drew no tick.
     */
    public static function toCreate(Request $request, bool $general): array|Omitted
    {
        $read = self::read($request, $general);
        if ($read === null) {
            return Omitted::Field;
        }

        return array_map(static fn (array $choice): CreateEventRequestListingChoices => new CreateEventRequestListingChoices($choice[0], $choice[1]), $read['choices']);
    }

    /**
     * The choices an event's edit form sends: as a new event's, and only where a tick was changed from
     * how it was drawn.
     *
     * @param  Request  $request  The form's request.
     * @param  bool  $general  Whether the form is sent as a general event.
     * @return list<ChangeEventRequestListingChoices>|Omitted Omitted where the form drew no tick, or none was changed.
     */
    public static function toChange(Request $request, bool $general): array|Omitted
    {
        $read = self::read($request, $general);
        if ($read === null || ! $read['changed']) {
            return Omitted::Field;
        }

        return array_map(static fn (array $choice): ChangeEventRequestListingChoices => new ChangeEventRequestListingChoices($choice[0], $choice[1]), $read['choices']);
    }

    /**
     * The places, by name, or what the fieldset says in their place.
     *
     * @param  ?PendingCall<EventPublisherList>  $asked  The places, asked ({@see askForNew()}); null to read them here.
     * @return list<EventPublisher>|ListingFieldset
     */
    private function places(?PendingCall $asked = null): array|ListingFieldset
    {
        if (! $this->person->mayCall('listEventPublishers')) {
            return new ListingFieldset(false);
        }

        return $this->placesOf(($asked ?? $this->pool->listEventPublishers(limit: self::MOST))->answer());
    }

    /**
     * The places a new event may be listed at, added to the request's pool, as {@see forNew()} reads them;
     * null where the person may not list them.
     *
     * @return ?PendingCall<EventPublisherList>
     */
    public function askForNew(): ?PendingCall
    {
        return $this->person->mayCall('listEventPublishers') ? $this->pool->listEventPublishers(limit: self::MOST) : null;
    }

    /**
     * The places from listEventPublishers's answer, or what the fieldset says in their place.
     *
     * @param  EventPublisherList|Refusal  $places  The answer.
     * @return list<EventPublisher>|ListingFieldset
     */
    private function placesOf(EventPublisherList|Refusal $places): array|ListingFieldset
    {
        if ($places instanceof Refusal) {
            return new ListingFieldset(true, refusal: $this->refusals->forPerson($places, 'listEventPublishers'));
        }

        return $places->items;
    }

    /**
     * Whether an event's edit form reads the places: where the person may, and the event is no later event
     * of a run, whose places are the first's.
     *
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     */
    private function readsForChange(CalendarEvent $event): bool
    {
        return $this->person->mayCall('listEventPublishers') && ($event->firstOfRunId === null || $event->firstOfRunId === $event->id);
    }

    /**
     * The ticks as the form sent them, each place's against its default for the type of event sent.
     *
     * @param  Request  $request  The form's request.
     * @param  bool  $general  Whether the form is sent as a general event.
     * @return ?array{choices: list<array{0: string, 1: bool}>, changed: bool} Null where the form drew no tick.
     */
    private static function read(Request $request, bool $general): ?array
    {
        $sent = $request->input(self::FIELD);
        if (! is_array($sent) || $sent === []) {
            return null;
        }
        $type = $general ? self::GENERAL_TYPE : self::CLASS_TYPE;
        $choices = [];
        $changed = false;
        $drawnAny = false;
        foreach ($sent as $id => $row) {
            $shown = is_array($row) && is_array($row['shown'] ?? null) ? array_map('strval', array_keys($row['shown'])) : [];
            if ($shown === []) {
                continue;
            }
            $drawnAny = true;
            $drawnAs = in_array($type, $shown, true) ? $type : $shown[0];
            $posted = is_array($row['posted'] ?? null) && ($row['posted'][$drawnAs] ?? null) === '1';
            $default = is_array($row['default'] ?? null) ? ($row['default'][$type] ?? null) : null;
            if (! in_array($default, ['1', '0'], true) || $posted !== ($default === '1')) {
                $choices[] = [(string) $id, $posted];
            }
            $drawn = $row['drawn'] ?? null;
            $changed = $changed || ! in_array($drawn, ['1', '0'], true) || $posted !== ($drawn === '1');
        }

        return $drawnAny ? ['choices' => $choices, 'changed' => $changed] : null;
    }

    /**
     * A place's default for a type of event; on where it is not known, as the server reads it.
     *
     * @param  ?EventPublisherDefaults  $defaults  The place's defaults.
     * @param  string  $type  The type of event.
     */
    private static function defaultOf(?EventPublisherDefaults $defaults, string $type): bool
    {
        if ($defaults === null) {
            return true;
        }

        return $type === self::CLASS_TYPE ? $defaults->class : $defaults->generalEvent;
    }

    /**
     * The type of event of an event, as the defaults name it: a class has a course.
     *
     * @param  CalendarEvent  $event  The event.
     */
    private static function typeOf(CalendarEvent $event): string
    {
        return $event->course === null ? self::GENERAL_TYPE : self::CLASS_TYPE;
    }

    /**
     * An event's listings by their place's id.
     *
     * @param  list<EventListing>  $listings  The listings.
     * @return array<string, EventListing>
     */
    private static function byPlace(array $listings): array
    {
        $by = [];
        foreach ($listings as $listing) {
            $by[$listing->publisher->id] = $listing;
        }

        return $by;
    }
}
