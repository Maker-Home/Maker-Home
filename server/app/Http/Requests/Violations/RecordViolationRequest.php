<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Models\Violations\ViolationType;
use App\Support\Api\InputRecords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of recording a violation on a person (docs/design.md VIO-2): its type, when it happened, what
 * happened, and optionally the words for the person, what follows, where, and links. Who recorded it is the
 * caller, and when is now.
 */
#[Describes('The violation type. A retired type is refused as unknownReference.', field: 'violationTypeId')]
#[Describes('When it happened: not later than now.', field: 'occurredAt')]
#[Describes('What happened, in the admins\' words. The person is never given it.', field: 'happened')]
#[Describes('The words for the person, which the notice carries where the type tells the person. Left out for none.', field: 'wordsForPerson')]
#[Describes('What follows. Left out for the type\'s usual consequence; null for none.', field: 'consequence')]
#[Describes('Where it happened, an area. Not sent with toolId.', field: 'areaId')]
#[Describes('Where it happened, a tool. Not sent with areaId.', field: 'toolId')]
#[Describes('Up to ten links to evidence, each an https address.', field: 'links')]
#[Example(['violationTypeId' => 'Ab3dEf6hIj9kLm2nOp5qRs', 'occurredAt' => '2026-05-04T18:30:00Z', 'happened' => 'Used the lathe without eye protection after a reminder.', 'wordsForPerson' => 'Please wear eye protection at the lathe.', 'links' => ['https://files.example.org/photo.jpg']])]
final class RecordViolationRequest extends ApiRequest
{
    use ViolationTextRules;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'violationTypeId' => ['required', 'string', LedgerFields::ID_PATTERN],
            'occurredAt' => ['required', 'string', LedgerFields::MOMENT_FORMATS],
            ...$this->textRules('required', false),
        ];
    }

    /**
     * The type named, as the step that resolves input ids found it; null for none.
     */
    public function violationType(): ?ViolationType
    {
        return InputRecords::of($this)->one('violationTypeId', ViolationType::class);
    }

    /**
     * When it happened.
     */
    public function occurredAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $this->validated('occurredAt'));
    }
}
