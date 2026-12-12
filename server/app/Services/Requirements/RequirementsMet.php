<?php

declare(strict_types=1);

namespace App\Services\Requirements;

use App\Contracts\Agreements\AgreementRepository;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\People\Person;
use App\Models\Requirements\Requirement;
use App\Services\AccessCards\AccessCards;
use App\Services\Badges\BadgeEnrollments;
use App\Services\IdentityChecks\IdentityChecks;

/**
 * Whether a person meets each of a list of requirements at a moment (docs/design.md CERT-15), whatever holds the
 * list: the one evaluator, worked out from the person's records at each asking and never kept. An agreement is met
 * while the person is current in it, a minor's two parts included, or while it is not asked of them (AGR-4); an ID check while one is on record; a credential
 * while a card is assigned to them for an access card, while an enrollment of theirs not revoked has been accepted
 * at least once for a badge, and either for either.
 */
final readonly class RequirementsMet
{
    /**
     * @param  Requirements  $requirements  The agreements a list names.
     * @param  AgreementRepository  $agreements  Whether each person is asked and current in an agreement.
     * @param  IdentityChecks  $checks  Whose ID check is on record.
     * @param  AccessCards  $cards  Who has a card assigned.
     * @param  BadgeEnrollments  $badges  Who has a badge enrolled and used.
     */
    public function __construct(
        private Requirements $requirements,
        private AgreementRepository $agreements,
        private IdentityChecks $checks,
        private AccessCards $cards,
        private BadgeEnrollments $badges,
    ) {}

    /**
     * Whether each of some people meets each requirement at a moment, in a fixed number of statements however
     * many people and requirements: the agreements named, whom each is asked of, one for each agreement, and one for each of the checks,
     * the cards and the badges where any is asked. A person is judged as their whole record stands: where an
     * agreement is asked and a person was loaded without their date of birth or their stated age, those people are read again whole,
     * in one statement more, so none is judged an adult for want of it.
     *
     * @param  list<Requirement>  $requirements  The requirements.
     * @param  list<Person>  $people  The people, whole records where they can be.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, array<int, bool>> By the person's row key, then the requirement's.
     */
    public function ofEach(array $requirements, array $people, \DateTimeImmutable $at): array
    {
        if ($requirements === [] || $people === []) {
            return [];
        }
        $personKeys = array_map(static fn (Person $person): int => $person->id, $people);
        $types = [];
        $accepted = [];
        foreach ($requirements as $requirement) {
            $types[$requirement->type->value] = true;
            if ($requirement->accepts !== null) {
                $accepted[$requirement->accepts->value] = true;
            }
        }
        $current = [];
        $agreements = $this->requirements->agreementsOf($requirements);
        if ($agreements !== []) {
            $people = self::whole($people);
        }
        $asked = $agreements === [] ? [] : $this->agreements->listRequired($people, array_values($agreements));
        foreach ($agreements as $agreement) {
            $current[$agreement->id] = $this->agreements->isCurrentByPerson($people, $agreement, $at);
        }
        $checked = isset($types[RequirementType::IdentityCheck->value]) ? $this->checks->latestOf($personKeys) : [];
        $wantsCards = isset($accepted[CredentialAccepts::AccessCard->value]) || isset($accepted[CredentialAccepts::Either->value]);
        $wantsBadges = isset($accepted[CredentialAccepts::Badge->value]) || isset($accepted[CredentialAccepts::Either->value]);
        $cards = array_flip($wantsCards ? $this->cards->assignedAmong($personKeys) : []);
        $badges = array_flip($wantsBadges ? $this->badges->usedAmong($personKeys) : []);
        $met = [];
        foreach ($personKeys as $personKey) {
            foreach ($requirements as $requirement) {
                $met[$personKey][$requirement->id] = match ($requirement->type) {
                    RequirementType::Agreement => ! ($asked[$personKey][(int) $requirement->document_id] ?? true) || ($current[(int) $requirement->document_id][$personKey] ?? false) === true,
                    RequirementType::IdentityCheck => isset($checked[$personKey]),
                    RequirementType::Credential => match ($requirement->accepts) {
                        CredentialAccepts::AccessCard => isset($cards[$personKey]),
                        CredentialAccepts::Badge => isset($badges[$personKey]),
                        CredentialAccepts::Either => isset($cards[$personKey]) || isset($badges[$personKey]),
                        null => throw new \LogicException('A credential says which it accepts.'),
                    },
                };
            }
        }

        return $met;
    }

    /**
     * The people as whole records: those loaded without their date of birth or their stated age are read again,
     * in one statement.
     *
     * @param  list<Person>  $people  The people.
     * @return list<Person> The same people, in the same order.
     */
    private static function whole(array $people): array
    {
        $partial = [];
        foreach ($people as $person) {
            $attributes = $person->getAttributes();
            if (! array_key_exists('date_of_birth', $attributes) || ! array_key_exists('stated_age', $attributes)) {
                $partial[$person->id] = $person->id;
            }
        }
        if ($partial === []) {
            return $people;
        }
        $read = Person::query()->whereKey(array_values($partial))->get()->keyBy('id')->all();

        return array_map(static fn (Person $person): Person => $read[$person->id] ?? $person, $people);
    }
}
