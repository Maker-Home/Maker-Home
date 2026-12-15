<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Certifications\RenewalMethod;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\AttachedDocumentFields;
use App\Http\Requests\Requirements\RequirementFields;
use App\Models\Certifications\Certification;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;
use App\Support\Contract\NotARecord;
use Illuminate\Validation\Validator;

/**
 * The input of defining a certification (docs/design.md CERT-1, CERT-6, CERT-7, CERT-15, CNT-7): its name, and whatever
 * else is wanted, the documents it carries among them, each with the default it takes when left out.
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
#[Describes(CertificationFields::PROGRAM_WORDS.' Left out for none.', field: 'programId')]
#[Describes(CertificationFields::REFRESHER_WORDS.' Left out for none.', field: 'refresherProgramId')]
#[Describes(CertificationFields::PROGRAM_CHANNEL_WORDS, field: 'removesFromProgramChannel')]
#[InputDefault('removesFromProgramChannel', false)]
#[Describes(CertificationFields::DOCUMENTS_WORDS.' Left out, it carries none.', field: 'documentIds')]
#[Describes(CertificationFields::REQUIREMENTS_WORDS.' Left out for none.', field: 'requirements', checkedBeyondRules: true)]
#[Describes(RequirementFields::TYPE_WORDS, field: 'requirements.*.type')]
#[Describes(RequirementFields::DOCUMENT_WORDS, field: 'requirements.*.documentId', checkedBeyondRules: true)]
#[Describes(RequirementFields::ACCEPTS_WORDS, field: 'requirements.*.accepts', checkedBeyondRules: true)]
#[NamedInput('requirements.*', RequirementFields::SCHEMA)]
#[Example(['name' => 'Track saw', 'description' => 'Safe use of the track saw: the guard, the riving knife and the rail.', 'areaId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'validityDays' => 365, 'renewalMethods' => ['refresherProgram', 'grant']])]
#[NotARecord('documentIds', 'The operation\'s own step judges each document in the list\'s order, one not on record, retired or not readable alike at its own place, so a place tells nothing of whether a document exists.')]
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
        return [...CertificationFields::rules('required'), ...AttachedDocumentFields::rules()];
    }

    /**
     * The checks the rules cannot state, of the list of requirements.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return RequirementFields::after($this, true);
    }

    /**
     * The requirements asked for, in order; none where none are sent.
     *
     * @return list<array{type: RequirementType, documentId: ?string, accepts: ?CredentialAccepts}>
     */
    public function requirements(): array
    {
        return RequirementFields::requirements($this) ?? [];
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
     * The documents it carries, in order, as sent; null where they are not sent.
     *
     * @return ?list<string>
     */
    public function documentIds(): ?array
    {
        return AttachedDocumentFields::ids($this);
    }

    /**
     * The program that grants it; null for none.
     */
    public function programId(): ?string
    {
        return CertificationFields::text($this->validated(), 'programId');
    }

    /**
     * The program that refreshes it; null for none.
     */
    public function refresherProgramId(): ?string
    {
        return CertificationFields::text($this->validated(), 'refresherProgramId');
    }

    /**
     * Whether it removes people from its program's channel.
     */
    public function removesFromProgramChannel(): bool
    {
        return $this->validated('removesFromProgramChannel', InputDefault::of(self::class, 'removesFromProgramChannel')) === true;
    }
}
