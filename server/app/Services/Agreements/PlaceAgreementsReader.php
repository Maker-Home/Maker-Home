<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Access\AccessAgreements;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Services\Areas\AreaRequirements;
use App\Support\Access\AgreementNotCurrent;
use App\Support\Areas\AreaChain;

/**
 * The agreements a place requires, as the access part reads them (docs/design.md ACC-30, ACC-2 step 5, AGR-4,
 * AGR-8, HW-12): those required for entering the building and using tools, then those the areas of its chain list,
 * read by {@see AreaRequirements::agreementsOfEach()}, each once, kept to those asked of the person ({@see AskedAgreements}), and whether the person is current in each, by the one rule of
 * {@see AgreementSignatures::currentIn()}. An agreement not asked of them is not missing. Where the place
 * requires none, no signature is read; the titles are read only of those the person is not current in. It
 * reads no setting, decides nothing, which {@see AccessDecision} does, and writes nothing. What a door asks is
 * read here alone: a door and a tool, a check-in tablet's Sign an agreement, and what a door at the top asks.
 */
final readonly class PlaceAgreementsReader implements AccessAgreements
{
    /**
     * @param  AreaRequirements  $requirements  What a place's areas list.
     * @param  AgreementSignatures  $signatures  Whether a person is current in each.
     * @param  AgreementDocuments  $documents  The agreements required for entering the building and using tools, and the current version of each not current in, for its title.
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
        $required = $this->asked->of($person, $this->agreementsAt($chain), $at);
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

    /**
     * The agreements a place requires of everyone, in order (AGR-4, ACC-30): those required for entering the
     * building and using tools, then those its chain's areas list, each once, as {@see agreementsOfEach()}
     * answers them.
     *
     * @param  AreaChain  $chain  The place's chain, nearest first; empty for a place in no area, which reads what
     *                            the areas at the top list.
     * @return list<Document>
     */
    public function agreementsAt(AreaChain $chain): array
    {
        return $this->agreementsOfEach([$chain])[0];
    }

    /**
     * The agreements each of some places requires of everyone, in order: those required for entering the building
     * and using tools, in the order they were made, then those each chain's areas list
     * ({@see AreaRequirements::agreementsOfEach()}), each once. Two statements however many places.
     *
     * @param  list<AreaChain>  $chains  The places' chains.
     * @return array<int, list<Document>> By the chain's index in the list given.
     */
    public function agreementsOfEach(array $chains): array
    {
        if ($chains === []) {
            return [];
        }
        $everywhere = $this->documents->requiredFor(AgreementRequiredFor::Access);
        $answers = [];
        foreach ($this->requirements->agreementsOfEach($chains) as $index => $listed) {
            $agreements = [];
            foreach ([...$everywhere, ...$listed] as $agreement) {
                $agreements[$agreement->id] ??= $agreement;
            }
            $answers[$index] = array_values($agreements);
        }

        return $answers;
    }
}
