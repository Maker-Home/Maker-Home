<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionReviews;

use App\Enums\SessionReviews\SessionReviewQuestionType;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\SessionReviews\SessionReviewAnswer;
use App\Support\SessionReviews\SessionReviewSettings;
use Illuminate\Validation\Validator;

/**
 * The input of answering a session review (docs/design.md EVT-47): an answer for each question the person
 * answered, by the question's key, and whether they let the organization quote their words.
 */
#[Describes('The answers, one for each question answered, each question at most once. Every question is optional: one left out stays unanswered.', field: 'answers', checkedBeyondRules: true)]
#[Describes('The key of the question answered, one of the review\'s own.', field: 'answers.*.key')]
#[Describes('The rating of a question on a scale, 1 for Poor to 5 for Excellent. Sent for such a question alone.', field: 'answers.*.rating')]
#[Describes('The answer to a Yes or No question. Sent for such a question alone.', field: 'answers.*.yes')]
#[Describes('The person\'s words, for a question of words. Sent for such a question alone; empty, or spaces alone, leaves it unanswered.', field: 'answers.*.words')]
#[Describes('Whether the person lets the organization quote their words on its website and in its publicity. Left out, or null, where they did not say, which is not a permission.', field: 'quotable')]
#[Example(['answers' => [['key' => 'overall', 'rating' => 5], ['key' => 'recommend', 'yes' => true], ['key' => 'comments', 'words' => 'Clear and patient. I would take the next one.']], 'quotable' => true])]
final class SubmitSessionReviewRequest extends ApiRequest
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
            'answers' => ['present', 'array', 'list', 'max:'.SessionReviewSettings::MOST_QUESTIONS],
            'answers.*' => ['array:key,rating,yes,words'],
            'answers.*.key' => ['required', 'string', 'regex:'.SessionReviewSettings::KEY_PATTERN],
            'answers.*.rating' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'answers.*.yes' => ['sometimes', 'boolean:strict'],
            'answers.*.words' => ['sometimes', 'string', 'max:'.SessionReviewQuestionType::MOST_WORDS],
            'quotable' => ['sometimes', 'nullable', 'boolean:strict'],
        ];
    }

    /**
     * The check the rules cannot state: no question is answered twice.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return [
            'answers' => function (Validator $validator): void {
                $keys = [];
                foreach ($this->input('answers', []) as $index => $answer) {
                    $key = is_array($answer) ? ($answer['key'] ?? null) : null;
                    if (is_string($key) && in_array($key, $keys, true)) {
                        $validator->errors()->add("answers.{$index}.key", 'A question is answered once.');
                    }
                    $keys[] = $key;
                }
            },
        ];
    }

    /**
     * The answers, in the order sent.
     *
     * @return list<SessionReviewAnswer>
     */
    public function answers(): array
    {
        $answers = [];
        foreach ((array) $this->validated('answers') as $answer) {
            if (is_array($answer) && is_string($answer['key'] ?? null)) {
                $answers[] = new SessionReviewAnswer(
                    $answer['key'],
                    is_int($answer['rating'] ?? null) ? $answer['rating'] : null,
                    is_bool($answer['yes'] ?? null) ? $answer['yes'] : null,
                    is_string($answer['words'] ?? null) ? $answer['words'] : null,
                );
            }
        }

        return $answers;
    }

    /**
     * Whether the words may be quoted; null where the person did not say.
     */
    public function quotable(): ?bool
    {
        $value = $this->validated('quotable');

        return is_bool($value) ? $value : null;
    }
}
