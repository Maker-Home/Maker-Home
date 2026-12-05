<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of ending an affiliation for a lower price early (docs/design.md MEM-23): why.
 */
#[Describes('Why the affiliation is ended early, for the admins who read the person\'s affiliations; never shown to the person.', field: 'reason')]
#[Example(['reason' => 'No longer enrolled'])]
final class EndAffiliationRequest extends ApiRequest
{
    /**
     * The reason, required, 1 to 200 characters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:200']];
    }

    /**
     * The reason, its spaces at the ends removed.
     */
    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
