<?php

declare(strict_types=1);

namespace App\Http\Requests\Claims;

use App\Enums\Claims\ClaimRunPeople;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use Illuminate\Validation\Rule;

/**
 * The input of a run of invitations to claim (docs/design.md MIG-4, W-72): whom it sends to, the most it
 * sends, and whether it only counts, which it does unless told otherwise.
 */
#[Describes('Whom it sends to: those nobody has invited, those whose link ran out, or either.', field: 'whom')]
#[Describes('The most invitations it sends, never past the setting `claimInvitationRunMost`.', field: 'most')]
#[Describes('True to count only and send nothing; false to send.', field: 'dryRun')]
#[InputDefault('dryRun', true)]
#[Example(['whom' => 'notInvited', 'most' => 100, 'dryRun' => true])]
final class StartClaimInvitationRunRequest extends ApiRequest
{
    /** The most a run is ever asked to send. */
    public const int MOST = 10_000;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'whom' => ['required', Rule::enum(ClaimRunPeople::class)],
            'most' => ['required', 'integer:strict', 'min:1', 'max:'.self::MOST],
            'dryRun' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * Whom it sends to.
     */
    public function whom(): ClaimRunPeople
    {
        return ClaimRunPeople::from((string) $this->validated('whom'));
    }

    /**
     * The most it sends.
     */
    public function most(): int
    {
        return (int) $this->validated('most');
    }

    /**
     * Whether it only counts.
     */
    public function dryRun(): bool
    {
        return $this->validated('dryRun', InputDefault::of(self::class, 'dryRun')) === true;
    }
}
