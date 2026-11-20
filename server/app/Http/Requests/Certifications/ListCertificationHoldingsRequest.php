<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Certifications\CertificationState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The input of listing the holdings of certifications (docs/design.md CERT-6, CERT-13): only those of one
 * certification, only those that stand one way today, only those of certifications that carry permissions
 * (PRM-8), each if wanted, and the page.
 */
#[Describes('Only the holdings of this certification, by its id.', field: 'certificationId')]
#[Describes('Only the holdings that stand so today, in the organization\'s time zone.', field: 'state')]
#[Filter('certificationId', reads: 'certification')]
#[Describes('`true` for only the holdings of the certifications that carry any permission, `false` for only those of the certifications that carry none. Left out for both. Taken only from a caller who sees the roles of every person.', field: 'carriesPermissions')]
#[Filter('state')]
#[Filter('carriesPermissions', reads: 'carries')]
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
            'carriesPermissions' => ['sometimes', new QueryBoolean],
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

    /**
     * Whether only the holdings of the certifications that carry any permission are asked for, only those
     * of the certifications that carry none, or either.
     */
    public function carriesPermissions(): ?bool
    {
        $value = $this->validated('carriesPermissions');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
