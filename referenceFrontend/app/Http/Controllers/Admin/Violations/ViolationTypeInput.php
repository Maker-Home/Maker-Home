<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\RefusalCode;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * What the form of a violation type sent (docs/design.md VIO-1): its name, its description, its points, how
 * many days a violation of it counts, whether the person is told, and what usually follows, each trimmed, an
 * empty description or consequence read as none. A number that is not a whole number is refused beside its
 * field with nothing sent; every other limit is the API's to say.
 */
final readonly class ViolationTypeInput
{
    /**
     * @param  string  $name  The name typed.
     * @param  ?string  $description  The description; null for none.
     * @param  int  $points  The points.
     * @param  int  $countsForDays  How many days a violation of it counts.
     * @param  bool  $personIsTold  Whether the person is told.
     * @param  ?string  $usualConsequence  What usually follows; null for none.
     */
    private function __construct(
        public string $name,
        public ?string $description,
        public int $points,
        public int $countsForDays,
        public bool $personIsTold,
        public ?string $usualConsequence,
    ) {}

    /**
     * Read the form.
     *
     * @param  Request  $request  The form.
     * @return self|ShownRefusal A refusal that marks each number that is not a whole number.
     */
    public static function from(Request $request): self|ShownRefusal
    {
        $points = FormInput::wholeNumberOf(trim(FormInput::text($request, 'points')));
        $days = FormInput::wholeNumberOf(trim(FormInput::text($request, 'countsForDays')));
        $faults = array_filter([
            'points' => $points === null ? 'Enter a whole number of points from 1 to 100.' : null,
            'countsForDays' => $days === null ? 'Enter a whole number of days from 1 to 3650.' : null,
        ]);
        if ($points === null || $days === null) {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was saved. Points and days are whole numbers.', $faults);
        }

        return new self(
            trim(FormInput::text($request, 'name')),
            FormInput::filled($request, 'description') === null ? null : trim(FormInput::text($request, 'description')),
            $points,
            $days,
            FormInput::ticked($request, 'personIsTold'),
            FormInput::filled($request, 'usualConsequence') === null ? null : trim(FormInput::text($request, 'usualConsequence')),
        );
    }
}
