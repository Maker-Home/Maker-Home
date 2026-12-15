<?php

declare(strict_types=1);

namespace App\Support\SessionReviews;

use App\Enums\SessionReviews\SessionReviewQuestionType;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of session reviews (docs/design.md EVT-47): whether a program's classes ask their attendees for a
 * review, where the program states nothing of its own; the organization's questions, in order, each a key,
 * its words and its type; how many days a review may be answered after it is asked; and the fewest answered
 * reviews a class needs before its program's instructors read its figures and words. When the one reminder
 * goes is the second step of the notification's sequence, whose steps are a setting of their own (NTF-4).
 */
final readonly class SessionReviewSettings
{
    /** Whether a program's classes ask their attendees for a review, where the program states nothing of its own. */
    public const string ASKED = 'reviewsAsked';

    /** Whether reviews are asked until an admin changes it: yes. */
    public const bool DEFAULT_ASKED = true;

    /** The questions: a list of objects of `key`, `text` and `type`. */
    public const string QUESTIONS = 'reviewQuestions';

    /** How many days a review may be answered after it is asked: the link's life. */
    public const string OPEN_DAYS = 'reviewOpenDays';

    /** The fewest answered reviews a class needs before its instructors read its figures and words. */
    public const string INSTRUCTOR_MINIMUM = 'reviewInstructorMinimum';

    /** The default days a review stays open, two weeks. */
    public const int DEFAULT_OPEN_DAYS = 14;

    /** The fewest days a review stays open. */
    public const int FEWEST_OPEN_DAYS = 1;

    /** The most days a review stays open, which is the longest its link lives. */
    public const int MOST_OPEN_DAYS = 90;

    /** The default fewest reviews before an instructor reads a class's. */
    public const int DEFAULT_INSTRUCTOR_MINIMUM = 3;

    /** The most questions the organization asks. */
    public const int MOST_QUESTIONS = 10;

    /** The longest a question's words are. */
    public const int LONGEST_TEXT = 200;

    /** A question's key: lowerCamelCase, as a column of the reports names it. */
    public const string KEY_PATTERN = '/^[a-z][A-Za-z0-9]{0,29}$/';

    /** The questions asked until an admin changes them. */
    public const array DEFAULT_QUESTIONS = [
        ['key' => 'overall', 'text' => 'Overall, how was the class?', 'type' => 'scale'],
        ['key' => 'recommend', 'text' => 'Would you recommend this class to a friend?', 'type' => 'yesNo'],
        ['key' => 'instructor', 'text' => 'How was the instructor?', 'type' => 'scale'],
        ['key' => 'pace', 'text' => 'Was the pace right for you?', 'type' => 'yesNo'],
        ['key' => 'value', 'text' => 'Was the class worth the price?', 'type' => 'scale'],
        ['key' => 'space', 'text' => 'How were the space and the tools?', 'type' => 'scale'],
        ['key' => 'comments', 'text' => 'What would you change, or what stood out?', 'type' => 'text'],
    ];

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::ASKED, SettingType::Boolean, self::DEFAULT_ASKED),
            new SettingDeclaration(self::QUESTIONS, SettingType::Structured, self::DEFAULT_QUESTIONS),
            new SettingDeclaration(self::OPEN_DAYS, SettingType::Integer, self::DEFAULT_OPEN_DAYS),
            new SettingDeclaration(self::INSTRUCTOR_MINIMUM, SettingType::Integer, self::DEFAULT_INSTRUCTOR_MINIMUM),
        ];
    }

    /**
     * What is wrong with a value of the questions; null when nothing is. They are a list of one to
     * {@see MOST_QUESTIONS} objects of `key`, `text` and `type` and nothing else: each key lowerCamelCase and
     * used once, each text from 1 to {@see LONGEST_TEXT} characters, each type one of the catalogue's.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    public static function questionsProblem(string|int|bool|array $value): ?string
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > self::MOST_QUESTIONS) {
            return 'The questions are a list of 1 to '.self::MOST_QUESTIONS.' questions.';
        }
        $keys = [];
        foreach ($value as $number => $question) {
            $fields = is_array($question) ? array_keys($question) : [];
            sort($fields);
            if (! is_array($question) || $fields !== ['key', 'text', 'type']) {
                return "Question {$number} is an object of key, text and type, and nothing else.";
            }
            if (! is_string($question['key']) || preg_match(self::KEY_PATTERN, $question['key']) !== 1) {
                return "Question {$number}'s key starts with a small letter and holds letters and digits alone, 30 at most.";
            }
            if (in_array($question['key'], $keys, true)) {
                return "Question {$number}'s key is used by another question.";
            }
            $keys[] = $question['key'];
            if (! is_string($question['text']) || trim($question['text']) === '' || mb_strlen($question['text']) > self::LONGEST_TEXT) {
                return "Question {$number}'s text is from 1 to ".self::LONGEST_TEXT.' characters.';
            }
            if (! is_string($question['type']) || SessionReviewQuestionType::tryFrom($question['type']) === null) {
                return "Question {$number}'s type is scale, yesNo or text.";
            }
        }

        return null;
    }

    /**
     * The questions a stored value holds, as {@see questionsProblem()} holds it.
     *
     * @param  array<array-key, mixed>  $value  The stored value.
     * @return list<array{key: string, text: string, type: SessionReviewQuestionType}>
     */
    public static function questions(array $value): array
    {
        $questions = [];
        foreach ($value as $question) {
            if (is_array($question) && is_string($question['key'] ?? null) && is_string($question['text'] ?? null) && is_string($question['type'] ?? null)) {
                $type = SessionReviewQuestionType::tryFrom($question['type']);
                if ($type !== null) {
                    $questions[] = ['key' => $question['key'], 'text' => $question['text'], 'type' => $type];
                }
            }
        }

        return $questions;
    }
}
