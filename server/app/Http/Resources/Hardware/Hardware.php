<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Hardware\CannotUnlockReason;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Hardware\HardwareState;
use App\Http\Requests\Hardware\SetHardwareHealthRequest;
use App\Http\Resources\Reference;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Support\Areas\AreaChain;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Hardware\HardwareDetails;
use App\Support\Hardware\HealthReport;
use App\Support\PublicId;

/**
 * A piece of hardware, as the API gives it (HW-1, HW-7, HW-9, INT-14): one shape for
 * its read, a row of its list, every write to it, and its own read of itself through the key in use.
 * What it reads is said beside its type. Never with a key's text. Where it stands, online and offline among them, is worked
 * out when asked, by the server, so a screen shows it and decides none of it. What it is told to show,
 * and the software it said it runs, are shown as they were typed and stated. The release it is ordered
 * to run is shown while the order stands (HW-15), and so is an order that ended not taken, with the last
 * fault of its update; and so is each fault it last reported of its parts, with what it said it showed. Its settings are every name its
 * type states (HW-17), a secret's text given only to the piece's own key on its own read.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Front door reader', 'createdAt' => '2030-01-15T14:05:00Z', 'type' => 'legacyReader', 'credentialTypes' => ['accessCard'], 'inService' => true, 'outOfServiceReason' => null, 'state' => 'online', 'lastSeenAt' => '2030-05-04T18:29:50Z', 'faultsReportedAt' => null, 'unlockedUntil' => null, 'cannotUnlockReason' => null, 'settings' => ['lockPin' => 7]])]
final readonly class Hardware
{
    /**
     * @param  PublicId  $id  The piece's id.
     * @param  string  $name  What it is called, 1 to 100 characters.
     * @param  \DateTimeInterface  $createdAt  When it was added.
     * @param  HardwareType  $type  Its type, a key of x-catalogues.hardwareTypes, which says its own permissions, where it may be located and the preset of its key.
     * @param  list<AccessCredentialType>  $credentialTypes  The types of credential it reads, one or more, in the order of the catalogue: a credential of another type shown to it is answered as one that belongs to nobody.
     * @param  ?HardwareLocation  $location  Where it is located; null for nowhere.
     * @param  ?Reference  $area  The area it belongs to, whose steward looks after it: the area it is located at, or its tool's area; null for none, as where it is located nowhere. Derived.
     * @param  bool  $inService  False while the tool or area it is located at, or an area above that, is marked out of service, when every access check from it is refused; true otherwise, located nowhere as well. Derived.
     * @param  ?string  $outOfServiceReason  The reason given with the nearest of those marks, one line that whoever stands there reads; null while in service. Derived.
     * @param  HardwareState  $state  Where it stands. Derived.
     * @param  ?\DateTimeInterface  $lastSeenAt  When it last called with its key, stamped at most once every ten seconds; null where it never did. Stamped by the hardware's own calls, and set by no save. Derived.
     * @param  ?HardwareSoftware  $software  The software it said it runs on its last stamped call; null where it said nothing that fits, or never called. Stamped by the hardware's own calls, and set by no save. Derived.
     * @param  ?HardwareReleaseOrder  $release  The release it is ordered to run, while that order stands: for 24 hours from when it was made, until it states that version, and while the release is on file and it is not retired. Null otherwise. Hardware that reads it with its own key fetches the release's statement and program at that version. Derived.
     * @param  ?HardwareReleaseNotTaken  $releaseNotTaken  The order it was last given, where that order ended by its 24 hours with it stating another version, until the next order, with the last fault of the update it reported while the order stood; null otherwise. Derived.
     * @param  list<HardwareFault>  $faults  Each fault it reported of its parts in its last report, at most 16, in the order it sent them; empty where it reported none, or never reported. Stamped by the hardware's own reports, and set by no save. Derived.
     * @param  ?\DateTimeInterface  $faultsReportedAt  When its last report came; null where it never reported. Derived.
     * @param  HardwareScreen  $screen  What it is told to show while it waits, as an admin set it.
     * @param  ?HardwareShowing  $showing  What it said it shows in its last report, and since when; null where it said nothing, or never reported. Stamped by the hardware's own reports, and set by no save. Derived.
     * @param  ?HardwarePointedAt  $pointedAt  The session a check-in tablet reaches now, which its key checks people in to: pointed there, not canceled, and before its end and the time after it that access lasts. Null while it reaches none, and for hardware of every other type. Derived.
     * @param  ?HardwareSession  $session  The open tool session its key that works opened, naming nobody: by it a reader that restarted learns the session it holds. Null where none is open. Derived.
     * @param  ?\DateTimeInterface  $unlockedUntil  The moment the door or the tool this hardware is located at stops being kept unlocked by itself, for a session or by an admin's unlock of this piece, while it is unlocked now; null while it is locked, for hardware located nowhere, and to the key tied to it where that key may not make the access check. While it holds, a tool runs for anyone with no session. Worked out at each read.
     * @param  ?HardwareUnlock  $unlock  An admin's unlock of this piece that holds now, which Lock ends; null for none.
     * @param  ?Reference  $unlockedFor  The session its place is kept unlocked for now, where that is what the unlock names and the caller may read the session; null otherwise. Lock does not end it.
     * @param  ?CannotUnlockReason  $cannotUnlockReason  Why it cannot be unlocked by hand now; null where it can. A screen offers the unlock by it and decides none of it.
     * @param  ?HardwareWebhookSubscription  $webhookSubscription  Its own subscription, by which the server tells it of a change; null while it holds no working key, or one made before hooks until it is replaced.
     * @param  ?HardwareKeySummary  $key  Its key that works; null where none works, or the caller may not see integration keys (`system.integrationKey.view`).
     * @param  ?Reference  $addedBy  Who added it; null where they are gone, or the caller may not see hardware (`access.hardware.view`) or that person's name. So the hardware reading itself is never given it.
     * @param  ?Reference  $addedByIntegrationKey  The integration key that added it, where a key did, under the same rule as `addedBy`; null where a person did.
     * @param  array<string, int|string|bool|null>  $settings  Its settings, by name: every name its type states (x-catalogues.hardwareTypes, settings), null where empty, a moment in UTC, a hardware setting as the id of the hardware it names. A secret is true where it is set, and its text only in the piece's own read with its own key (readCurrentIntegrationKey). Empty for a type that states none.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public \DateTimeInterface $createdAt,
        public HardwareType $type,
        #[AtMost(AccessCredentialType::class)] public array $credentialTypes,
        public ?HardwareLocation $location,
        #[Derived] #[References('area')] public ?Reference $area,
        #[Derived] public bool $inService,
        #[Derived] public ?string $outOfServiceReason,
        #[Derived] public HardwareState $state,
        #[Derived] public ?\DateTimeInterface $lastSeenAt,
        #[Derived] public ?HardwareSoftware $software,
        #[Derived] public ?HardwareReleaseOrder $release,
        #[Derived] public ?HardwareReleaseNotTaken $releaseNotTaken,
        #[Derived] #[AtMost(SetHardwareHealthRequest::MOST_FAULTS)] public array $faults,
        #[Derived] public ?\DateTimeInterface $faultsReportedAt,
        public HardwareScreen $screen,
        #[Derived] public ?HardwarePointedAt $pointedAt,
        #[Derived] public ?HardwareSession $session,
        #[Derived] public ?\DateTimeInterface $unlockedUntil,
        public ?HardwareKeySummary $key,
        #[References('person')] public ?Reference $addedBy,
        #[References('integrationKey')] public ?Reference $addedByIntegrationKey = null,
        #[Derived] public ?HardwareUnlock $unlock = null,
        #[Derived] #[References('session')] public ?Reference $unlockedFor = null,
        #[Derived] public ?CannotUnlockReason $cannotUnlockReason = null,
        public ?HardwareWebhookSubscription $webhookSubscription = null,
        public array $settings = [],
        #[Derived] public ?HardwareShowing $showing = null,
    ) {}

    /**
     * The answer for a piece.
     *
     * @param  HardwareRecord  $hardware  The piece, saved, with its tool and its area read already.
     * @param  AreaChain  $chain  The area it belongs to and every area above it; empty for none.
     * @param  HardwareDetails  $facts  What its keys say of it.
     * @param  ?HardwareKeySummary  $key  Its key that works, where the caller may see it.
     * @param  ?Reference  $addedBy  Who added it, where the caller may see them.
     * @param  ?Reference  $addedByKey  The integration key that added it, where the caller may see who added it.
     * @param  ?HardwarePointedAt  $pointedAt  The answer for the event it reaches now; null for none.
     * @param  ?HardwareSession  $session  The open tool session its working key opened; null for none.
     * @param  ?\DateTimeInterface  $unlockedUntil  Until when the door it is located at is kept unlocked by itself now; null while it is locked.
     * @param  ?HardwareReleaseOrder  $release  The order to run a release that stands now; null for none.
     * @param  ?HardwareReleaseNotTaken  $releaseNotTaken  The last order, where it ended not taken; null otherwise.
     * @param  ?HealthReport  $health  Its last report of its health; null where it never reported.
     * @param  ?HardwareUnlock  $unlock  An admin's unlock of it that holds now; null for none.
     * @param  ?Reference  $unlockedFor  The event its place is kept unlocked for now, where the caller may read it; null otherwise.
     * @param  ?HardwareWebhookSubscription  $webhookSubscription  Its own subscription; null for none.
     * @param  ?array<string, int|string|bool|null>  $settings  Its settings as its own key reads them, each secret that is set as its text; null for every other caller, who is given each as true.
     *
     * @throws \InvalidArgumentException When its screen holds what no setting of it writes.
     * @throws \LogicException When its type, or a type of credential it reads, is not in the catalogue.
     */
    public static function of(HardwareRecord $hardware, AreaChain $chain, HardwareDetails $facts, ?HardwareKeySummary $key, ?Reference $addedBy, ?Reference $addedByKey = null, ?HardwarePointedAt $pointedAt = null, ?HardwareSession $session = null, ?\DateTimeInterface $unlockedUntil = null, ?HardwareReleaseOrder $release = null, ?HardwareReleaseNotTaken $releaseNotTaken = null, ?HealthReport $health = null, ?HardwareUnlock $unlock = null, ?Reference $unlockedFor = null, ?HardwareWebhookSubscription $webhookSubscription = null, ?array $settings = null): self
    {
        $seen = $facts->seen;
        $place = $hardware->tool_id !== null ? $hardware->tool : ($hardware->area_id !== null ? $hardware->area : null);
        $mark = $place === null ? null : $chain->markAt($place);
        $location = match (true) {
            $hardware->tool !== null && $hardware->tool_id !== null => new HardwareLocation(HardwareLocationType::Tool, $hardware->tool->publicId(), $hardware->tool->name),
            $hardware->area !== null && $hardware->area_id !== null => new HardwareLocation(HardwareLocationType::Area, $hardware->area->publicId(), $hardware->area->name),
            default => null,
        };

        return new self(
            $hardware->publicId(),
            $hardware->name,
            $hardware->created_at,
            $hardware->typeOf(),
            $hardware->credentialTypes(),
            $location,
            Reference::ofAny($chain->areas[0] ?? null),
            $mark === null,
            $mark?->out_of_service_reason,
            $facts->state,
            $seen?->lastUsedAt,
            $seen?->clientName === null ? null : new HardwareSoftware($seen->clientName, $seen->clientVersion),
            $release,
            $releaseNotTaken,
            $health === null ? [] : array_map(HardwareFault::of(...), $health->faults),
            $health?->reportedAt,
            HardwareScreen::of($hardware->screen()),
            $pointedAt,
            $session,
            $unlockedUntil,
            $key,
            $addedBy,
            $addedByKey,
            $unlock,
            $unlockedFor,
            CannotUnlockReason::of($hardware, $hardware->typeOf(), $facts->state, $mark === null),
            $webhookSubscription,
            $settings ?? $hardware->settingValues(),
            $health?->showing === null ? null : HardwareShowing::of($health->showing),
        );
    }
}
