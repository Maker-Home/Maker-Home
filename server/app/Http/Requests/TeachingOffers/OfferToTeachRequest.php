<?php

declare(strict_types=1);

namespace App\Http\Requests\TeachingOffers;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\CourseFields;
use App\Http\Requests\Events\EventFields;
use App\Models\Events\Event;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Api\InputRecords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Courses\CourseForAudience;
use App\Support\TeachingOffers\TeachingOfferInput;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

/**
 * The input of offering to teach (docs/design.md EVT-18): a course by its id with the starts the
 * instructor can teach, or a class by its id, never both, with a note.
 */
#[Describes('The course offered for, while it needs a teacher. Sent with starts and no eventId.', field: 'courseId', checkedBeyondRules: true)]
#[Describes('The starts the instructor can teach the course, one to five, each later than now and at most a year ahead, each moment once. Sent with courseId alone.', field: 'starts', checkedBeyondRules: true)]
#[Describes('The class offered for, while it is coming with no instructor. Sent with no courseId and no starts.', field: 'eventId', checkedBeyondRules: true)]
#[Describes('A note for the admins who run events.', field: 'note')]
#[Example(['courseId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'starts' => ['2030-05-04T18:00:00Z', '2030-05-11T18:00:00Z'], 'note' => 'Evenings suit me best.'])]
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
            'courseId' => ['sometimes', 'string', CourseFields::ID_PATTERN],
            'starts' => ['sometimes', 'list', 'min:1', 'max:'.TeachingOffers::MOST_STARTS],
            // Each once is asked of the moments, not of their text, where the offer is made.
            'starts.*' => ['string', EventFields::MOMENT_FORMATS],
            'eventId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'note' => ['sometimes', 'string', 'min:1', 'max:'.EventFields::NOTE_MAX],
        ];
    }

    /**
     * The checks that a course comes with its starts, and a class with none.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'eventId' => function (Validator $validator): void {
                if ($this->has('eventId') && ($this->has('courseId') || $this->has('starts'))) {
                    $validator->errors()->add('eventId', 'Offer to teach a course or a class, not both.');
                }
            },
            'courseId' => function (Validator $validator): void {
                if (! $this->has('eventId') && ! $this->has('courseId')) {
                    $validator->errors()->add('courseId', 'Choose a course, or a class.');
                }
            },
            'starts' => function (Validator $validator): void {
                if ($this->has('courseId') && ! $this->has('eventId') && ! $this->has('starts')) {
                    $validator->errors()->add('starts', 'Give the dates you can teach.');
                }
            },
        ];
    }

    /**
     * What is offered, with the course or the class it names as the step that resolves a call's ids found it.
     */
    public function offer(): TeachingOfferInput
    {
        $note = $this->validated('note');
        $note = is_string($note) ? $note : null;
        $named = InputRecords::of($this);
        if (is_string($this->validated('eventId'))) {
            return TeachingOfferInput::forClass($named->one('eventId', Event::class), $note);
        }
        $starts = [];
        foreach ((array) $this->validated('starts', []) as $start) {
            $starts[] = CarbonImmutable::parse((string) $start)->utc()->toDateTimeImmutable();
        }

        return TeachingOfferInput::forCourse($named->one('courseId', CourseForAudience::class)?->course, $starts, $note);
    }
}
