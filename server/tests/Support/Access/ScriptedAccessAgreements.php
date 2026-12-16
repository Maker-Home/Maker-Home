<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessAgreements;
use App\Models\People\Person;
use App\Support\Access\AgreementNotCurrent;
use App\Support\Areas\AreaChain;
use App\Support\PublicId;

/**
 * The agreements a place requires, for a unit test of the decider: every person is current in all of them,
 * unless the test names the agreements they are not current in; each moment and each chain asked about is kept.
 */
final class ScriptedAccessAgreements implements AccessAgreements
{
    /** @var list<AgreementNotCurrent> The agreements every person is not current in, at every place. */
    public array $notCurrent = [];

    /** @var list<\DateTimeImmutable> Each moment asked about, in order. */
    public array $askedAt = [];

    /** @var list<AreaChain> Each chain asked about, in order. */
    public array $chains = [];

    /**
     * What the test said, the chain and the moment kept.
     *
     * @param  Person  $person  The person.
     * @param  AreaChain  $chain  The place's chain, kept.
     * @param  \DateTimeImmutable  $at  The moment, kept.
     * @return list<AgreementNotCurrent>
     */
    #[\Override]
    public function listNotCurrent(Person $person, AreaChain $chain, \DateTimeImmutable $at): array
    {
        $this->askedAt[] = $at;
        $this->chains[] = $chain;

        return $this->notCurrent;
    }

    /**
     * Make every person not current in one agreement of its own, and give it.
     *
     * @param  string  $title  Its title.
     */
    public function notCurrentInOne(string $title = 'Shop rules'): AgreementNotCurrent
    {
        $agreement = new AgreementNotCurrent(PublicId::fromStream(random_bytes(...)), $title);
        $this->notCurrent = [$agreement];

        return $agreement;
    }
}
