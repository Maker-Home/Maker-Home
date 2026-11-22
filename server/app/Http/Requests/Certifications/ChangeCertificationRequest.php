<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Certifications\RenewalMethod;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\AttachedDocumentFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use Illuminate\Validation\Validator;

/**
 * The input of changing a certification (docs/design.md CERT-1, CERT-6, CERT-7, CERT-12, CERT-15, CNT-7): any of
 * its fields, and the documents it carries.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[Describes(CertificationFields::NAME_WORDS.' A certification always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes(CertificationFields::DESCRIPTION_WORDS.' Empty for none.', field: 'description')]
#[Describes(CertificationFields::AREA_WORDS.' The caller must reach the new area too.', field: 'areaId')]
#[Describes(CertificationFields::VALIDITY_WORDS.' A new figure takes effect today: no holder\'s period counts its days from before today, so nobody\'s runs out at once.', field: 'validityDays')]
#[Describes(CertificationFields::RENEWAL_OPENS_WORDS, field: 'renewalOpensDays')]
#[Describes(CertificationFields::RENEWABLE_AFTER_WORDS, field: 'renewableDaysAfterExpiry')]
#[Describes(CertificationFields::RENEWAL_METHODS_WORDS.' Empty for none, so that it is earned again from the start each time.', field: 'renewalMethods')]
#[Describes(CertificationFields::COURSE_WORDS, field: 'courseId')]
#[Describes(CertificationFields::REFRESHER_WORDS, field: 'refresherCourseId')]
#[Describes(CertificationFields::BY_HAND_WORDS, field: 'grantedByHand')]
#[Describes(CertificationFields::ID_CHECK_WORDS, field: 'requiresIdCheck')]
#[Describes(CertificationFields::COURSE_CHANNEL_WORDS, field: 'removesFromCourseChannel')]
#[Describes('The documents it carries, whole, in the order they are shown, up to 20: a document a person needs for as long as they may use the tool, such as its procedure, which they find on its card among their certifications. Empty for none. One document may also go with a course. A document named twice is refused with malformed, and one not on record, retired, or one the caller neither reads nor writes that it does not carry already, with unknownReference. A caller who does not manage documents names only those it carries already and those they write as its steward: any other they read is refused with permissionMissing naming messages.document.manage. Left out, it is unchanged.', field: 'documentIds')]
#[Describes(CertificationFields::REQUIREMENTS_WORDS.' Left out, it is unchanged.', field: 'requirements', checkedBeyondRules: true)]
#[Describes(CertificationFields::REQUIREMENT_TYPE_WORDS, field: 'requirements.*.type')]
#[Describes(CertificationFields::REQUIREMENT_DOCUMENT_WORDS, field: 'requirements.*.documentId', checkedBeyondRules: true)]
#[Describes(CertificationFields::REQUIREMENT_ACCEPTS_WORDS, field: 'requirements.*.accepts', checkedBeyondRules: true)]
#[NamedInput('requirements.*', CertificationFields::REQUIREMENT_SCHEMA)]
#[Example(['validityDays' => 730, 'renewalMethods' => ['grant']])]
final class ChangeCertificationRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...CertificationFields::rules('sometimes'), ...AttachedDocumentFields::rules()];
    }

    /**
     * The checks the rules cannot state: a name sent is not empty, and the list of requirements.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['name' => function (Validator $validator): void {
            if ($this->input('name') === '') {
                $validator->errors()->add('name', 'A certification has a name.');
            }
        }, ...CertificationFields::afterRequirements($this)];
    }

    /**
     * The requirements sent, whole, in order; null where they are not sent.
     *
     * @return ?list<array{type: RequirementType, documentId: ?string, accepts: ?CredentialAccepts}>
     */
    public function requirements(): ?array
    {
        return CertificationFields::requirements($this);
    }

    /**
     * Whether a field is sent, null among the values.
     *
     * @param  string  $field  The field.
     */
    public function sends(string $field): bool
    {
        return array_key_exists($field, $this->validated());
    }

    /**
     * A text field sent; null where it is not sent, or is sent null.
     *
     * @param  string  $field  The field.
     */
    public function text(string $field): ?string
    {
        return CertificationFields::text($this->validated(), $field);
    }

    /**
     * A number field sent; null where it is not sent, or is sent null.
     *
     * @param  string  $field  The field.
     */
    public function number(string $field): ?int
    {
        return CertificationFields::number($this->validated(), $field);
    }

    /**
     * The ways of renewal sent; null where they are not sent.
     *
     * @return ?list<RenewalMethod>
     */
    public function renewalMethods(): ?array
    {
        return $this->sends('renewalMethods') ? CertificationFields::renewalMethods($this->validated()) : null;
    }

    /**
     * Whether it may now be granted by hand; null where it is not sent.
     */
    public function grantedByHand(): ?bool
    {
        $sent = $this->validated('grantedByHand');

        return is_bool($sent) ? $sent : null;
    }

    /**
     * Whether it now requires an identity check; null where it is not sent.
     */
    public function requiresIdCheck(): ?bool
    {
        $sent = $this->validated('requiresIdCheck');

        return is_bool($sent) ? $sent : null;
    }

    /**
     * The documents it carries, whole, in order, as sent; null where they are not sent.
     *
     * @return ?list<string>
     */
    public function documentIds(): ?array
    {
        return AttachedDocumentFields::ids($this);
    }

    /**
     * Whether it now removes people from its course's channel; null where it is not sent.
     */
    public function removesFromCourseChannel(): ?bool
    {
        $sent = $this->validated('removesFromCourseChannel');

        return is_bool($sent) ? $sent : null;
    }
}
