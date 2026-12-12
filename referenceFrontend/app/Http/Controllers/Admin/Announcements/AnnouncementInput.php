<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementChannel;
use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ClosureAnnouncementInput;
use App\ApiClient\Omitted;
use App\ApiClient\PersistentPlaceInput;
use App\ApiClient\PostAnnouncementRequest;
use App\ApiClient\RefusalCode;
use App\ApiClient\ReopeningAnnouncementInput;
use App\ApiClient\SharedPlaceInput;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;

/**
 * What the form of a new announcement sent (docs/design.md MSG-12), as postAnnouncement takes it: the
 * title and the body as typed; Starts as typed, with the value the field was drawn with; Ends as typed;
 * Website, one of two radios; each channel ticked, a box of its own (`channels[email]`); each shared place
 * ticked (`places[]`, {@see AnnouncementPlace}); and each persistent place ticked (`persistentPlaces[]`,
 * valued as a shared place's tick). A place whose value cannot be read is left out, so nothing is sent that
 * the form did not draw. The confirm carries all of it, with the form's idempotency key, as hidden fields
 * ({@see self::hidden()}), so the press that posts sends exactly what the confirm named. The closure's forms
 * take the same fields, for the announcement a closure is declared with ({@see self::toClosureAnnouncement()})
 * and the one it is lifted with ({@see self::toReopening()}).
 */
final readonly class AnnouncementInput
{
    /** The field of Starts. */
    public const string STARTS = 'startsAt';

    /** The field that carries the value Starts was drawn with. */
    public const string STARTS_SHOWN = 'startsAtShown';

    /** The field of Ends. */
    public const string ENDS = 'endsAt';

    /** The field of the website's radios. */
    public const string WEBSITE = 'websiteVisibility';

    /** The field of the channels' boxes. */
    public const string CHANNELS = 'channels';

    /** The field of the shared places' boxes. */
    public const string PLACES = 'places';

    /** The field of the persistent places' boxes. */
    public const string PERSISTENT = 'persistentPlaces';

    /** What the form says of an empty Ends. */
    public const string NO_END = 'Give the date and time it ends.';

    /**
     * @param  string  $title  The title typed.
     * @param  string  $body  The body typed.
     * @param  string  $startsAt  Starts as typed.
     * @param  string  $startsAtShown  The value Starts was drawn with.
     * @param  string  $endsAt  Ends as typed.
     * @param  AnnouncementWebsiteVisibility  $websiteVisibility  The website's radio chosen.
     * @param  list<AnnouncementChannel>  $channels  The channels ticked, in their fixed order.
     * @param  list<AnnouncementPlace>  $places  The shared places ticked, each once, in the order sent.
     * @param  list<AnnouncementPlace>  $persistentPlaces  The persistent places ticked, each once, in the order sent.
     * @param  string  $idempotencyKey  The form's idempotency key; empty where none was sent.
     */
    public function __construct(
        public string $title,
        public string $body,
        public string $startsAt,
        public string $startsAtShown,
        public string $endsAt,
        public AnnouncementWebsiteVisibility $websiteVisibility,
        public array $channels,
        public array $places,
        public array $persistentPlaces,
        public string $idempotencyKey,
    ) {}

    /**
     * A form opened afresh with a title, a body and a website choice of its own, and nothing else.
     *
     * @param  string  $title  The title.
     * @param  string  $body  The body.
     * @param  AnnouncementWebsiteVisibility  $websiteVisibility  The website's radio chosen.
     */
    public static function fresh(string $title, string $body, AnnouncementWebsiteVisibility $websiteVisibility): self
    {
        return new self($title, $body, '', '', '', $websiteVisibility, [], [], [], '');
    }

    /**
     * The form as it was sent, or as it was kept for the page drawn after a refusal.
     *
     * @param  array<array-key, mixed>  $fields  The form's fields.
     */
    public static function fromFields(array $fields): self
    {
        $ticked = is_array($fields[self::CHANNELS] ?? null) ? $fields[self::CHANNELS] : [];
        $text = static fn (string $field): string => is_string($fields[$field] ?? null) ? $fields[$field] : '';

        return new self(
            $text('title'),
            $text('body'),
            $text(self::STARTS),
            $text(self::STARTS_SHOWN),
            $text(self::ENDS),
            $text(self::WEBSITE) === AnnouncementWebsiteVisibility::Everyone->value ? AnnouncementWebsiteVisibility::Everyone : AnnouncementWebsiteVisibility::SignedIn,
            array_values(array_filter(AnnouncementChannel::cases(), static fn (AnnouncementChannel $channel): bool => ($ticked[$channel->value] ?? null) === '1')),
            self::placesOf(is_array($fields[self::PLACES] ?? null) ? $fields[self::PLACES] : []),
            self::placesOf(is_array($fields[self::PERSISTENT] ?? null) ? $fields[self::PERSISTENT] : []),
            $text(IdempotencyKeys::FIELD),
        );
    }

    /**
     * The body of postAnnouncement, with Starts and Ends read in the organization's time: Starts sent as it
     * was drawn, or empty, means now and is left out; the channels and the places left out where none is
     * ticked.
     *
     * @param  OrganizationTime  $time  Reads the moments typed.
     * @return PostAnnouncementRequest|ShownRefusal The body; a refusal that marks Starts or Ends where one
     *                                              cannot be read or Ends is empty.
     */
    public function toPost(OrganizationTime $time): PostAnnouncementRequest|ShownRefusal
    {
        $startsAt = trim($this->startsAt) === '' || $this->startsAt === $this->startsAtShown ? null : $time->fromField($this->startsAt, self::STARTS);
        if ($startsAt instanceof ShownRefusal) {
            return $startsAt;
        }
        $endsAt = $time->fromField($this->endsAt, self::ENDS);
        if ($endsAt instanceof ShownRefusal) {
            return $endsAt;
        }
        if ($endsAt === null) {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, self::NO_END, [self::ENDS => self::NO_END]);
        }

        return new PostAnnouncementRequest(
            $this->title,
            $this->body,
            $endsAt,
            $this->websiteVisibility,
            startsAt: $startsAt ?? Omitted::Field,
            channels: $this->channelsSent(),
            sharedPlaces: $this->sharedPlacesSent(),
            persistentPlaces: $this->persistentPlacesSent(),
        );
    }

    /**
     * The announcement of declareClosure, which runs from the declaration to the closure's end: the title,
     * the body and the website's choice, with the channels and the places left out where none is ticked.
     */
    public function toClosureAnnouncement(): ClosureAnnouncementInput
    {
        return new ClosureAnnouncementInput(
            $this->title,
            $this->body,
            $this->websiteVisibility,
            channels: $this->channelsSent(),
            sharedPlaces: $this->sharedPlacesSent(),
            persistentPlaces: $this->persistentPlacesSent(),
        );
    }

    /**
     * The reopening announcement of liftClosure, which runs from the lifting until Ends, read in the
     * organization's time as {@see self::toPost()} reads it.
     *
     * @param  OrganizationTime  $time  Reads Ends.
     * @return ReopeningAnnouncementInput|ShownRefusal The announcement; a refusal that marks Ends where it
     *                                                 cannot be read or is empty.
     */
    public function toReopening(OrganizationTime $time): ReopeningAnnouncementInput|ShownRefusal
    {
        $endsAt = $time->fromField($this->endsAt, self::ENDS);
        if ($endsAt instanceof ShownRefusal) {
            return $endsAt;
        }
        if ($endsAt === null) {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, self::NO_END, [self::ENDS => self::NO_END]);
        }

        return new ReopeningAnnouncementInput(
            $this->title,
            $this->body,
            $endsAt,
            $this->websiteVisibility,
            channels: $this->channelsSent(),
            sharedPlaces: $this->sharedPlacesSent(),
            persistentPlaces: $this->persistentPlacesSent(),
        );
    }

    /**
     * Whether a channel is ticked.
     *
     * @param  AnnouncementChannel  $channel  The channel.
     */
    public function ticks(AnnouncementChannel $channel): bool
    {
        return in_array($channel, $this->channels, true);
    }

    /**
     * Whether a shared place is ticked.
     *
     * @param  AnnouncementPlace  $place  The place.
     */
    public function ticksPlace(AnnouncementPlace $place): bool
    {
        return self::holds($this->places, $place);
    }

    /**
     * Whether a persistent place is ticked.
     *
     * @param  AnnouncementPlace  $place  The place.
     */
    public function ticksPersistent(AnnouncementPlace $place): bool
    {
        return self::holds($this->persistentPlaces, $place);
    }

    /**
     * The form as hidden fields, by name, for the next page to carry: every field as the form sent it.
     *
     * @param  bool  $withPeriodAndKey  Whether Starts, the value it was drawn with, Ends and the form's key
     *                                  are carried; false where the form's own fields of those names are
     *                                  another's, as the closure's period and key are.
     * @return list<array{name: string, value: string}>
     */
    public function hidden(bool $withPeriodAndKey = true): array
    {
        $fields = [
            ['name' => 'title', 'value' => $this->title],
            ['name' => 'body', 'value' => $this->body],
        ];
        if ($withPeriodAndKey) {
            $fields[] = ['name' => self::STARTS, 'value' => $this->startsAt];
            $fields[] = ['name' => self::STARTS_SHOWN, 'value' => $this->startsAtShown];
            $fields[] = ['name' => self::ENDS, 'value' => $this->endsAt];
        }
        $fields[] = ['name' => self::WEBSITE, 'value' => $this->websiteVisibility->value];
        if ($withPeriodAndKey) {
            $fields[] = ['name' => IdempotencyKeys::FIELD, 'value' => $this->idempotencyKey];
        }
        foreach ($this->channels as $channel) {
            $fields[] = ['name' => self::CHANNELS.'['.$channel->value.']', 'value' => '1'];
        }
        foreach ($this->places as $place) {
            $fields[] = ['name' => self::PLACES.'[]', 'value' => $place->value()];
        }
        foreach ($this->persistentPlaces as $place) {
            $fields[] = ['name' => self::PERSISTENT.'[]', 'value' => $place->value()];
        }

        return $fields;
    }

    /**
     * The channels ticked, as an operation takes them; left out where none is.
     *
     * @return list<AnnouncementChannel>|Omitted
     */
    private function channelsSent(): array|Omitted
    {
        return $this->channels === [] ? Omitted::Field : $this->channels;
    }

    /**
     * The shared places ticked, as an operation takes them; left out where none is.
     *
     * @return list<SharedPlaceInput>|Omitted
     */
    private function sharedPlacesSent(): array|Omitted
    {
        return $this->places === [] ? Omitted::Field : array_map(static fn (AnnouncementPlace $place): SharedPlaceInput => new SharedPlaceInput($place->pluginId, $place->place), $this->places);
    }

    /**
     * The persistent places ticked, as an operation takes them; left out where none is.
     *
     * @return list<PersistentPlaceInput>|Omitted
     */
    private function persistentPlacesSent(): array|Omitted
    {
        return $this->persistentPlaces === [] ? Omitted::Field : array_map(static fn (AnnouncementPlace $place): PersistentPlaceInput => new PersistentPlaceInput($place->pluginId, $place->place), $this->persistentPlaces);
    }

    /**
     * The places a field of ticks sent, each once, in the order sent; a value that cannot be read is left out.
     *
     * @param  array<array-key, mixed>  $sent  What the field sent: tick values.
     * @return list<AnnouncementPlace>
     */
    private static function placesOf(array $sent): array
    {
        $places = [];
        foreach ($sent as $value) {
            $place = is_string($value) ? AnnouncementPlace::fromValue($value) : null;
            if ($place !== null && ! self::holds($places, $place)) {
                $places[] = $place;
            }
        }

        return $places;
    }

    /**
     * Whether a list of places holds a place.
     *
     * @param  list<AnnouncementPlace>  $places  The list.
     * @param  AnnouncementPlace  $place  The place.
     */
    private static function holds(array $places, AnnouncementPlace $place): bool
    {
        return array_filter($places, static fn (AnnouncementPlace $one): bool => $one->isSameAs($place)) !== [];
    }
}
