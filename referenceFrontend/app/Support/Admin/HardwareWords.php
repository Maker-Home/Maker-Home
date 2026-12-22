<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\AccessCredentialType;
use App\ApiClient\CannotUnlockReason;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareLayout;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\HardwareRelease;
use App\ApiClient\HardwareState;
use App\ApiClient\HardwareType;
use App\Support\Hardware\PresenceWords;

/**
 * What the Hardware page says of a piece of hardware (docs/design.md D38, INT-14, ACC-24): its type,
 * the types of credential it reads, its location, its status, the tool session its key holds open (ACC-9), when it was last seen, its version, its screen and what it says it shows, in plain words;
 * and of the releases it takes and the faults it reports (HW-15); and whether it is unlocked, and why it cannot be (HW-16). Every word is worked out from what the
 * API answered, and decides nothing.
 */
final readonly class HardwareWords
{
    /** What Edit says under Reads where the piece reads a type this page does not know, so Reads is not sent. */
    public const string UNKNOWN_READS = 'It reads a type this page does not know, so what it reads cannot be changed here.';

    /** What a legacy piece's status says beside it where the setting was read and is off (SEC-68). */
    public const string PLAIN_HTTP_OFF = 'Plain HTTP is off, so its calls are refused.';

    /** The setting that lets legacy hardware call over plain HTTP (SEC-68). */
    public const string PLAIN_HTTP_SETTING = 'legacyHardwarePlainHttpEnabled';

    /** What Set up says under the address of a piece whose key is sent (HW-4). */
    public const string SEND_HINT = 'Its address on the building\'s network, such as 192.0.2.20. Switch it on within the hour before you send.';

    /** What Set up says of a key that is sent (HW-4). */
    public const string SEND_WORDS = 'Send makes its key and sends it to that address. The key crosses the network unencrypted. It is shown once as text too.';

    /** Under the settings of a piece whose key is sent: how its settings reach it (HW-17). */
    public const string SETTINGS_SENT = 'The reader takes these by itself within a minute of Save. Before it is set up, they go to it with its key.';

    /** The value of a type's key delivery that sends the key to the piece (HW-4). */
    private const string KEY_SENT = 'sent';

    /** The value of a type's key delivery that shows the key as text alone, to be typed into its program on the server host (HW-4). */
    private const string KEY_TYPED = 'typed';

    /** What the key page says of a key shown for a device, where its type has no words of its own here (HW-4). */
    public const string KEY_WAY = 'Hold this up to the device\'s scanner, or type the key and the address on the device.';

    /**
     * The command that sets a camera barcode reader up on the server host, as the service account, from
     * the checkout, by the names production's install gives them (HW-18, production/README.md).
     */
    public const string CAMERA_SET_UP = 'sudo -iu makerhome /opt/makerhome/referenceRTSPBarcodeReader/bin/rtspBarcodeReader -setUp';

    /** The command that sets a wall display up, run on the display over SSH (HW-14, referenceWallDisplay/README.md). */
    public const string WALL_DISPLAY_SET_UP = 'sudo makerhome-wall-display -setUp';

    /** What a hardware setting's choice says for the hardware it names where the person may not see that hardware. */
    public const string HARDWARE_NOT_SEEN = 'Hardware you can\'t see';

    /** What a secret setting's field says: what is typed replaces what is set, and nothing typed keeps it. */
    public const string SECRET_KEPT = 'Type a new one to replace it. Left empty, it stays as it is.';

    /** How a time of day reads, as "6:04 PM". */
    private const string TIME = 'g:i A';

    /** The most characters of a fault's text a row shows; the whole text is its title. */
    private const int FAULT_SHOWN = 120;

    /** The most characters of an address a piece shows that a line holds; the whole address is its title. */
    private const int URL_SHOWN = 60;

    /** The code of a wall display's fault that the page it shows is not answering (HW-14). */
    private const string PAGE_NOT_ANSWERING = 'pageNotAnswering';

    /** The code of a piece's fault that its browser is not running. */
    private const string BROWSER_NOT_RUNNING = 'browserNotRunning';

    /**
     * A type in words.
     *
     * @param  HardwareType|string  $type  The type, as a case of the client's enum or as the text the API sent.
     */
    public static function type(HardwareType|string $type): string
    {
        return match ($type) {
            HardwareType::Reader => 'Reader',
            HardwareType::WallDisplay => 'Wall display',
            HardwareType::LegacyReader => 'Legacy reader',
            HardwareType::CameraBarcodeReader => 'Camera barcode reader',
            default => Words::of($type),
        };
    }

    /**
     * Whether a piece is of a type that states plain HTTP, which makes it legacy hardware (SEC-68), as the
     * client's catalogue says; false for a type this frontend does not know.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function plainHttp(Hardware $hardware): bool
    {
        return $hardware->type instanceof HardwareType && $hardware->type->plainHttp();
    }

    /**
     * Whether a piece's type says its key is sent to it, since it has no scanner, rather than shown (HW-4).
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function keySent(Hardware $hardware): bool
    {
        return self::typeSendsKey($hardware->type);
    }

    /**
     * Whether a type says a piece of it is sent its key (HW-4); false for a type this client does not know.
     *
     * @param  HardwareType|string  $type  The type, as a case of the client's enum or as the text the API sent.
     */
    public static function typeSendsKey(HardwareType|string $type): bool
    {
        return $type instanceof HardwareType && $type->keyDelivery() === self::KEY_SENT;
    }

    /**
     * Whether a type says a piece of it is given its key as text alone, typed into its program on the
     * server host, so the key page draws no QR code and no Wi-Fi (HW-4); false for a type this client does
     * not know.
     *
     * @param  HardwareType|string|null  $type  The type, as a case of the client's enum or as the text the API sent; null for a key of no hardware.
     */
    public static function typeTypesKey(HardwareType|string|null $type): bool
    {
        return $type instanceof HardwareType && $type->keyDelivery() === self::KEY_TYPED;
    }

    /**
     * How a piece of a type takes the key the key page shows it, in its type's own words (HW-4, HW-2's
     * Given its key); the general words for a type this page has none for.
     *
     * Where the server's certificate is pinned, the words name its fingerprint too, which a scan carries
     * and a typed line ends with.
     *
     * @param  HardwareType|string|null  $type  The type, as a case of the client's enum or as the text the API sent; null for a key of no hardware.
     * @param  bool  $pinned  Whether the key's answer gives the server's certificate fingerprint.
     */
    public static function keyWay(HardwareType|string|null $type, bool $pinned = false): string
    {
        $typed = $pinned ? 'the key, one space, the server\'s address, one space and the server certificate fingerprint' : 'the key, one space and the server\'s address';

        return match (is_string($type) ? HardwareType::tryFrom($type) : $type) {
            HardwareType::Reader => 'Hold this up to the reader\'s scanner. One scan gives it the key'.($pinned ? ', the server\'s address and the server certificate fingerprint.' : ' and the server\'s address.'),
            HardwareType::CheckInTablet => 'On the tablet, open this site\'s page "'.PresenceWords::SET_UP_TITLE.'" and hold this up to its camera, or paste the key and the address there.',
            HardwareType::WallDisplay => 'On the display, over SSH, run the command below, and at "Key:" type '.$typed.'. Showing Sign an agreement, its browser then opens "'.PresenceWords::SET_UP_TITLE.'": hold this up to it, or paste the key there.',
            HardwareType::CameraBarcodeReader => 'On the server host, run the command below, and at "Key:" type '.$typed.'. The key alone does not name the server. It isn\'t shown as you type.',
            default => self::KEY_WAY,
        };
    }

    /**
     * The command a piece of a type is set up by, where it takes its key typed into a program; null for a
     * type that takes it otherwise (HW-4, HW-14, HW-18).
     *
     * @param  HardwareType|string|null  $type  The type, as a case of the client's enum or as the text the API sent; null for a key of no hardware.
     */
    public static function setUpCommand(HardwareType|string|null $type): ?string
    {
        return match (is_string($type) ? HardwareType::tryFrom($type) : $type) {
            HardwareType::WallDisplay => self::WALL_DISPLAY_SET_UP,
            HardwareType::CameraBarcodeReader => self::CAMERA_SET_UP,
            default => null,
        };
    }

    /**
     * The values of the types that may read a type of credential (ACC-24), as the client's catalogue says,
     * for a tick of Reads that fits only some types.
     *
     * @param  AccessCredentialType  $credential  The type of credential.
     * @return list<string>
     */
    public static function typesReading(AccessCredentialType $credential): array
    {
        return array_values(array_map(static fn (HardwareType $type): string => $type->value, array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => in_array($credential->value, $type->credentialTypes(), true))));
    }

    /**
     * The values of the types that may be located at a type of place, as the client's catalogue says, for
     * a choice of Location that fits only some types.
     *
     * @param  HardwareLocationType  $location  The type of place.
     * @return list<string>
     */
    public static function typesAt(HardwareLocationType $location): array
    {
        return array_values(array_map(static fn (HardwareType $type): string => $type->value, array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => in_array($location->value, $type->locationTypes(), true))));
    }

    /**
     * Why a tick of Reads is off for the types that may not read it: what each such type reads, as "A
     * legacy reader reads access cards only."; empty where every type may read it.
     *
     * @param  AccessCredentialType  $credential  The type of credential.
     */
    public static function readsOnly(AccessCredentialType $credential): string
    {
        $sentences = [];
        foreach (HardwareType::cases() as $type) {
            if (! in_array($credential->value, $type->credentialTypes(), true)) {
                $read = array_map(static fn (string $value): string => mb_strtolower(AccessRecordWords::credentialType($value)).'s', $type->credentialTypes());
                $sentences[] = 'A '.mb_strtolower(self::type($type)).' reads '.implode(' and ', $read).' only.';
            }
        }

        return implode(' ', $sentences);
    }

    /**
     * The layouts a piece's type states, in the catalogue's order; null for a type that states none, or
     * one this frontend does not know.
     *
     * @param  Hardware  $hardware  The piece.
     * @return ?list<HardwareLayout>
     */
    public static function layouts(Hardware $hardware): ?array
    {
        return $hardware->type instanceof HardwareType ? $hardware->type->layouts() : null;
    }

    /**
     * A layout in words, None for the empty one.
     *
     * @param  HardwareLayout|string  $layout  The layout, as a case of the client's enum or as the text the API sent.
     */
    public static function layout(HardwareLayout|string $layout): string
    {
        $case = $layout instanceof HardwareLayout ? $layout : HardwareLayout::tryFrom($layout);

        return match ($case) {
            HardwareLayout::WhosHere => "Who's here",
            HardwareLayout::UpcomingSessions => 'Upcoming sessions',
            HardwareLayout::WhosHereAndUpcomingSessions => "Who's here and upcoming sessions",
            HardwareLayout::SignAgreement => 'Sign an agreement',
            null => $layout === '' ? 'None' : Words::of($layout),
        };
    }

    /**
     * A piece's screen, in words: a web page's address, shortened to fit; for a type that states layouts, its
     * layout's words; for any other, the layout's name as it was set, or Default for none.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function screen(Hardware $hardware): string
    {
        $layout = $hardware->screen->layout;
        if ($hardware->screen->url !== null) {
            return self::url($hardware->screen->url);
        }
        if (self::layouts($hardware) !== null) {
            return self::layout($layout);
        }

        return $layout === '' ? 'Default' : $layout;
    }

    /**
     * The types of credential a piece reads, in words, in the order the API answered them, joined by
     * commas; each type's word is the Access record's (AccessRecordWords).
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function reads(Hardware $hardware): string
    {
        return implode(', ', array_map(AccessRecordWords::credentialType(...), $hardware->credentialTypes));
    }

    /**
     * A piece's location, in words.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function location(Hardware $hardware): string
    {
        return $hardware->location === null ? 'None' : $hardware->location->name;
    }

    /**
     * A piece's status, in words: the state the server worked out, or the text of one a newer server
     * sent, read as words.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function status(Hardware $hardware): string
    {
        return match ($hardware->state) {
            HardwareState::Online => 'Online',
            HardwareState::Offline => 'Offline',
            HardwareState::NotSetUp => 'Not set up',
            HardwareState::Revoked => 'Revoked',
            HardwareState::Retired => 'Deleted',
            default => Words::of($hardware->state),
        };
    }

    /**
     * The tool session a piece's key opened, in words: "In use until 6:04 PM", by when it ends, in the
     * organization's time zone; null where none is open (docs/design.md ACC-9).
     *
     * @param  Hardware  $hardware  The piece.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function session(Hardware $hardware, \DateTimeZone $zone): ?string
    {
        return $hardware->session === null ? null : 'In use until '.$hardware->session->endsAt->setTimezone($zone)->format(self::TIME);
    }

    /**
     * What a piece said it shows, from its last report, in words (docs/design.md HW-14, HW-15): "Showing Who's
     * here since 2:14 PM", naming the screen its record names where the address is the piece's own page, or
     * the site's hardware page while the screen is Sign an agreement, and the address shortened to fit
     * otherwise; for a piece that is not online, "Last reported showing … at …". Null where it said nothing,
     * or where it reports that its browser is not running, which its fault says.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @param  \DateTimeInterface  $now  The moment it is seen from, which says whether a day is today.
     */
    public static function showing(Hardware $hardware, \DateTimeZone $zone, \DateTimeInterface $now): ?string
    {
        $showing = $hardware->showing;
        if ($showing === null || self::hasFault($hardware, self::BROWSER_NOT_RUNNING)) {
            return null;
        }
        $layout = HardwareLayout::tryFrom($hardware->screen->layout);
        $what = match (true) {
            self::isOwnPage($showing->url) => $layout !== null && $layout !== HardwareLayout::SignAgreement ? self::layout($hardware->screen->layout) : 'its own screen',
            $layout === HardwareLayout::SignAgreement && self::isHardwarePage($showing->url) => self::layout($hardware->screen->layout),
            default => self::url($showing->url),
        };
        $since = $showing->since->setTimezone($zone);
        $when = $since->format('Y-m-d') === \DateTimeImmutable::createFromInterface($now)->setTimezone($zone)->format('Y-m-d') ? $since->format(self::TIME) : $since->format('M j, '.self::TIME);

        return $hardware->state === HardwareState::Online ? 'Showing '.$what.' since '.$when : 'Last reported showing '.$what.' at '.$when;
    }

    /**
     * The words of a piece's fault that its page is not answering (docs/design.md HW-14): "Not answering since
     * 2:40 PM" as the piece wrote it; null where it reports no such fault.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function notAnswering(Hardware $hardware): ?string
    {
        foreach ($hardware->faults as $fault) {
            if ($fault->code === self::PAGE_NOT_ANSWERING) {
                return self::faultShown($fault->text);
            }
        }

        return null;
    }

    /**
     * Whether a piece reports a fault of a code.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  string  $code  The fault's code.
     */
    private static function hasFault(Hardware $hardware, string $code): bool
    {
        foreach ($hardware->faults as $fault) {
            if ($fault->code === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * An address a piece shows, on one line and shortened to fit; the whole is its title.
     *
     * @param  string  $url  The address.
     */
    public static function url(string $url): string
    {
        return mb_strimwidth(self::oneLine($url), 0, self::URL_SHOWN, '…');
    }

    /**
     * Whether an address is a wall display's own page, on the device's loopback address.
     *
     * @param  string  $url  The address.
     */
    private static function isOwnPage(string $url): bool
    {
        return preg_match('#\Ahttp://(127\.0\.0\.1|localhost)(:\d+)?(/|\z)#', $url) === 1;
    }

    /**
     * Whether an address is a site's hardware page, which a wall display's browser is started on for a
     * screen the site draws.
     *
     * @param  string  $url  The address.
     */
    private static function isHardwarePage(string $url): bool
    {
        return parse_url($url, PHP_URL_PATH) === '/hardware';
    }

    /**
     * When a piece was last seen, in words, seen from a moment; null where there is nothing to say: it
     * was never seen and holds no working key.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  \DateTimeInterface  $now  The moment it is seen from.
     */
    public static function lastSeen(Hardware $hardware, \DateTimeInterface $now): ?string
    {
        $seen = $hardware->lastSeenAt;
        if ($seen !== null) {
            return 'Last seen '.self::ago($seen, $now);
        }

        return self::hasWorkingKey($hardware) ? 'Never seen' : null;
    }

    /**
     * When a piece was last seen, as the head of its page says it: "Seen 5 minutes ago", or "Never seen".
     *
     * @param  Hardware  $hardware  The piece.
     * @param  \DateTimeInterface  $now  The moment it is seen from.
     */
    public static function seen(Hardware $hardware, \DateTimeInterface $now): string
    {
        return $hardware->lastSeenAt === null ? 'Never seen' : 'Seen '.self::ago($hardware->lastSeenAt, $now);
    }

    /**
     * Until when a piece is unlocked, "Until 3:00 PM", where the organization is; null while it is locked.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function unlockedUntil(Hardware $hardware, \DateTimeZone $zone): ?string
    {
        return $hardware->unlockedUntil === null ? null : 'Until '.\DateTimeImmutable::createFromInterface($hardware->unlockedUntil)->setTimezone($zone)->format(self::TIME);
    }

    /**
     * The software a piece runs and its version, in words, or that it is not known.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function version(Hardware $hardware): string
    {
        return $hardware->software === null ? 'Unknown' : trim($hardware->software->name.' '.($hardware->software->version ?? ''));
    }

    /**
     * Whether a key of a piece works: it is online or offline.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function hasWorkingKey(Hardware $hardware): bool
    {
        return $hardware->state === HardwareState::Online || $hardware->state === HardwareState::Offline;
    }

    /**
     * How long ago a moment was, to the second under a minute.
     *
     * @param  \DateTimeInterface  $then  The moment.
     * @param  \DateTimeInterface  $now  The moment it is seen from.
     */
    private static function ago(\DateTimeInterface $then, \DateTimeInterface $now): string
    {
        $seconds = $now->getTimestamp() - $then->getTimestamp();

        return match (true) {
            $seconds <= 0 => 'just now',
            $seconds === 1 => '1 second ago',
            $seconds < 60 => $seconds.' seconds ago',
            default => HowLongAgo::of($then, $now),
        };
    }

    /**
     * Whether the server would take a set-up for a piece: it holds no working key and is not retired.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function mayBeSetUp(Hardware $hardware): bool
    {
        return $hardware->state === HardwareState::NotSetUp || $hardware->state === HardwareState::Revoked;
    }

    /**
     * Whether a piece's type takes releases, as the catalogue of types marks it; false for a type this
     * frontend does not know.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function takesReleases(Hardware $hardware): bool
    {
        return $hardware->type instanceof HardwareType && $hardware->type->takesReleases();
    }

    /**
     * Whether a piece is offered Update: its type takes releases, and it holds a working key.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function mayBeUpdated(Hardware $hardware): bool
    {
        return self::takesReleases($hardware) && self::hasWorkingKey($hardware);
    }

    /**
     * The types that take releases, in the catalogue's order, which Upload offers.
     *
     * @return list<HardwareType>
     */
    public static function releaseTypes(): array
    {
        return array_values(array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => $type->takesReleases()));
    }

    /**
     * A count of pieces of a type, in words: "1 reader", "4 readers".
     *
     * @param  HardwareType|string  $type  Their type.
     * @param  int  $count  How many.
     */
    public static function count(HardwareType|string $type, int $count): string
    {
        $word = strtolower(self::type($type));

        return $count.' '.($count === 1 ? $word : $word.'s');
    }

    /**
     * Who uploaded a release, in words: the person's name, the integration key's name where a key did, or Unknown where
     * the person is gone or the caller may not see their name.
     *
     * @param  HardwareRelease  $release  The release.
     */
    public static function uploadedBy(HardwareRelease $release): string
    {
        return $release->uploadedBy->name ?? $release->uploadedByIntegrationKey->name ?? 'Unknown';
    }

    /**
     * A text a piece sent of itself, as one line a row shows: every run of spaces and line breaks made one
     * space, and cut short where it is long. The text came from a device, so a view writes it escaped, and
     * gives the whole of it ({@see oneLine()}) as the cut line's title.
     *
     * @param  string  $text  The text.
     */
    public static function faultShown(string $text): string
    {
        return mb_strimwidth(self::oneLine($text), 0, self::FAULT_SHOWN, '…');
    }

    /**
     * A text a piece sent of itself on one line, its spaces, line breaks and control characters made one space.
     *
     * @param  string  $text  The text.
     */
    public static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $text));
    }

    /**
     * The few words a choice of the Unlock form says beside a piece that cannot be unlocked now.
     *
     * @param  CannotUnlockReason|string  $reason  The reason, as the API gave it.
     */
    public static function cannotUnlock(CannotUnlockReason|string $reason): string
    {
        return match ($reason) {
            CannotUnlockReason::NoLocation => 'No location',
            CannotUnlockReason::OutOfService => 'Out of service',
            CannotUnlockReason::Offline => 'Offline',
            CannotUnlockReason::NotSetUp => 'Not set up',
            CannotUnlockReason::Revoked => 'Revoked',
            CannotUnlockReason::NoLatch => 'No lock',
            default => 'Not now',
        };
    }

    /**
     * What a piece's page and its row say while it is unlocked: until when, and by whom or for which session;
     * at a tool, that anyone can use it. Null while it is locked.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function unlocked(Hardware $hardware, \DateTimeZone $zone): ?string
    {
        if ($hardware->unlockedUntil === null) {
            return null;
        }
        $until = 'Unlocked until '.\DateTimeImmutable::createFromInterface($hardware->unlockedUntil)->setTimezone($zone)->format(self::TIME);
        $by = match (true) {
            $hardware->unlockedFor !== null => ' for '.$hardware->unlockedFor->name,
            $hardware->unlock?->startedBy !== null => ' by '.$hardware->unlock->startedBy->name,
            $hardware->unlock !== null => ' by an admin',
            default => '',
        };
        $atTool = $hardware->location !== null && (($hardware->location->type instanceof HardwareLocationType ? $hardware->location->type->value : $hardware->location->type) === 'tool');

        return $until.$by.($atTool ? '. Unlocked: anyone can use it, and nobody is signed in.' : '');
    }
}
