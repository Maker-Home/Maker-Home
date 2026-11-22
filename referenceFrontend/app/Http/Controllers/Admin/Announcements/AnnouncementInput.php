<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\Omitted;
use App\ApiClient\PostAnnouncementRequest;
use App\ApiClient\PostAnnouncementRequestChannels;
use App\ApiClient\SharedPlaceInput;
use App\Support\Admin\IdempotencyKeys;

/**
 * What the form of a new announcement sent (docs/design.md MSG-12), as postAnnouncement takes it: the
 * title and the body as typed; Website, a box of its own (`where[website]`); each channel ticked, a box of
 * its own (`channels[email]`); and each shared place ticked (`places[]`, {@see AnnouncementPlace}). A place
 * whose value cannot be read is left out, so nothing is sent that the form did not draw. The confirm
 * carries all of it, with the form's idempotency key, as hidden fields ({@see self::hidden()}), so the
 * press that posts sends exactly what the confirm named.
 */
final readonly class AnnouncementInput
{
    /**
     * How many days after the day of the post an announcement ends, at the end of that day where the
     * organization is, so every press of one form on one day sends the same end. The screens package
     * replaces it with the form's Ends.
     */
    public const int ENDS_AFTER_DAYS = 30;

    /** The field of the boxes of where it is shown beside the homepage. */
    public const string WHERE = 'where';

    /** The box of the website, under {@see self::WHERE}. */
    public const string WEBSITE = 'website';

    /** The field of the channels' boxes. */
    public const string CHANNELS = 'channels';

    /** The field of the shared places' boxes. */
    public const string PLACES = 'places';

    /**
     * @param  string  $title  The title typed.
     * @param  string  $body  The body typed.
     * @param  bool  $onWebsite  Whether Website was ticked.
     * @param  list<PostAnnouncementRequestChannels>  $channels  The channels ticked, in their fixed order.
     * @param  list<AnnouncementPlace>  $places  The shared places ticked, each once, in the order sent.
     * @param  string  $idempotencyKey  The form's idempotency key; empty where none was sent.
     */
    public function __construct(
        public string $title,
        public string $body,
        public bool $onWebsite,
        public array $channels,
        public array $places,
        public string $idempotencyKey,
    ) {}

    /**
     * The form as it was sent, or as it was kept for the page drawn after a refusal.
     *
     * @param  array<array-key, mixed>  $fields  The form's fields.
     */
    public static function fromFields(array $fields): self
    {
        $where = is_array($fields[self::WHERE] ?? null) ? $fields[self::WHERE] : [];
        $ticked = is_array($fields[self::CHANNELS] ?? null) ? $fields[self::CHANNELS] : [];
        $sentPlaces = is_array($fields[self::PLACES] ?? null) ? $fields[self::PLACES] : [];
        $places = [];
        foreach ($sentPlaces as $value) {
            $place = is_string($value) ? AnnouncementPlace::fromValue($value) : null;
            if ($place !== null && array_filter($places, static fn (AnnouncementPlace $one): bool => $one->isSameAs($place)) === []) {
                $places[] = $place;
            }
        }
        $text = static fn (string $field): string => is_string($fields[$field] ?? null) ? $fields[$field] : '';

        return new self(
            $text('title'),
            $text('body'),
            ($where[self::WEBSITE] ?? null) === '1',
            array_values(array_filter(PostAnnouncementRequestChannels::cases(), static fn (PostAnnouncementRequestChannels $channel): bool => ($ticked[$channel->value] ?? null) === '1')),
            $places,
            $text(IdempotencyKeys::FIELD),
        );
    }

    /**
     * The body of postAnnouncement: shown from now to the end of the day {@see self::ENDS_AFTER_DAYS} days on,
     * to everyone on the website where Website is ticked and to those signed in otherwise; the channels and
     * the places left out where none is ticked.
     *
     * @param  \DateTimeImmutable  $now  The moment of the post.
     * @param  \DateTimeZone  $zone  The organization's time zone, whose days the end keeps to.
     */
    public function toPost(\DateTimeImmutable $now, \DateTimeZone $zone): PostAnnouncementRequest
    {
        return new PostAnnouncementRequest(
            $this->title,
            $this->body,
            $now->setTimezone($zone)->setTime(0, 0)->modify('+'.(self::ENDS_AFTER_DAYS + 1).' days'),
            $this->onWebsite ? AnnouncementWebsiteVisibility::Everyone : AnnouncementWebsiteVisibility::SignedIn,
            channels: $this->channels === [] ? Omitted::Field : $this->channels,
            sharedPlaces: $this->places === [] ? Omitted::Field : array_map(static fn (AnnouncementPlace $place): SharedPlaceInput => new SharedPlaceInput($place->pluginId, $place->place), $this->places),
        );
    }

    /**
     * Whether a channel is ticked.
     *
     * @param  PostAnnouncementRequestChannels  $channel  The channel.
     */
    public function ticks(PostAnnouncementRequestChannels $channel): bool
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
        return array_filter($this->places, static fn (AnnouncementPlace $one): bool => $one->isSameAs($place)) !== [];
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
            ['name' => IdempotencyKeys::FIELD, 'value' => $this->idempotencyKey],
        ];
        if ($this->onWebsite) {
            $fields[] = ['name' => self::WHERE.'['.self::WEBSITE.']', 'value' => '1'];
        }
        foreach ($this->channels as $channel) {
            $fields[] = ['name' => self::CHANNELS.'['.$channel->value.']', 'value' => '1'];
        }
        foreach ($this->places as $place) {
            $fields[] = ['name' => self::PLACES.'[]', 'value' => $place->value()];
        }

        return $fields;
    }
}
