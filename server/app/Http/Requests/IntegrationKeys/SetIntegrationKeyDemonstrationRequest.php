<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\IntegrationKeys\IntegrationKeyFields;
use App\Support\IntegrationKeys\KeyDemonstration;
use App\Support\IntegrationKeys\KeyScreen;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of putting an integration key in a demonstration (docs/design.md R576, D240): its name and,
 * where given, its end, which replace any demonstration the key was in. Beyond the rules, the name is of
 * the shape a layout's name has, and an end is later than now and at most a day ahead.
 */
#[Describes('The demonstration to play, sent whole: it replaces any the key was in. While it lasts, every access check from the key is refused.')]
#[Describes('The name of the demonstration, which the thing behind the key knows and plays by itself: a letter followed by letters and digits, at most 32 of them. The server keeps any name of that shape and does not know what it stands for.', field: 'name', checkedBeyondRules: true)]
#[Describes('When the demonstration ends by itself: later than now and at most a day ahead. Where it is not sent, it ends as many minutes ahead as the setting keyDemonstrationMinutes says, two hours until it is changed.', field: 'endsAt', checkedBeyondRules: true)]
#[Example(['name' => 'frontDoor'])]
final class SetIntegrationKeyDemonstrationRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.KeyScreen::LAYOUT_LENGTH],
            'endsAt' => ['sometimes', 'nullable', 'string', 'date_format:'.IntegrationKeyFields::MOMENT_FORMATS],
        ];
    }

    /**
     * The checks the rules cannot state: the name's shape, and an end within the day ahead.
     *
     * @param  ClockInterface  $clock  The time now.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(ClockInterface $clock): array
    {
        return [
            'name' => function (Validator $validator): void {
                $name = $this->input('name');
                if (! $validator->errors()->has('name') && is_string($name) && ! KeyScreen::isName($name)) {
                    $validator->errors()->add('name', 'A demonstration\'s name is a letter followed by letters and digits, at most '.KeyScreen::LAYOUT_LENGTH.' of them.');
                }
            },
            'endsAt' => function (Validator $validator) use ($clock): void {
                $endsAt = $this->input('endsAt');
                if ($validator->errors()->has('endsAt') || ! is_string($endsAt)) {
                    return;
                }
                $now = CarbonImmutable::instance($clock->now());
                $end = CarbonImmutable::parse($endsAt);
                if ($end->lessThanOrEqualTo($now)) {
                    $validator->errors()->add('endsAt', 'A demonstration ends later than now.');
                } elseif ($end->greaterThan($now->addMinutes(KeyDemonstration::MOST_MINUTES))) {
                    $validator->errors()->add('endsAt', 'A demonstration ends at most a day from now.');
                }
            },
        ];
    }

    /**
     * The demonstration's name, as sent and checked.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * When it ends; null where no end was sent.
     */
    public function endsAt(): ?\DateTimeImmutable
    {
        $endsAt = $this->validated('endsAt');

        return is_string($endsAt) ? CarbonImmutable::parse($endsAt)->utc()->toDateTimeImmutable() : null;
    }
}
