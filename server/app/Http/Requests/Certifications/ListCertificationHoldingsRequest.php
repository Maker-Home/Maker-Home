<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Certifications\CertificationState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the holdings of certifications (docs/design.md CERT-6, CERT-13): only those of one
 * certification, only those that stand one way today, each if wanted, and the page.
 */
#[Describes('Only the holdings of this certification, by its id.', field: 'certificationId')]
#[Describes('Only the holdings that stand so today, in the organization\'s time zone.', field: 'state')]
#[Filter('certificationId', reads: 'certification')]
#[Filter('state')]
final class ListCertificationHoldingsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'certificationId' => ['sometimes', 'string', CertificationFields::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(CertificationState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The certification asked for; null for any.
     */
    public function certificationId(): ?string
    {
        return CertificationFields::text($this->validated(), 'certificationId');
    }

    /**
     * The state asked for; null for any.
     */
    public function state(): ?CertificationState
    {
        $state = $this->validated('state');

        return is_string($state) ? CertificationState::from($state) : null;
    }
}
