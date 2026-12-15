<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions\Listings;

use App\ApiClient\ApiPool;
use App\ApiClient\ChangeSessionRequestListingChoices;
use App\ApiClient\CreateSessionRequestListingChoices;
use App\ApiClient\Omitted;
use App\ApiClient\PendingCall;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\SessionListing;
use App\ApiClient\SessionPublisher;
use App\ApiClient\SessionPublisherDefaults;
use App\ApiClient\SessionPublisherList;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Http\Request;

/**
 * The session's form's "Post to" (createSession and changeSession's `listingChoices`, docs/design.md EVT-38): a
 * tick for each place listSessionPublishers gives, by its name.
 *
 * A new session's ticks start as each place's default for the type of session says, or, started from another
 * session, as that session's listings say for its own type; where the program is not known as the page is
 * drawn, the session may be of a class or of an event, so a tick is drawn for each, and the one of the
 * program's type is read. A session's ticks on its edit form, of its own type alone, start as its listings say. A repeat, which is posted with the first session of its run, draws no
 * tick, and nor does a form for a person who may not read the places (`listSessionPublishers`).
 *
 * Each place's tick is sent beside its defaults, as the form drew them, so the form sends `listingChoices`
 * whole: each place whose tick differs from its default for the type of session its tick is read for, with
 * whether it is posted there. A place whose default is not known is always sent. The edit form sends it
 * only where a tick was changed from how it was drawn, so a save of the other fields leaves where the
 * session is posted as it is.
 */
final readonly class ListingChoices
{
    /** The field the ticks are sent under, by the place's id. */
    public const string FIELD = 'listing';

    /** The type of session of a class, as the defaults name it. */
    public const string CLASS_TYPE = 'class';

    /** The type of session of a session, as the defaults name it. */
    public const string EVENT_TYPE = 'event';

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
     * The ticks of a new session's form.
     *
     * @param  ?Session  $from  The session it starts from, as readSession answered it; null for none.
     * @param  ?bool  $class  Whether its program is a class, a session where false, as the program known as the form is drawn says; null where the program is not known yet, and both types are drawn.
     * @param  ?PendingCall<SessionPublisherList>  $asked  The places, asked ({@see askForNew()}); null to read them here.
     */
    public function forNew(?Session $from, ?bool $class, ?PendingCall $asked = null): ListingFieldset
    {
        $places = $this->places($asked);
        if (! $places instanceof ListingFieldset) {
            $types = match ($class) {
                true => [self::CLASS_TYPE],
                false => [self::EVENT_TYPE],
                null => [self::EVENT_TYPE, self::CLASS_TYPE],
            };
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
     * The ticks of a session's edit form, as its listings say.
     *
     * @param  Session  $session  The session, as readSession answered it.
     */
    public function forChange(Session $session): ListingFieldset
    {
        return $this->forChangeAnswered($session, $this->readsForChange($session) ? $this->pool->listSessionPublishers(limit: self::MOST)->answer() : null);
    }

    /**
     * Ask, in the request's pool, for the places a session's edit form ticks, where it draws them
     * ({@see forChange()}). It sends nothing.
     *
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Session  $session  The session, as readSession answered it.
     * @return ?PendingCall<SessionPublisherList> Null where the form reads no place, and nothing was asked.
     */
    public function askForChange(ApiPool $pool, Session $session): ?PendingCall
    {
        return $this->readsForChange($session) ? $pool->listSessionPublishers(limit: self::MOST) : null;
    }

    /**
     * The ticks of a session's edit form, from the places as they were answered ({@see forChange()}).
     *
     * @param  Session  $session  The session, as readSession answered it.
     * @param  SessionPublisherList|Refusal|null  $answered  listSessionPublishers's answer; null where it was not read.
     */
    public function forChangeAnswered(Session $session, SessionPublisherList|Refusal|null $answered): ListingFieldset
    {
        if (! $this->person->mayCall('listSessionPublishers')) {
            return new ListingFieldset(false);
        }
        if ($session->firstOfRunId !== null && $session->firstOfRunId !== $session->id) {
            return new ListingFieldset(true, firstOfRunId: $session->firstOfRunId);
        }
        $places = $this->placesOf($answered ?? $this->pool->listSessionPublishers(limit: self::MOST)->answer());
        if ($places instanceof ListingFieldset) {
            return $places;
        }
        $type = self::typeOf($session);
        $defaults = [];
        foreach ($places as $place) {
            $defaults[$place->id] = $place->defaults;
        }
        $ticks = [];
        if ($session->listings === null) {
            foreach ($places as $place) {
                $ticks[] = new ListingTick($place->id, $place->name, $place->defaults, [$type => self::defaultOf($place->defaults, $type)]);
            }
        } else {
            foreach ($session->listings as $listing) {
                $ticks[] = new ListingTick($listing->publisher->id, $listing->publisher->name, $defaults[$listing->publisher->id] ?? null, [$type => $listing->posted]);
            }
        }

        return new ListingFieldset(true, $ticks, [$type]);
    }

    /**
     * The choices a new session's form sends: each place drawn whose tick differs from its default for the
     * type of session the form is sent as.
     *
     * @param  Request  $request  The form's request.
     * @param  bool  $general  Whether the session is of an Event program.
     * @return list<CreateSessionRequestListingChoices>|Omitted Omitted where the form drew no tick.
     */
    public static function toCreate(Request $request, bool $general): array|Omitted
    {
        $read = self::read($request, $general);
        if ($read === null) {
            return Omitted::Field;
        }

        return array_map(static fn (array $choice): CreateSessionRequestListingChoices => new CreateSessionRequestListingChoices($choice[0], $choice[1]), $read['choices']);
    }

    /**
     * The choices a session's edit form sends: as a new session's, and only where a tick was changed from
     * how it was drawn.
     *
     * @param  Request  $request  The form's request.
     * @param  bool  $general  Whether the session is of an Event program.
     * @return list<ChangeSessionRequestListingChoices>|Omitted Omitted where the form drew no tick, or none was changed.
     */
    public static function toChange(Request $request, bool $general): array|Omitted
    {
        $read = self::read($request, $general);
        if ($read === null || ! $read['changed']) {
            return Omitted::Field;
        }

        return array_map(static fn (array $choice): ChangeSessionRequestListingChoices => new ChangeSessionRequestListingChoices($choice[0], $choice[1]), $read['choices']);
    }

    /**
     * The places, by name, or what the fieldset says in their place.
     *
     * @param  ?PendingCall<SessionPublisherList>  $asked  The places, asked ({@see askForNew()}); null to read them here.
     * @return list<SessionPublisher>|ListingFieldset
     */
    private function places(?PendingCall $asked = null): array|ListingFieldset
    {
        if (! $this->person->mayCall('listSessionPublishers')) {
            return new ListingFieldset(false);
        }

        return $this->placesOf(($asked ?? $this->pool->listSessionPublishers(limit: self::MOST))->answer());
    }

    /**
     * The places a new session may be listed at, added to the request's pool, as {@see forNew()} reads them;
     * null where the person may not list them.
     *
     * @return ?PendingCall<SessionPublisherList>
     */
    public function askForNew(): ?PendingCall
    {
        return $this->person->mayCall('listSessionPublishers') ? $this->pool->listSessionPublishers(limit: self::MOST) : null;
    }

    /**
     * The places from listSessionPublishers's answer, or what the fieldset says in their place.
     *
     * @param  SessionPublisherList|Refusal  $places  The answer.
     * @return list<SessionPublisher>|ListingFieldset
     */
    private function placesOf(SessionPublisherList|Refusal $places): array|ListingFieldset
    {
        if ($places instanceof Refusal) {
            return new ListingFieldset(true, refusal: $this->refusals->forPerson($places, 'listSessionPublishers'));
        }

        return $places->items;
    }

    /**
     * Whether a session's edit form reads the places: where the person may, and the session is no later session
     * of a run, whose places are the first's.
     *
     * @param  Session  $session  The session, as readSession answered it.
     */
    private function readsForChange(Session $session): bool
    {
        return $this->person->mayCall('listSessionPublishers') && ($session->firstOfRunId === null || $session->firstOfRunId === $session->id);
    }

    /**
     * The ticks as the form sent them, each place's against its default for the type its tick was drawn for:
     * the one type a session's edit form draws, its own, or of the two New session draws before its program
     * is known, the type sent.
     *
     * @param  Request  $request  The form's request.
     * @param  bool  $general  Whether the form is sent for a session of an Event program, where it drew both types.
     * @return ?array{choices: list<array{0: string, 1: bool}>, changed: bool} Null where the form drew no tick.
     */
    private static function read(Request $request, bool $general): ?array
    {
        $sent = $request->input(self::FIELD);
        if (! is_array($sent) || $sent === []) {
            return null;
        }
        $type = $general ? self::EVENT_TYPE : self::CLASS_TYPE;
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
            $default = is_array($row['default'] ?? null) ? ($row['default'][$drawnAs] ?? null) : null;
            if (! in_array($default, ['1', '0'], true) || $posted !== ($default === '1')) {
                $choices[] = [(string) $id, $posted];
            }
            $drawn = $row['drawn'] ?? null;
            $changed = $changed || ! in_array($drawn, ['1', '0'], true) || $posted !== ($drawn === '1');
        }

        return $drawnAny ? ['choices' => $choices, 'changed' => $changed] : null;
    }

    /**
     * A place's default for a type of session; on where it is not known, as the server reads it.
     *
     * @param  ?SessionPublisherDefaults  $defaults  The place's defaults.
     * @param  string  $type  The type of session.
     */
    private static function defaultOf(?SessionPublisherDefaults $defaults, string $type): bool
    {
        if ($defaults === null) {
            return true;
        }

        return $type === self::CLASS_TYPE ? $defaults->class : $defaults->event;
    }

    /**
     * The type of session of a session, as the defaults name it: its program's type.
     *
     * @param  Session  $session  The session.
     */
    private static function typeOf(Session $session): string
    {
        return $session->type === ProgramType::Event ? self::EVENT_TYPE : self::CLASS_TYPE;
    }

    /**
     * A session's listings by their place's id.
     *
     * @param  list<SessionListing>  $listings  The listings.
     * @return array<string, SessionListing>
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
