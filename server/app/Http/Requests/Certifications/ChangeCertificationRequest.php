<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Certifications\RenewalMethod;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use Illuminate\Validation\Validator;

/**
 * The input of changing a certification (docs/design.md CERT-1, CERT-6, CERT-7, CERT-12, CERT-15): any of its
 * fields.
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
        return CertificationFields::rules('sometimes');
    }

    /**
     * The checks the rules cannot state: a name sent is not empty.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['name' => function (Validator $validator): void {
            if ($this->input('name') === '') {
                $validator->errors()->add('name', 'A certification has a name.');
            }
        }];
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
     * Whether it now removes people from its course's channel; null where it is not sent.
     */
    public function removesFromCourseChannel(): ?bool
    {
        $sent = $this->validated('removesFromCourseChannel');

        return is_bool($sent) ? $sent : null;
    }
}
