<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ClosureAnnouncementInputChannels;
use App\ApiClient\Omitted;
use App\ApiClient\PersistentPlaceInput;
use App\ApiClient\PostAnnouncementRequest;
use App\ApiClient\RefusalCode;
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
 * ({@see self::hidden()}), so the press that posts sends exactly what the confirm named.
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
     * @param  list<ClosureAnnouncementInputChannels>  $channels  The channels ticked, in their fixed order.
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
            array_values(array_filter(ClosureAnnouncementInputChannels::cases(), static fn (ClosureAnnouncementInputChannels $channel): bool => ($ticked[$channel->value] ?? null) === '1')),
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
            return new ShownRefusal(RefusalCode::Malformed->value, self::NO_END, [self::ENDS => self::NO_END]);
        }

        return new PostAnnouncementRequest(
            $this->title,
            $this->body,
            $endsAt,
            $this->websiteVisibility,
            startsAt: $startsAt ?? Omitted::Field,
            channels: $this->channels === [] ? Omitted::Field : $this->channels,
            sharedPlaces: $this->places === [] ? Omitted::Field : array_map(static fn (AnnouncementPlace $place): SharedPlaceInput => new SharedPlaceInput($place->pluginId, $place->place), $this->places),
            persistentPlaces: $this->persistentPlaces === [] ? Omitted::Field : array_map(static fn (AnnouncementPlace $place): PersistentPlaceInput => new PersistentPlaceInput($place->pluginId, $place->place), $this->persistentPlaces),
        );
    }

    /**
     * Whether a channel is ticked.
     *
     * @param  ClosureAnnouncementInputChannels  $channel  The channel.
     */
    public function ticks(ClosureAnnouncementInputChannels $channel): bool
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
     * The form as hidden fields, by name, for the confirm to carry: every field as the form sent it.
     *
     * @return list<array{name: string, value: string}>
     */
    public function hidden(): array
    {
        $fields = [
            ['name' => 'title', 'value' => $this->title],
            ['name' => 'body', 'value' => $this->body],
            ['name' => self::STARTS, 'value' => $this->startsAt],
            ['name' => self::STARTS_SHOWN, 'value' => $this->startsAtShown],
            ['name' => self::ENDS, 'value' => $this->endsAt],
            ['name' => self::WEBSITE, 'value' => $this->websiteVisibility->value],
            ['name' => IdempotencyKeys::FIELD, 'value' => $this->idempotencyKey],
        ];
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
