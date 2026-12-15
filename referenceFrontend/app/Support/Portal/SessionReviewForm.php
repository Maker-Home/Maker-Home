<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Omitted;
use App\ApiClient\SessionReview;
use App\ApiClient\SessionReviewQuestion;
use App\ApiClient\SessionReviewQuestionType;
use App\ApiClient\SessionReviewState;
use App\ApiClient\SubmitSessionReviewRequest;
use App\ApiClient\SubmitSessionReviewRequestAnswers;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * A session review as its form draws and sends it (docs/design.md EVT-47), the one form the page a review's
 * link opens and the person's page of it in the portal share: the words under the title, each question by
 * its type (a scale of five labeled choices, Yes or No, or words up to {@see TEXT_MAX} characters), the
 * fixed question whether the words may be quoted, and what is said once it is sent. The form names each
 * answer by its question's key, and carries each question's type beside it, so the press sends only the
 * questions answered, each as its type takes it, without reading the review again; the server still
 * checks every answer.
 */
final class SessionReviewForm
{
    /** The form's name, as its refusal names it. */
    public const string FORM = 'sessionReview';

    /** The field of the answers, each `answers[<key>]`. */
    public const string ANSWERS = 'answers';

    /** The field of each question's type, `questions[<key>]`, as the form was drawn. */
    public const string QUESTIONS = 'questions';

    /** The field of the fixed question whether the words may be quoted, `yes` or `no`. */
    public const string QUOTABLE = 'quotable';

    /** The longest words the server takes for a question of words. */
    public const int TEXT_MAX = 2000;

    /** The fixed question after the organization's. */
    public const string QUOTE_QUESTION = 'May we quote your comments on our website and in our publicity?';

    /** What the page says once the review is sent. */
    public const string SENT_WORDS = 'Thank you. Your review was sent.';

    /** The one button. */
    public const string SEND = 'Send review';

    /** Each point of a scale, by its rating. */
    public const array SCALE = ['1' => 'Poor', '2' => 'Fair', '3' => 'Good', '4' => 'Very good', '5' => 'Excellent'];

    /** The two choices of a question of Yes or No, and of the fixed question. */
    public const array YES_NO = ['yes' => 'Yes', 'no' => 'No'];

    /** What a question left unanswered reads, read back. */
    public const string NOT_ANSWERED = 'Not answered';

    /** How a day is shown: the class's, and the day a review closes. */
    private const string DAY_SHOWN = 'l, F j';

    /** A question's key, as the server takes one. */
    private const string KEY_PATTERN = '/^[a-z][A-Za-z0-9]{0,29}$/';

    /** A field of the answers sent, as the server names it in a refusal: `answers.<place>` and what follows. */
    private const string SENT_FIELD = '/^answers\.(\d+)(?:\.|$)/';

    /**
     * The page's title: the class.
     *
     * @param  SessionReview  $review  The review.
     */
    public static function title(SessionReview $review): string
    {
        return 'Review: '.$review->session->title;
    }

    /**
     * What the page says under its title: that the review is confidential, and who reads the names, the
     * organization's staff called by its own name, which the code never holds.
     *
     * @param  string  $organization  What the organization calls itself.
     */
    public static function confidential(string $organization): string
    {
        return 'Your review is confidential. Your instructor sees your answers without your name, unless you sign your comment yourself. '.$organization.' staff can see who wrote each review so they can follow up.';
    }

    /**
     * A moment's day, in the organization's time zone, as the page shows it: "Friday, December 4".
     *
     * @param  ?\DateTimeImmutable  $moment  The moment.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?string Null for no moment.
     */
    public static function day(?\DateTimeImmutable $moment, \DateTimeZone $zone): ?string
    {
        return $moment?->setTimezone($zone)->format(self::DAY_SHOWN);
    }

    /**
     * Whether the review may still be answered.
     *
     * @param  SessionReview  $review  The review.
     */
    public static function open(SessionReview $review): bool
    {
        return $review->state === SessionReviewState::Open;
    }

    /**
     * What a review that may not be answered says of itself: that it was sent, or that it closed.
     *
     * @param  SessionReview  $review  The review.
     * @param  string  $day  The day it closed, as the page shows a day.
     */
    public static function endedWords(SessionReview $review, string $day): string
    {
        return $review->state === SessionReviewState::Answered ? self::SENT_WORDS : 'This review closed on '.$day.', so it can\'t be sent any more.';
    }

    /**
     * The answers to send, as the form sent them: each question answered, in the order the form drew them,
     * and the fixed question where it was answered; a question left unanswered, or answered with what its
     * type does not take, is left out, since every question is optional.
     *
     * @param  Request  $request  The form.
     * @return array{body: SubmitSessionReviewRequest, keys: list<string>} The request, and the key of each answer by its place in it.
     */
    public static function toSubmit(Request $request): array
    {
        $answers = FormInput::group($request, self::ANSWERS);
        $sent = [];
        $keys = [];
        foreach (FormInput::group($request, self::QUESTIONS) as $key => $type) {
            $value = $answers[$key] ?? null;
            if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1 || ! is_string($value) || ! is_string($type)) {
                continue;
            }
            $answer = match (SessionReviewQuestionType::tryFrom($type)) {
                SessionReviewQuestionType::Scale => isset(self::SCALE[$value]) ? new SubmitSessionReviewRequestAnswers($key, rating: (int) $value) : null,
                SessionReviewQuestionType::YesNo => isset(self::YES_NO[$value]) ? new SubmitSessionReviewRequestAnswers($key, yes: $value === 'yes') : null,
                SessionReviewQuestionType::Text => trim($value) !== '' ? new SubmitSessionReviewRequestAnswers($key, words: str_replace("\r\n", "\n", $value)) : null,
                null => null,
            };
            if ($answer !== null) {
                $sent[] = $answer;
                $keys[] = $key;
            }
        }
        $quotable = FormInput::text($request, self::QUOTABLE);

        return [
            'body' => new SubmitSessionReviewRequest($sent, isset(self::YES_NO[$quotable]) ? $quotable === 'yes' : Omitted::Field),
            'keys' => $keys,
        ];
    }

    /**
     * The refusal with each field of the answers sent named as the form names it, by its question's key
     * (`answers.<key>`), so it stands beside that question.
     *
     * @param  ShownRefusal  $refusal  The refusal as the person reads it.
     * @param  list<string>  $keys  The key of each answer, by its place in what was sent.
     */
    public static function atQuestions(ShownRefusal $refusal, array $keys): ShownRefusal
    {
        $fields = [];
        foreach ($refusal->fields as $field => $words) {
            $place = preg_match(self::SENT_FIELD, $field, $found) === 1 ? (int) $found[1] : null;
            $fields[$place !== null && isset($keys[$place]) ? self::ANSWERS.'.'.$keys[$place] : $field] = $words;
        }

        return new ShownRefusal($refusal->code, $refusal->message, $fields, $refusal->permission);
    }

    /**
     * A question's answer, read back.
     *
     * @param  SessionReviewQuestion  $question  The question with its answer.
     */
    public static function answerWords(SessionReviewQuestion $question): string
    {
        return match (true) {
            $question->rating !== null => self::SCALE[(string) $question->rating] ?? (string) $question->rating,
            $question->yes !== null => $question->yes ? 'Yes' : 'No',
            $question->words !== null && $question->words !== '' => $question->words,
            default => self::NOT_ANSWERED,
        };
    }

    /**
     * The fixed question's answer, read back: left unanswered, it is No.
     *
     * @param  ?bool  $quotable  Whether the words may be quoted.
     */
    public static function quotableWords(?bool $quotable): string
    {
        return $quotable === true ? 'Yes' : 'No';
    }

    /**
     * A question's type, as the form carries it.
     *
     * @param  SessionReviewQuestion  $question  The question.
     */
    public static function typeOf(SessionReviewQuestion $question): string
    {
        return $question->type instanceof SessionReviewQuestionType ? $question->type->value : $question->type;
    }
}
