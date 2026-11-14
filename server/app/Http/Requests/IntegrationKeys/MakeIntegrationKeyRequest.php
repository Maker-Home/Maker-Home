<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\IntegrationKeys\IntegrationKeyFields;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of making an integration key (docs/design.md API-22, PRM-12, INT-14): its name, the
 * permissions it is given from the catalogue, when it stops working, if it should, and how often it is
 * expected to call, if it is. Beyond the rules, an end is still to come. Whether the maker may give
 * those permissions is the operation's to answer.
 */
#[Describes('When the key ends by itself, where it should: a moment later than now.', field: 'endsAt', checkedBeyondRules: true)]
#[Example(['name' => 'Frontend key', 'permissions' => ['system.callerAddress.state']])]
final class MakeIntegrationKeyRequest extends ApiRequest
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
            'name' => ['required', 'string', 'min:1', 'max:'.IntegrationKeyFields::NAME_LENGTH],
            'permissions' => ['required', 'list', 'min:1', 'max:'.IntegrationKeyFields::MOST_PERMISSIONS],
            'permissions.*' => [Rule::enum(Permission::class)],
            'endsAt' => ['sometimes', 'nullable', 'string', 'date_format:'.IntegrationKeyFields::MOMENT_FORMATS],
            'expectedEverySeconds' => ['sometimes', 'nullable', 'integer:strict', 'min:'.IntegrationKeyFields::FEWEST_EXPECTED_SECONDS, 'max:'.IntegrationKeyFields::MOST_EXPECTED_SECONDS],
        ];
    }

    /**
     * The checks the rules cannot state.
     *
     * @param  ClockInterface  $clock  The time now.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(ClockInterface $clock): array
    {
        return ['endsAt' => function (Validator $validator) use ($clock): void {
            $endsAt = $this->input('endsAt');
            if ($validator->errors()->isEmpty() && is_string($endsAt) && CarbonImmutable::parse($endsAt)->lessThanOrEqualTo($clock->now())) {
                $validator->errors()->add('endsAt', 'A key ends later than now.');
            }
        }];
    }

    /**
     * Its name, as sent.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * What it is given, each once, in the order sent.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        $sent = $this->validated('permissions');

        return is_array($sent) ? IntegrationKeyFields::permissionsOf($sent) : [];
    }

    /**
     * When it stops working; null for no end.
     */
    public function endsAt(): ?\DateTimeImmutable
    {
        $endsAt = $this->validated('endsAt');

        return is_string($endsAt) ? CarbonImmutable::parse($endsAt)->utc()->toDateTimeImmutable() : null;
    }

    /**
     * How often it is expected to call at least; null for no expectation.
     */
    public function expectedEverySeconds(): ?int
    {
        $seconds = $this->validated('expectedEverySeconds');

        return is_int($seconds) ? $seconds : null;
    }
}
