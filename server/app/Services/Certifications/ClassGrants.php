<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Certifications\ClassCertifications;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\CertificationState;
use App\Enums\Certifications\GrantMethod;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Certifications\ClassCertification;
use App\Support\Refusal;
use App\Support\Requirements\RequirementWords;

/**
 * The certifications part's answer to a class's attendance ({@see ClassCertifications}; docs/design.md
 * CERT-3, CERT-7): what a course grants and refreshes, and the grant of each, made through
 * {@see CertificationHoldings} as every grant is, by the method of completing a class and with the class
 * as its source. The certification's row is taken for update first, as a grant by hand takes it. Whom a
 * certification is not granted to for want of a requirement is answered by the grant's own question
 * ({@see CertificationHoldings::lackingRequirements()}; CERT-15).
 */
final readonly class ClassGrants implements ClassCertifications
{
    /**
     * @param  CertificationHoldings  $holdings  Grants each, and says what of its requirements a grant lacks.
     * @param  CertificationRequirements  $requirements  Names what is missing.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private CertificationRequirements $requirements,
    ) {}

    /**
     * The certifications a course grants.
     *
     * @param  int  $courseKey  The course's row key.
     * @return list<ClassCertification>
     */
    #[\Override]
    public function listGrantedByCourse(int $courseKey): array
    {
        return self::answers(array_values(Certification::query()->where('course_id', $courseKey)->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all()));
    }

    /**
     * The certifications a course refreshes.
     *
     * @param  int  $courseKey  The course's row key.
     * @return list<ClassCertification>
     */
    #[\Override]
    public function listRefreshedByCourse(int $courseKey): array
    {
        return self::answers(array_values(Certification::query()->where('refresher_course_id', $courseKey)->where('renews_by_refresher_course', true)->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all()));
    }

    /**
     * Some certifications by their row keys.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, ClassCertification>
     */
    #[\Override]
    public function getByKeys(array $keys): array
    {
        $found = [];
        foreach ($keys === [] ? [] : self::answers(array_values(Certification::query()->whereKey(array_values(array_unique($keys)))->orderBy('name')->orderBy('id')->get()->all())) as $answer) {
            $found[$answer->key] = $answer;
        }

        return $found;
    }

    /**
     * Grant a certification for a class completed. For a person who holds it, due for renewal or expired,
     * the grant is a renewal by retaking its course, made only where the certification says it is renewed
     * so (CERT-7); a person whose holding lapsed earns it again.
     *
     * @param  Person  $person  Who completed it.
     * @param  int  $certificationKey  The certification's row key.
     * @param  int  $eventKey  The class's row key.
     * @param  ActedBy  $by  Who grants it: a person or an integration key.
     * @return true|Refusal A refusal: `certificationHeld`; `renewalMethodNotAllowed` for a renewal of one
     *                      not renewed by its course; `notFound` for one deleted; `ownRecord` or
     *                      `permissionNotHeld` for one that carries permissions `$by` may not grant.
     */
    #[\Override]
    public function grantForClass(Person $person, int $certificationKey, int $eventKey, ActedBy $by): true|Refusal
    {
        $certification = Certification::query()->whereKey($certificationKey)->lockForUpdate()->first();
        if ($certification === null || $certification->retired_at !== null) {
            return StandardRefusals::notFound();
        }
        if (! $certification->renews_by_course && in_array($this->stateOf($person, $certification), [CertificationState::DueForRenewal, CertificationState::Expired], true)) {
            return new Refusal(RefusalCode::RenewalMethodNotAllowed, 'This certification is not renewed by taking its course again.', 'The certification is not renewed by its course, and the person holds it to renew.');
        }
        $granted = $this->holdings->grant($person, $certification, GrantMethod::ClassCompleted, $by, null, $eventKey);

        return $granted instanceof Refusal ? $granted : true;
    }

    /**
     * Renew a certification by its refresher course, where there is something to renew.
     *
     * @param  Person  $person  Who completed the refresher.
     * @param  int  $certificationKey  The certification's row key.
     * @param  int  $eventKey  The class's row key.
     * @param  ActedBy  $by  Who renews it: a person or an integration key.
     */
    #[\Override]
    public function renewForClass(Person $person, int $certificationKey, int $eventKey, ActedBy $by): bool
    {
        $certification = Certification::query()->whereKey($certificationKey)->lockForUpdate()->first();
        if ($certification === null || $certification->retired_at !== null || ! $certification->renews_by_refresher_course) {
            return false;
        }
        if (! in_array($this->stateOf($person, $certification), [CertificationState::DueForRenewal, CertificationState::Expired], true)) {
            return false;
        }

        return ! $this->holdings->grant($person, $certification, GrantMethod::ClassCompleted, $by, null, $eventKey) instanceof Refusal;
    }

    /**
     * The refusal of a mark of a person completed in a class whose course grants certifications whose
     * requirements they do not meet, naming each with what is missing.
     *
     * @param  Person  $person  Who would be marked.
     * @param  list<int>  $certificationKeys  The row keys of the certifications the class's course grants.
     * @return ?Refusal A refusal with code `requirementsNotMet`.
     */
    #[\Override]
    public function checkRequirements(Person $person, array $certificationKeys): ?Refusal
    {
        $certifications = $certificationKeys === [] ? [] : array_values(Certification::query()->whereKey(array_values(array_unique($certificationKeys)))->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all());
        $lacking = $this->holdings->lackingRequirements([$person], $certifications)[$person->id] ?? [];
        $described = $lacking === [] ? [] : $this->requirements->described($lacking, $certifications);
        if ($described === []) {
            return null;
        }
        $missing = [];
        foreach ($described as $certification) {
            foreach ($certification['unmetRequirements'] as $requirement) {
                // One requirement two certifications ask is said once.
                $missing[$requirement['type'].':'.($requirement['document']['id'] ?? '').':'.($requirement['accepts'] ?? '')] = $requirement;
            }
        }

        return new Refusal(
            RefusalCode::RequirementsNotMet,
            'You can\'t mark this person completed until they have: '.RequirementWords::listed(array_values($missing)).'.',
            'The class\'s course grants a certification whose requirements the person does not meet.',
            certifications: $described,
        );
    }

    /**
     * Of some people on the roster of a class of a course, those who do not meet a requirement of a
     * certification the course grants (CERT-15).
     *
     * @param  int  $courseKey  The course's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int> The row keys of those lacking a requirement, in the order given.
     */
    #[\Override]
    public function listLackingRequirements(int $courseKey, array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $granted = array_values(Certification::query()->where('course_id', $courseKey)->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all());
        if ($granted === []) {
            return [];
        }
        $people = array_values(Person::query()->whereKey(array_values(array_unique($personKeys)))->orderBy('id')->get()->all());
        $lacking = $this->holdings->lackingRequirements($people, $granted);

        return array_values(array_filter($personKeys, static fn (int $key): bool => isset($lacking[$key])));
    }

    /**
     * How a person's holding of a certification stands today; null where they hold none, revoked or with
     * no grant on record.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function stateOf(Person $person, Certification $certification): ?CertificationState
    {
        $holding = CertificationHolding::query()->where('person_id', $person->id)->where('certification_id', $certification->id)->whereNull('revoked_at')->first();
        $last = $holding === null ? null : CertificationGrant::query()->where('certification_holding_id', $holding->id)->orderByDesc('id')->first();

        return $holding === null || $last === null ? null : $this->holdings->standingOf($holding, $certification, $last, $this->holdings->today())->state;
    }

    /**
     * The answers for some certifications.
     *
     * @param  list<Certification>  $certifications  The certifications.
     * @return list<ClassCertification>
     */
    private static function answers(array $certifications): array
    {
        return array_map(static fn (Certification $certification): ClassCertification => new ClassCertification($certification->id, $certification->publicId(), $certification->name), $certifications);
    }
}
