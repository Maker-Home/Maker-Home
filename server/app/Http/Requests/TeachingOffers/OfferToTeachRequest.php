<?php

declare(strict_types=1);

namespace App\Http\Requests\TeachingOffers;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Http\Requests\Sessions\SessionFields;
use App\Models\Sessions\Session;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Api\InputRecords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Programs\ProgramForAudience;
use App\Support\TeachingOffers\TeachingOfferInput;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

/**
 * The input of offering to teach (docs/design.md EVT-18): a program by its id with the starts the
 * instructor can teach, or a session by its id, never both, with a note.
 */
#[Describes('The program offered for, while it needs a teacher. Sent with starts and no sessionId.', field: 'programId', checkedBeyondRules: true)]
#[Describes('The starts the instructor can teach the program, one to five, each later than now and at most a year ahead, each moment once. Sent with programId alone.', field: 'starts', checkedBeyondRules: true)]
#[Describes('The session offered for, while it is coming with no instructor. Sent with no programId and no starts.', field: 'sessionId', checkedBeyondRules: true)]
#[Describes('A note for the admins who run events.', field: 'note')]
#[Example(['programId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'starts' => ['2030-05-04T18:00:00Z', '2030-05-11T18:00:00Z'], 'note' => 'Evenings suit me best.'])]
final class OfferToTeachRequest extends ApiRequest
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
            'programId' => ['sometimes', 'string', ProgramFields::ID_PATTERN],
            'starts' => ['sometimes', 'list', 'min:1', 'max:'.TeachingOffers::MOST_STARTS],
            // Each once is asked of the moments, not of their text, where the offer is made.
            'starts.*' => ['string', SessionFields::MOMENT_FORMATS],
            'sessionId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            'note' => ['sometimes', 'string', 'min:1', 'max:'.SessionFields::NOTE_MAX],
        ];
    }

    /**
     * The checks that a program comes with its starts, and a class with none.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'sessionId' => function (Validator $validator): void {
                if ($this->has('sessionId') && ($this->has('programId') || $this->has('starts'))) {
                    $validator->errors()->add('sessionId', 'Offer to teach a program or a class, not both.');
                }
            },
            'programId' => function (Validator $validator): void {
                if (! $this->has('sessionId') && ! $this->has('programId')) {
                    $validator->errors()->add('programId', 'Choose a program, or a class.');
                }
            },
            'starts' => function (Validator $validator): void {
                if ($this->has('programId') && ! $this->has('sessionId') && ! $this->has('starts')) {
                    $validator->errors()->add('starts', 'Give the dates you can teach.');
                }
            },
        ];
    }

    /**
     * What is offered, with the program or the class it names as the step that resolves a call's ids found it.
     */
    public function offer(): TeachingOfferInput
    {
        $note = $this->validated('note');
        $note = is_string($note) ? $note : null;
        $named = InputRecords::of($this);
        if (is_string($this->validated('sessionId'))) {
            return TeachingOfferInput::forClass($named->one('sessionId', Session::class), $note);
        }
        $starts = [];
        foreach ((array) $this->validated('starts', []) as $start) {
            $starts[] = CarbonImmutable::parse((string) $start)->utc()->toDateTimeImmutable();
        }

        return TeachingOfferInput::forProgram($named->one('programId', ProgramForAudience::class)?->program, $starts, $note);
    }
}
