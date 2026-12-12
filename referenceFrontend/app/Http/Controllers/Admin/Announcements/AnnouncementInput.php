<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementChannel;
use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ClosureAnnouncementInput;
use App\ApiClient\Omitted;
use App\ApiClient\PinnedDestinationInput;
use App\ApiClient\PostAnnouncementRequest;
use App\ApiClient\RefusalCode;
use App\ApiClient\ReopeningAnnouncementInput;
use App\ApiClient\TransportDestinationInput;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;

/**
 * What the form of a new announcement sent (docs/design.md MSG-12), as postAnnouncement takes it: the
 * title and the body as typed; Starts as typed, with the value the field was drawn with; Ends as typed;
 * Website, one of two radios; each channel ticked, a box of its own (`channels[email]`); each destination
 * ticked (`destinations[]`, {@see AnnouncementDestination}); and each pinned destination ticked (`pinnedDestinations[]`,
 * valued as a destination's tick). A destination whose value cannot be read is left out, so nothing is sent that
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

    /** The field of the destinations' boxes. */
    public const string PLACES = 'destinations';

    /** The field of the pinned destinations' boxes. */
    public const string PERSISTENT = 'pinnedDestinations';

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
     * @param  list<AnnouncementDestination>  $destinations  The destinations ticked, each once, in the order sent.
     * @param  list<AnnouncementDestination>  $pinnedDestinations  The pinned destinations ticked, each once, in the order sent.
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
        public array $destinations,
        public array $pinnedDestinations,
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
     * was drawn, or empty, means now and is left out; the channels and the destinations left out where none is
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
            destinations: $this->destinationsSent(),
            pinnedDestinations: $this->pinnedDestinationsSent(),
        );
    }

    /**
     * The announcement of declareClosure, which runs from the declaration to the closure's end: the title,
     * the body and the website's choice, with the channels and the destinations left out where none is ticked.
     */
    public function toClosureAnnouncement(): ClosureAnnouncementInput
    {
        return new ClosureAnnouncementInput(
            $this->title,
            $this->body,
            $this->websiteVisibility,
            channels: $this->channelsSent(),
            destinations: $this->destinationsSent(),
            pinnedDestinations: $this->pinnedDestinationsSent(),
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
            destinations: $this->destinationsSent(),
            pinnedDestinations: $this->pinnedDestinationsSent(),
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
     * Whether a destination is ticked.
     *
     * @param  AnnouncementDestination  $destination  The destination.
     */
    public function ticksDestination(AnnouncementDestination $destination): bool
    {
        return self::holds($this->destinations, $destination);
    }

    /**
     * Whether a pinned destination is ticked.
     *
     * @param  AnnouncementDestination  $destination  The destination.
     */
    public function ticksPin(AnnouncementDestination $destination): bool
    {
        return self::holds($this->pinnedDestinations, $destination);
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
        foreach ($this->destinations as $destination) {
            $fields[] = ['name' => self::PLACES.'[]', 'value' => $destination->value()];
        }
        foreach ($this->pinnedDestinations as $destination) {
            $fields[] = ['name' => self::PERSISTENT.'[]', 'value' => $destination->value()];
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
     * The destinations ticked, as an operation takes them; left out where none is.
     *
     * @return list<TransportDestinationInput>|Omitted
     */
    private function destinationsSent(): array|Omitted
    {
        return $this->destinations === [] ? Omitted::Field : array_map(static fn (AnnouncementDestination $destination): TransportDestinationInput => new TransportDestinationInput($destination->pluginId, $destination->destination), $this->destinations);
    }

    /**
     * The pinned destinations ticked, as an operation takes them; left out where none is.
     *
     * @return list<PinnedDestinationInput>|Omitted
     */
    private function pinnedDestinationsSent(): array|Omitted
    {
        return $this->pinnedDestinations === [] ? Omitted::Field : array_map(static fn (AnnouncementDestination $destination): PinnedDestinationInput => new PinnedDestinationInput($destination->pluginId, $destination->destination), $this->pinnedDestinations);
    }

    /**
     * The destinations a field of ticks sent, each once, in the order sent; a value that cannot be read is left out.
     *
     * @param  array<array-key, mixed>  $sent  What the field sent: tick values.
     * @return list<AnnouncementDestination>
     */
    private static function placesOf(array $sent): array
    {
        $destinations = [];
        foreach ($sent as $value) {
            $destination = is_string($value) ? AnnouncementDestination::fromValue($value) : null;
            if ($destination !== null && ! self::holds($destinations, $destination)) {
                $destinations[] = $destination;
            }
        }

        return $destinations;
    }

    /**
     * Whether a list of destinations holds a destination.
     *
     * @param  list<AnnouncementDestination>  $destinations  The list.
     * @param  AnnouncementDestination  $destination  The destination.
     */
    private static function holds(array $destinations, AnnouncementDestination $destination): bool
    {
        return array_filter($destinations, static fn (AnnouncementDestination $one): bool => $one->isSameAs($destination)) !== [];
    }
}
