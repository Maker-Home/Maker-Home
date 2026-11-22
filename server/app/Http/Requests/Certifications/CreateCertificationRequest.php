<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Certifications\RenewalMethod;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Http\Requests\ApiRequest;
use App\Models\Certifications\Certification;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;
use Illuminate\Validation\Validator;

/**
 * The input of defining a certification (docs/design.md CERT-1, CERT-6, CERT-7, CERT-15): its name, and whatever
 * else is wanted, each with the default it takes when left out.
 */
#[Describes(CertificationFields::NAME_WORDS, field: 'name')]
#[Describes(CertificationFields::DESCRIPTION_WORDS, field: 'description')]
#[InputDefault('description', '')]
#[Describes(CertificationFields::AREA_WORDS.' Left out for none.', field: 'areaId')]
#[Describes(CertificationFields::VALIDITY_WORDS.' Left out for one that never expires.', field: 'validityDays')]
#[Describes(CertificationFields::RENEWAL_OPENS_WORDS, field: 'renewalOpensDays')]
#[InputDefault('renewalOpensDays', Certification::RENEWAL_OPENS_DAYS)]
#[Describes(CertificationFields::RENEWABLE_AFTER_WORDS, field: 'renewableDaysAfterExpiry')]
#[InputDefault('renewableDaysAfterExpiry', Certification::RENEWABLE_DAYS_AFTER_EXPIRY)]
#[Describes(CertificationFields::RENEWAL_METHODS_WORDS.' Left out for none, so that it is earned again from the start each time.', field: 'renewalMethods')]
#[Describes(CertificationFields::COURSE_WORDS.' Left out for none.', field: 'courseId')]
#[Describes(CertificationFields::REFRESHER_WORDS.' Left out for none.', field: 'refresherCourseId')]
#[Describes(CertificationFields::BY_HAND_WORDS, field: 'grantedByHand')]
#[InputDefault('grantedByHand', true)]
#[Describes(CertificationFields::ID_CHECK_WORDS, field: 'requiresIdCheck')]
#[InputDefault('requiresIdCheck', false)]
#[Describes(CertificationFields::COURSE_CHANNEL_WORDS, field: 'removesFromCourseChannel')]
#[InputDefault('removesFromCourseChannel', false)]
#[Describes(CertificationFields::REQUIREMENTS_WORDS.' Left out for none.', field: 'requirements', checkedBeyondRules: true)]
#[Describes(CertificationFields::REQUIREMENT_TYPE_WORDS, field: 'requirements.*.type')]
#[Describes(CertificationFields::REQUIREMENT_DOCUMENT_WORDS, field: 'requirements.*.documentId', checkedBeyondRules: true)]
#[Describes(CertificationFields::REQUIREMENT_ACCEPTS_WORDS, field: 'requirements.*.accepts', checkedBeyondRules: true)]
#[NamedInput('requirements.*', CertificationFields::REQUIREMENT_SCHEMA)]
#[Example(['name' => 'Table saw', 'description' => 'Safe use of the table saw: the guard, the riving knife and the push sticks.', 'areaId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'validityDays' => 365, 'renewalMethods' => ['refresherCourse', 'grant']])]
final class CreateCertificationRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return CertificationFields::rules('required');
    }

    /**
     * The checks the rules cannot state, of the list of requirements.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return CertificationFields::afterRequirements($this);
    }

    /**
     * The requirements asked for, in order; none where none are sent.
     *
     * @return list<array{type: RequirementType, documentId: ?string, accepts: ?CredentialAccepts}>
     */
    public function requirements(): array
    {
        return CertificationFields::requirements($this) ?? [];
    }

    /**
     * The name asked for.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * The description asked for; empty where none is sent.
     */
    public function description(): string
    {
        return (string) $this->validated('description', InputDefault::of(self::class, 'description'));
    }

    /**
     * The area asked for; null for none.
     */
    public function areaId(): ?string
    {
        return CertificationFields::text($this->validated(), 'areaId');
    }

    /**
     * The validity period asked for, in days; null for one that never expires.
     */
    public function validityDays(): ?int
    {
        return CertificationFields::number($this->validated(), 'validityDays');
    }

    /**
     * The days before a period ends that renewal opens.
     */
    public function renewalOpensDays(): int
    {
        return CertificationFields::number($this->validated(), 'renewalOpensDays') ?? (int) InputDefault::of(self::class, 'renewalOpensDays');
    }

    /**
     * The days after a period ends it can still be renewed.
     */
    public function renewableDaysAfterExpiry(): int
    {
        return CertificationFields::number($this->validated(), 'renewableDaysAfterExpiry') ?? (int) InputDefault::of(self::class, 'renewableDaysAfterExpiry');
    }

    /**
     * The ways of renewal asked for; none where none are sent.
     *
     * @return list<RenewalMethod>
     */
    public function renewalMethods(): array
    {
        return CertificationFields::renewalMethods($this->validated());
    }

    /**
     * The course that grants it; null for none.
     */
    public function courseId(): ?string
    {
        return CertificationFields::text($this->validated(), 'courseId');
    }

    /**
     * The course that refreshes it; null for none.
     */
    public function refresherCourseId(): ?string
    {
        return CertificationFields::text($this->validated(), 'refresherCourseId');
    }

    /**
     * Whether it may be granted by hand.
     */
    public function grantedByHand(): bool
    {
        return $this->validated('grantedByHand', InputDefault::of(self::class, 'grantedByHand')) === true;
    }

    /**
     * Whether it requires an identity check.
     */
    public function requiresIdCheck(): bool
    {
        return $this->validated('requiresIdCheck', InputDefault::of(self::class, 'requiresIdCheck')) === true;
    }

    /**
     * Whether it removes people from its course's channel.
     */
    public function removesFromCourseChannel(): bool
    {
        return $this->validated('removesFromCourseChannel', InputDefault::of(self::class, 'removesFromCourseChannel')) === true;
    }
}
