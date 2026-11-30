<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Contracts\CatalogueEntryInPath;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Hardware\HardwareKeyDelivery;
use App\Enums\Hardware\HardwareLocationType;
use App\Support\Hardware\HardwarePreset;
use App\Support\Hardware\HardwareSetting;
use App\Support\Hardware\LegacyReaderSettings;
use App\Support\HardwareReleases\ReleaseFacts;
use App\Support\IntegrationKeys\AllowedNetworks;

/**
 * The types of hardware (docs/design.md D38, HW-3, ACC-24, SEC-60): the catalogue `x-catalogues.hardwareTypes`.
 *
 * Hardware is what the organization attaches or places, and each piece is of one type. A type is the one
 * place its facts are said: its own permissions; the types of thing it may be located at; the layouts it
 * draws, where it states them (HW-9); the types of credential a new piece reads; the preset of its
 * device's key ({@see preset()}), which a page sends to make that key as for any key; whether it takes
 * releases from the server, with what its releases are signed as ({@see releases()}, HW-15); the types of
 * credential a piece of it may read ({@see credentialTypes()}); and whether it may call over plain HTTP
 * ({@see plainHttp()}, SEC-68), which makes it legacy hardware; how a piece of it is given its key
 * ({@see keyDelivery()}, HW-4); and the settings a piece of it takes ({@see settings()}, HW-17). A page and
 * an operation ask a fact the type states, never its name, so a type added here is served by every
 * operation as it is. A path that names a type, as the upload of a release
 * does, names no record.
 */
enum HardwareType: string implements CatalogueEntryInPath
{
    /**
     * A reader at a door or a tool: a person shows it a credential, and it asks the access check whether
     * to let them in or start the tool (ACC-8, ACC-24).
     */
    case Reader = 'reader';

    /** A screen on a TV that shows one screen, chosen on its record, to whoever stands near (HW-14). */
    case WallDisplay = 'wallDisplay';

    /**
     * A check-in tablet left at a class's room or at an entrance (HW-11, HW-12, EVT-9): an instructor points
     * it at their own class, and until the class's window ends its key checks people in there by a scan or a
     * typed name. Pointed or not, its key makes a signature request for the person who shows a badge or a
     * class pass. It never reads the roster or takes attendance.
     */
    case CheckInTablet = 'checkInTablet';

    /**
     * A reader in place at a door that cannot speak HTTPS (ACC-21, SEC-68): legacy hardware. It reads an
     * access card and asks the access check over plain HTTP, while the setting allows it, and is answered
     * yes or no and nothing else. It is not secure, and it is kept only until it is replaced.
     */
    case LegacyReader = 'legacyReader';

    /**
     * The type's own permissions, what its device does (ACC-24). A key reads its own state with no
     * permission.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Reader => [Permission::AccessAccessCheck, Permission::AccessToolSessionEnd],
            self::LegacyReader => [Permission::AccessAccessCheck],
            self::WallDisplay => [],
            self::CheckInTablet => [Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsCheckInSignatureRequestCreate, Permission::EventsSignatureRequestCreate],
        };
    }

    /**
     * The types of thing hardware of this type may be located at. Until tools and areas are records,
     * every piece has no location.
     *
     * @return list<HardwareLocationType>
     */
    public function locationTypes(): array
    {
        return match ($this) {
            self::Reader,
            self::WallDisplay => [HardwareLocationType::Tool, HardwareLocationType::Area],
            self::CheckInTablet,
            self::LegacyReader => [HardwareLocationType::Area],
        };
    }

    /**
     * The preset of a device's key of this type (HW-3, HW-4): what it is given when it is made
     * ({@see givenAtMaking()}), its pace, how often it is expected to call at least, and the building's
     * network. The key holds what it was given, and the piece is offline by the key's own pace.
     */
    public function preset(): HardwarePreset
    {
        $pace = match ($this) {
            // A reader calls at least twice in its pace, so once a minute; a change between reaches it by its hook (HW-7).
            self::Reader,
            self::LegacyReader => 120,
            self::WallDisplay,
            self::CheckInTablet => 60,
        };

        return new HardwarePreset($this->givenAtMaking(), $pace, AllowedNetworks::building());
    }

    /**
     * The types of credential a piece of this type reads where it is added with none chosen (ACC-24): a
     * reader starts from the codes a camera reads, and reads cards once an admin says it does. A wall
     * display and a check-in tablet ask no access check, so what they read is used by nothing, a check-in
     * reading a badge and a class pass whatever reads them; every piece reads one type at least, and they
     * start as a reader does. A legacy reader reads the access card, the one type it may read.
     *
     * @return list<AccessCredentialType>
     */
    public function startingCredentialTypes(): array
    {
        return match ($this) {
            self::Reader,
            self::WallDisplay,
            self::CheckInTablet => AccessCredentialType::codes(),
            self::LegacyReader => [AccessCredentialType::AccessCard],
        };
    }

    /**
     * The types of credential a piece of this type may read (ACC-24): adding a piece, and setting what it
     * reads, take none outside them. A legacy reader reads access cards only.
     *
     * @return list<AccessCredentialType> In the order of the cases.
     */
    public function credentialTypes(): array
    {
        return match ($this) {
            self::Reader,
            self::WallDisplay,
            self::CheckInTablet => AccessCredentialType::cases(),
            self::LegacyReader => [AccessCredentialType::AccessCard],
        };
    }

    /**
     * Whether a piece of this type may call over plain HTTP while the setting allows it (SEC-68), which
     * makes it legacy hardware: its key is taken there for the three calls and no other, and is answered
     * the bare answer to an access check wherever it calls from (ACC-8). Nothing asks a type by name.
     */
    public function plainHttp(): bool
    {
        return match ($this) {
            self::LegacyReader => true,
            self::Reader,
            self::WallDisplay,
            self::CheckInTablet => false,
        };
    }

    /**
     * Whether a piece of this type is pointed at one event, and the key tied to it holds what an instructor
     * of a class holds over it only there (HW-11): at that event and the records under it, while the pointing
     * stands and the event's window lasts, and for no other record and no path that names none. What it was
     * given that no instructor holds, it holds for every record, as a key tied to hardware of any other type
     * holds all it holds.
     */
    public function pointsAtAnEvent(): bool
    {
        return match ($this) {
            self::CheckInTablet => true,
            self::Reader,
            self::WallDisplay,
            self::LegacyReader => false,
        };
    }

    /**
     * The layouts a piece of this type draws (HW-9, HW-14), each with the permissions it needs; null for a
     * type that states none, whose screen may name any layout of the right shape, which the server does
     * not know. A legacy reader states that it draws none, so its screen takes no layout and its key holds
     * its type's own permissions alone, whatever it was given ({@see shapeShowing()}).
     *
     * @return ?list<HardwareLayout>
     */
    public function layouts(): ?array
    {
        return match ($this) {
            self::WallDisplay => [HardwareLayout::WhosHere, HardwareLayout::UpcomingEvents, HardwareLayout::WhosHereAndUpcomingEvents],
            self::LegacyReader => [],
            self::Reader,
            self::CheckInTablet => null,
        };
    }

    /**
     * The permissions a key tied to hardware of a type that states its layouts may hold, of what it was
     * given, while its piece shows a layout: the type's own, together with those the layout needs where
     * the layout is one of them (HW-9). An empty layout, or one the type does not state, allows nothing
     * beyond the type's own. It is decided here alone, and read at each call (P5, P6).
     *
     * @param  string  $layout  The layout set on the piece's record; empty for none.
     * @return list<Permission>
     */
    public function shapeShowing(string $layout): array
    {
        $shown = HardwareLayout::tryFrom($layout);
        if ($shown === null || ! in_array($shown, $this->layouts() ?? [], true)) {
            return $this->permissions();
        }

        return self::joined($this->permissions(), $shown->permissions());
    }

    /**
     * The permissions the preset gives a device's key of this type: the type's own and those of every
     * layout it states, so that whichever is set later, its key holds what that layout needs. Where the
     * type states its layouts, what it holds at a call is {@see shapeShowing()} of those.
     *
     * @return list<Permission>
     */
    public function givenAtMaking(): array
    {
        $given = $this->permissions();
        foreach ($this->layouts() ?? [] as $layout) {
            $given = self::joined($given, $layout->permissions());
        }

        return $given;
    }

    /**
     * Some permissions with others after them, each once, in the order first met.
     *
     * @param  list<Permission>  $first  The first.
     * @param  list<Permission>  $more  Those after.
     * @return list<Permission>
     */
    private static function joined(array $first, array $more): array
    {
        foreach ($more as $permission) {
            if (! in_array($permission, $first, true)) {
                $first[] = $permission;
            }
        }

        return $first;
    }

    /**
     * What a piece of this type says of the releases it takes from the server (HW-15): the first line of
     * their statements and the label of its public key's block; null for a type that takes none. Each type
     * that takes releases has a signing key of its own, so replacing one strands no other type.
     */
    public function releases(): ?ReleaseFacts
    {
        return match ($this) {
            self::Reader => new ReleaseFacts('makerhome-reader release', 'MAKERHOME READER RELEASE PUBLIC KEY'),
            self::WallDisplay,
            self::CheckInTablet,
            self::LegacyReader => null,
        };
    }

    /**
     * Whether this type's own permissions hold the access check, so that a piece of it can be unlocked by hand.
     */
    public function asksTheAccessCheck(): bool
    {
        return in_array(Permission::AccessAccessCheck, $this->permissions(), true);
    }

    /**
     * How a piece of this type is given its key at set-up (HW-4): shown, for a type with a scanner, an
     * input or a camera; sent to its address on the building's network, for a legacy reader, which has no
     * scanner.
     */
    public function keyDelivery(): HardwareKeyDelivery
    {
        return match ($this) {
            self::Reader,
            self::WallDisplay,
            self::CheckInTablet => HardwareKeyDelivery::Scanned,
            self::LegacyReader => HardwareKeyDelivery::Sent,
        };
    }

    /**
     * The settings a piece of this type takes (HW-17), in the order a form draws them; empty for a type
     * that states none.
     *
     * @return list<HardwareSetting>
     */
    public function settings(): array
    {
        return match ($this) {
            self::LegacyReader => LegacyReaderSettings::list(),
            self::Reader,
            self::WallDisplay,
            self::CheckInTablet => [],
        };
    }

    /**
     * The faults across a piece's settings, by the name of the setting each is about (HW-17): the rules of
     * this type that no one setting can hold. Each value is one its own setting takes.
     *
     * @param  array<string, int|string|null>  $values  Every setting's value, by name.
     * @return array<string, string>
     */
    public function settingFaults(array $values): array
    {
        return match ($this) {
            self::LegacyReader => LegacyReaderSettings::faults($values),
            self::Reader,
            self::WallDisplay,
            self::CheckInTablet => [],
        };
    }
}
