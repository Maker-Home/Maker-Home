<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Enums\Catalogue\HardwareKind;
use App\Enums\Hardware\HardwareState;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Support\Hardware\HardwareFacts;
use App\Support\PublicId;

/**
 * A piece of hardware, as the API gives it (docs/design.md D38, R586, R519, R576, INT-14): one shape for
 * its read, a row of its list, every write to it, and its own read of itself through the key in use.
 * Never with a key's text or a set-up code. Where it stands, its heartbeat and whether it has gone quiet
 * are worked out when asked, by the server, so a screen shows them and decides none of them. What it is
 * told to show, and what the program in it said of itself, are shown as they were typed and stated.
 */
final readonly class Hardware
{
    /**
     * @param  PublicId  $id  The piece's id.
     * @param  string  $name  What it is called, 1 to 100 characters.
     * @param  \DateTimeInterface  $createdAt  When it was added.
     * @param  HardwareKind  $kind  Its kind, a key of x-catalogues.hardwareKinds, which says the permissions its key holds and where it may be placed.
     * @param  ?HardwarePlace  $place  Where it is placed; null for nowhere. Always null until tools and areas are records.
     * @param  HardwareState  $state  Where it stands. Derived.
     * @param  ?\DateTimeInterface  $setUpEndsAt  Where a set-up code waits to be handed in, when it stops working; null where none waits. Never the code.
     * @param  HardwareHeartbeat  $heartbeat  When it was last heard from, and whether it has gone quiet.
     * @param  ?HardwareSaysItIs  $saysItIs  What the program in it said of itself on its last stamped call; null where it said nothing that fits, or never called.
     * @param  HardwareScreen  $screen  What it is told to show while it waits, as an admin set it.
     * @param  ?HardwareDemonstration  $demonstration  The demonstration it is in, during which every access check from its key is refused; null where it is in none, or the one it was in has ended.
     * @param  ?HardwareKeySummary  $key  Its key that works; null where none works, or the caller may not see integration keys (`system.integrationKey.view`).
     * @param  ?PersonSummary  $addedBy  Who added it; null where they are gone, or the caller may not see hardware (`access.hardware.view`) or that person's name. So the hardware reading itself is never given it.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public \DateTimeInterface $createdAt,
        public HardwareKind $kind,
        public ?HardwarePlace $place,
        public HardwareState $state,
        public ?\DateTimeInterface $setUpEndsAt,
        public HardwareHeartbeat $heartbeat,
        public ?HardwareSaysItIs $saysItIs,
        public HardwareScreen $screen,
        public ?HardwareDemonstration $demonstration,
        public ?HardwareKeySummary $key,
        public ?PersonSummary $addedBy,
    ) {}

    /**
     * The answer for a piece.
     *
     * @param  HardwareRecord  $hardware  The piece, saved.
     * @param  HardwareFacts  $facts  What its keys say of it.
     * @param  bool  $quiet  Whether it has gone quiet.
     * @param  ?HardwareKeySummary  $key  Its key that works, where the caller may see it.
     * @param  ?PersonSummary  $addedBy  Who added it, where the caller may see them.
     * @param  \DateTimeInterface  $now  The moment of the answer, against which a code and a demonstration last.
     *
     * @throws \InvalidArgumentException When its screen or demonstration holds what no setting of it writes.
     * @throws \LogicException When its kind is not in the catalogue.
     */
    public static function of(HardwareRecord $hardware, HardwareFacts $facts, bool $quiet, ?HardwareKeySummary $key, ?PersonSummary $addedBy, \DateTimeInterface $now): self
    {
        $kind = $hardware->kindOf();
        $heard = $facts->heard;

        return new self(
            $hardware->publicId(),
            $hardware->name,
            $hardware->created_at,
            $kind,
            null,
            $facts->state,
            $hardware->retired_at === null ? $hardware->setUpEndsAfter($now) : null,
            new HardwareHeartbeat($heard?->lastCalledAt, false, $kind->expectedEverySeconds(), $quiet),
            $heard?->clientName === null ? null : new HardwareSaysItIs($heard->clientName, $heard->clientVersion),
            HardwareScreen::of($hardware->screen()),
            HardwareDemonstration::of($hardware->demonstrationAt($now)),
            $key,
            $addedBy,
        );
    }
}
