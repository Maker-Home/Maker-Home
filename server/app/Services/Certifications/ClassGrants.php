<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Certifications\ClassCertifications;
use App\Enums\Certifications\CertificationState;
use App\Enums\Certifications\GrantMethod;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Support\Api\StandardRefusals;
use App\Support\Certifications\ClassCertification;
use App\Support\Refusal;

/**
 * The certifications part's answer to a class's attendance ({@see ClassCertifications}; docs/design.md
 * CERT-3, CERT-7): what a course grants and refreshes, and the grant of each, made through
 * {@see CertificationHoldings} as every grant is, by the method of completing a class and with the class
 * as its source. The certification's row is taken for update first, as a grant by hand takes it.
 */
final readonly class ClassGrants implements ClassCertifications
{
    /**
     * @param  CertificationHoldings  $holdings  Grants each.
     */
    public function __construct(private CertificationHoldings $holdings) {}

    /**
     * The certifications a course grants.
     *
     * @param  int  $courseKey  The course's row key.
     * @return list<ClassCertification>
     */
    #[\Override]
    public function grantedBy(int $courseKey): array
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
    public function refreshedBy(int $courseKey): array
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
    public function byKeys(array $keys): array
    {
        $found = [];
        foreach ($keys === [] ? [] : self::answers(array_values(Certification::query()->whereKey(array_values(array_unique($keys)))->orderBy('name')->orderBy('id')->get()->all())) as $answer) {
            $found[$answer->key] = $answer;
        }

        return $found;
    }

    /**
     * Grant a certification for a class completed.
     *
     * @param  Person  $person  Who completed it.
     * @param  int  $certificationKey  The certification's row key.
     * @param  int  $eventKey  The class's row key.
     * @param  Person  $by  Who grants it.
     * @return true|Refusal A refusal: `certificationHeld`; `notFound` for one deleted.
     */
    #[\Override]
    public function grantForClass(Person $person, int $certificationKey, int $eventKey, Person $by): true|Refusal
    {
        $certification = Certification::query()->whereKey($certificationKey)->lockForUpdate()->first();
        if ($certification === null || $certification->retired_at !== null) {
            return StandardRefusals::notFound();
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
     * @param  Person  $by  Who renews it.
     */
    #[\Override]
    public function renewForClass(Person $person, int $certificationKey, int $eventKey, Person $by): bool
    {
        $certification = Certification::query()->whereKey($certificationKey)->lockForUpdate()->first();
        if ($certification === null || $certification->retired_at !== null || ! $certification->renews_by_refresher_course) {
            return false;
        }
        $holding = CertificationHolding::query()->where('person_id', $person->id)->where('certification_id', $certification->id)->whereNull('revoked_at')->first();
        $last = $holding === null ? null : CertificationGrant::query()->where('certification_holding_id', $holding->id)->orderByDesc('id')->first();
        if ($holding === null || $last === null) {
            return false;
        }
        $state = $this->holdings->standingOf($holding, $certification, $last, $this->holdings->today())->state;
        if (! in_array($state, [CertificationState::DueForRenewal, CertificationState::Expired], true)) {
            return false;
        }

        return ! $this->holdings->grant($person, $certification, GrantMethod::ClassCompleted, $by, null, $eventKey) instanceof Refusal;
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
