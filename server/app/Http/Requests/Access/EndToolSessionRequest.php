<?php

declare(strict_types=1);

namespace App\Http\Requests\Access;

use App\Enums\Access\ToolSessionEndReason;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

/**
 * The input of a reader's end of a tool session it opened (docs/design.md ACC-8, ACC-9, ACC-24): why it
 * ended and when, each if wanted. A scan off is not a reason a reader sends: the access check records it.
 */
#[Describes('Why it ended: `done` where the person pressed Done, `timeUp` where the reader\'s timer ran out, `idle` where the tool reported idle, `stopped` where the reader switched the tool off for a cause of its own. `done` where left out.', field: 'reason')]
#[Describes('When it ended, by the reader\'s clock, as when an end could not be sent at once; now where left out. It is brought between the session\'s start and the earlier of now and its limit.', field: 'endedAt')]
#[Example(['reason' => 'done', 'endedAt' => '2030-01-15T18:12:00Z'])]
final class EndToolSessionRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'reason' => ['sometimes', 'string', Rule::enum(ToolSessionEndReason::class)->only(ToolSessionEndReason::reported())],
            'endedAt' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
        ];
    }

    /**
     * Why it ended; `done` where left out.
     */
    public function reason(): ToolSessionEndReason
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? ToolSessionEndReason::from($reason) : ToolSessionEndReason::Done;
    }

    /**
     * When it ended, in UTC; null where left out, for now.
     */
    public function endedAt(): ?\DateTimeImmutable
    {
        $value = $this->validated('endedAt');

        return is_string($value) ? CarbonImmutable::parse($value)->utc()->toDateTimeImmutable() : null;
    }
}
