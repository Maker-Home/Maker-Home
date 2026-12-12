<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Access\AccessAgreements;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Services\Areas\AreaRequirements;
use App\Support\Access\AgreementNotCurrent;
use App\Support\Areas\AreaChain;

/**
 * The agreements a place requires, as the access part reads them (docs/design.md ACC-30, ACC-2 step 5, AGR-4,
 * AGR-8): those the areas of its chain list, read by {@see AreaRequirements::agreementsAt()}, kept to those
 * asked of the person ({@see AskedAgreements}), and whether the person is current in each, by the one rule of
 * {@see AgreementSignatures::currentIn()}. An agreement not asked of them is not missing. Where the place
 * requires none, no signature is read; the titles are read only of those the person is not current in. It
 * reads no setting, decides nothing, which {@see AccessDecision} does, and writes nothing.
 */
final readonly class PlaceAgreementsReader implements AccessAgreements
{
    /**
     * @param  AreaRequirements  $requirements  What a place's areas list.
     * @param  AgreementSignatures  $signatures  Whether a person is current in each.
     * @param  AgreementDocuments  $documents  The current version of each not current in, for its title.
     * @param  AskedAgreements  $asked  Which of them are asked of the person.
     */
    public function __construct(
        private AreaRequirements $requirements,
        private AgreementSignatures $signatures,
        private AgreementDocuments $documents,
        private AskedAgreements $asked,
    ) {}

    /**
     * The agreements a place requires, asked of a person, that the person is not current in at a moment, in the
     * place's order.
     *
     * @param  Person  $person  The person.
     * @param  AreaChain  $chain  The place's chain, nearest first; empty for a place in no area.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<AgreementNotCurrent>
     */
    #[\Override]
    public function listNotCurrent(Person $person, AreaChain $chain, \DateTimeImmutable $at): array
    {
        $required = $this->asked->of($person, $this->requirements->agreementsAt($chain), $at);
        if ($required === []) {
            return [];
        }
        $current = $this->signatures->currentIn($person, $required, $at);
        $missing = array_values(array_filter($required, static fn (Document $agreement): bool => ! $current[$agreement->id]));
        if ($missing === []) {
            return [];
        }
        $versions = $this->documents->currentVersions($missing);

        return array_map(static fn (Document $agreement): AgreementNotCurrent => new AgreementNotCurrent($agreement->publicId(), $versions[$agreement->id]->title), $missing);
    }
}
