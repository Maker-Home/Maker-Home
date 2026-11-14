<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Integrations\ImportKind;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\People\StandingPeople;
use App\Support\Audit\RecordGone;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * A source's record of a person that a run could not place, linked to a person here by hand (docs/design.md
 * MIG-3, R90, W-71): the way an admin settles a record whose email address nobody here is known to hold,
 * or that matched two people, so that nothing is guessed and the record still comes to rest. The link is
 * the one a run would have made, audited as the admin's; the next run brings the person up to date from
 * it, and a person who signs in here keeps their own details, as from any link (MIG-25).
 *
 * Only a record the source's latest finished run listed as not placed is linked, and only to a person no
 * record of the same source is linked to, so a link by hand never moves or doubles one a run made. It is
 * refused while a run of the source waits or runs, since that run could link the same record.
 */
final readonly class HandLinks
{
    /**
     * @param  ImportLinks  $links  Makes the link.
     * @param  ImportRuns  $runs  What the latest run listed, and whether one is under way.
     * @param  StandingPeople  $standing  Holds the person's row, standing, for the write.
     */
    public function __construct(
        private ImportLinks $links,
        private ImportRuns $runs,
        private StandingPeople $standing,
    ) {}

    /**
     * Link a source's record of a person to a person, inside the caller's transaction.
     *
     * @param  InstalledProvider  $source  The import source, in use.
     * @param  string  $reference  The source's id for the record.
     * @param  Person  $person  The person here.
     * @return ImportLink|Refusal A refusal: `runInProgress` while a run of the source waits or runs;
     *                            `unknownReference` naming `sourceReference` for a record the source's
     *                            latest finished run did not list as not placed or that is linked since,
     *                            or naming `personId` for a person a record of the source is linked to.
     *
     * @throws RecordGone When the person was merged into another.
     * @throws \LogicException When the source is not one installed with a record.
     */
    public function linkPerson(InstalledProvider $source, string $reference, Person $person): ImportLink|Refusal
    {
        $providerId = $source->recordId ?? throw new \LogicException('An import source in use has a provider record.');
        $this->standing->hold($person);
        if ($this->runs->underWay($providerId)) {
            return ImportRuns::inProgress($source);
        }
        if ($this->links->find($providerId, ImportLinkKind::Person, $reference) !== null || ! $this->runs->latestListsAsNotPlaced($providerId, ImportKind::People, $reference)) {
            return new Refusal(RefusalCode::UnknownReference, 'That record is not one the source\'s latest run could not place.', 'Only a person\'s record the latest finished run listed as not placed, and not linked since, is linked by hand.', ['sourceReference' => 'Not a record waiting to be placed.']);
        }
        if ($this->links->isLinked($providerId, ImportLinkKind::Person, $person->id)) {
            return new Refusal(RefusalCode::UnknownReference, 'A record of that source is linked to this person already.', 'A person is linked by hand only from a source no record of which leads to them.', ['personId' => 'Linked from that source already.']);
        }

        return $this->links->link($providerId, ImportLinkKind::Person, $reference, $person->id);
    }
}
