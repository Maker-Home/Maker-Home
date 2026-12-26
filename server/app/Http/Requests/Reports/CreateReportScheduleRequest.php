<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

use App\Enums\Reports\ReportScheduleFrequency;
use App\Http\Requests\ApiRequest;
use App\Services\Reports\ReportKeyPathResolver;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Notifications\TransportDestination;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of scheduling a report (REP-5, SLK-10): the report, or a saved view of it, how often, and where
 * it goes: a role, whose holders are worked out each time it is sent, or a shared destination, one and not
 * both.
 */
#[Example(['reportKey' => 'membershipCounts', 'frequency' => 'weekly', 'roleId' => 'Lt4wQ9zN'])]
#[Describes('The key of the report it sends, one the caller may run.', field: 'reportKey')]
#[Describes('A saved view of the report that is the caller\'s own, whose parameters and group are copied onto the schedule when it is made, so a later change or removal of the view changes nothing it sends; left out, the report with none.', field: 'savedViewId')]
#[Describes('How often it is sent.', field: 'frequency')]
#[Describes('The role whose holders, as they are when it is sent, are each given the run; given where no destination is.', field: 'roleId', checkedBeyondRules: true)]
#[Describes('The destination it is posted to, where only the report\'s name and its day are posted, with how many rows it found only for a report that holds no personal data; given where no role is.', field: 'destination')]
#[Describes('An installed message transport that carries chat to a destination, which reaches the destination; another is refused unknownReference.', field: 'destination.pluginId')]
#[Describes('The transport\'s own name or id for the destination.', field: 'destination.destination')]
final class CreateReportScheduleRequest extends ApiRequest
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
            'reportKey' => ['required', 'string', 'max:'.ReportKeyPathResolver::KEY_MAX_LENGTH, 'regex:/'.ReportKeyPathResolver::KEY_PATTERN.'/'],
            'savedViewId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'frequency' => ['required', Rule::enum(ReportScheduleFrequency::class)],
            'roleId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'destination' => ['sometimes', 'array', 'min:1'],
            'destination.pluginId' => ['required_with:destination', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'destination.destination' => ['required_with:destination', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The check the rules cannot state: a role or a destination, one and not both.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['roleId' => function (Validator $validator): void {
            if ($this->has('roleId') === $this->has('destination')) {
                $validator->errors()->add('roleId', 'A schedule goes to a role or to a destination, one and not both.');
            }
        }];
    }

    /** The report's key. */
    public function reportKey(): string
    {
        return (string) $this->validated('reportKey');
    }

    /** The saved view's id; null for none. */
    public function savedViewId(): ?string
    {
        $id = $this->validated('savedViewId');

        return is_string($id) ? $id : null;
    }

    /** How often. */
    public function frequency(): ReportScheduleFrequency
    {
        return ReportScheduleFrequency::from((string) $this->validated('frequency'));
    }

    /** The role's id; null for a destination. */
    public function roleId(): ?string
    {
        $id = $this->validated('roleId');

        return is_string($id) ? $id : null;
    }

    /**
     * The destination; null for a role.
     *
     * @throws \LogicException When a plugin id passed the rules and is not an id, which the rules prevent.
     */
    public function destination(): ?TransportDestination
    {
        $destination = $this->validated('destination');
        if (! is_array($destination)) {
            return null;
        }
        $pluginId = PublicId::fromText((string) $destination['pluginId']);
        if ($pluginId instanceof Refusal) {
            throw new \LogicException('A destination\'s plugin id is checked by the rules.');
        }

        return new TransportDestination($pluginId, (string) $destination['destination']);
    }
}
