<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Catalogue\HardwareKind;
use App\Enums\Hardware\HardwareState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The input of listing the hardware (docs/design.md D38, INT-14): only hardware of one kind, only
 * hardware that stands one way, only hardware that has, or has not, gone quiet, each if wanted, and the
 * page.
 */
#[Describes('Only hardware of this kind.', field: 'kind')]
#[Describes('Only hardware that stands so now.', field: 'state')]
#[Describes('Only hardware that has, or has not, gone quiet. Only working hardware can have gone quiet.', field: 'quiet')]
final class ListHardwareRequest extends ApiRequest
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
            'kind' => ['sometimes', Rule::enum(HardwareKind::class)],
            'state' => ['sometimes', Rule::enum(HardwareState::class)],
            'quiet' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only hardware of this kind; null for every kind.
     */
    public function kind(): ?HardwareKind
    {
        $kind = $this->validated('kind');

        return is_string($kind) ? HardwareKind::from($kind) : null;
    }

    /**
     * Only hardware that stands so; null for every state.
     */
    public function state(): ?HardwareState
    {
        $state = $this->validated('state');

        return is_string($state) ? HardwareState::from($state) : null;
    }

    /**
     * Only hardware that has, or has not, gone quiet; null for both. {@see QueryBoolean} passes the text
     * or a boolean.
     */
    public function quiet(): ?bool
    {
        $value = $this->validated('quiet');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
