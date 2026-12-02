<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\SettingsReader;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\AgreementsSettings;

/**
 * The one answer to which agreements a membership's cover is held to (docs/design.md MEM-4, MEM-6,
 * MIG-24, the plan's decision 44): what joining asks to be signed and what the standing condition holds a
 * cover at pending for both ask it here.
 *
 * A cover that began on a day is held to each agreement that was required on that day: one that holds
 * memberships from that day or before, whose first version took effect by then, where that day is on or
 * after the day agreements took effect here ({@see AgreementsSettings::HOLD_MEMBERSHIPS_FROM}). With that
 * setting empty, no cover is held to any agreement.
 *
 * Only an agreement for everyone holds a cover (AGR-4): the hold judges a person as they stand before the cover,
 * with no membership, and a set of members is read from standing, so a hold that read a set would ask standing
 * to decide standing. A hold ticked on a document for a set is kept and holds nobody.
 */
final readonly class AgreementHolds
{
    /**
     * @param  SettingsReader  $settings  The day agreements took effect here.
     * @param  MembershipDays  $days  The organization's day of a version's taking effect.
     */
    public function __construct(
        private SettingsReader $settings,
        private MembershipDays $days,
    ) {}

    /**
     * Each agreement a cover can be held to, one for everyone, with the first day a cover that begins is held to it: the
     * latest of the day agreements took effect here, the day it holds memberships from, and the day its
     * first version took effect. Read in two queries, neither of which loads a version's text.
     *
     * @return array<int, string> Days, `Y-m-d`, by the agreements' row keys; none while the setting is empty.
     */
    public function requiredFrom(): array
    {
        $from = $this->settings->text(AgreementsSettings::HOLD_MEMBERSHIPS_FROM);
        if ($from === '') {
            return [];
        }
        $holding = Document::query()->where('signing', true)->whereNull('retired_at')->whereNotNull('signing_holds_memberships_from')->whereNull('audience_set')->get(['id', 'signing_holds_memberships_from']);
        if ($holding->isEmpty()) {
            return [];
        }
        $firstVersions = [];
        foreach (DocumentVersion::query()->whereIn('document_id', $holding->modelKeys())->where('number', 1)->get(['document_id', 'created_at']) as $version) {
            $firstVersions[$version->document_id] = $this->days->dayOf($version->created_at);
        }
        $required = [];
        foreach ($holding as $agreement) {
            if (isset($firstVersions[$agreement->id]) && $agreement->signing_holds_memberships_from !== null) {
                $required[$agreement->id] = max($from, $agreement->signing_holds_memberships_from, $firstVersions[$agreement->id]);
            }
        }

        return $required;
    }

    /**
     * The agreements a cover that begins on a day is held to.
     *
     * @param  string  $beganOn  The day the cover begins, `Y-m-d`.
     * @return list<int> The agreements' row keys.
     */
    public function heldTo(string $beganOn): array
    {
        return array_keys(array_filter($this->requiredFrom(), static fn (string $requiredFrom): bool => $requiredFrom <= $beganOn));
    }
}
