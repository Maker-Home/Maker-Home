<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Enums\Imports\ImportLineKind;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of settling a record the source no longer gives (docs/design.md MIG-3, R117): the import
 * source, the kind and the source's own id for the record, as the run listed them, and for a membership
 * the day it ends on, where it is to end. Whether the record is one the newest whole run listed is the
 * operation's to answer, with `unknownReference`.
 */
#[Describes('The import source.', field: 'providerId')]
#[Describes('The kind of record, as the run\'s line names it.', field: 'kind')]
#[Describes('The source\'s own id for the record, as the run listed it.', field: 'sourceReference')]
#[Describes('For a membership the import source bills, its last day: each of its spans that reads later is corrected to it. The membership then stands as any whose paid days have run out: in grace, and so still a member, for its plan\'s grace days after that day, then lapsed; it does not read ended. Left out, nothing of the membership changes.', field: 'endsOn')]
final class SettleGoneImportRecordRequest extends ApiRequest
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
            'providerId' => ['required', 'string', ListImportRunsRequest::ID_PATTERN],
            'kind' => ['required', Rule::enum(ImportLineKind::class)],
            'sourceReference' => ['required', 'string', 'min:1', 'max:200'],
            'endsOn' => ['sometimes', 'nullable', 'string', PlanFields::DAY_FORMAT],
        ];
    }

    /**
     * The import source's public id.
     */
    public function providerId(): string
    {
        return (string) $this->validated('providerId');
    }

    /**
     * The kind, as a run's line names it.
     */
    public function kind(): ImportLineKind
    {
        return ImportLineKind::from((string) $this->validated('kind'));
    }

    /**
     * The source's own id for the record.
     */
    public function sourceReference(): string
    {
        return (string) $this->validated('sourceReference');
    }

    /**
     * The membership's last day, `Y-m-d`; null to end nothing.
     */
    public function endsOn(): ?string
    {
        $day = $this->validated('endsOn');

        return is_string($day) ? $day : null;
    }
}
