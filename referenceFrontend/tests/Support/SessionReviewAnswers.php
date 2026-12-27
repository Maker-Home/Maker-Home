<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * Session reviews as the API answers them (EVT-47), for the tests of the pages that draw them:
 * a review with its questions, a question, the review a registration names, and a program's summary.
 */
final class SessionReviewAnswers
{
    /** The review most tests read. */
    public const string REVIEW = 'ReviewRe';

    /** The review's version tag. */
    public const string TAG = '"r1d2f3a4b5c6d7e8f90a1b2c3d4e5f6a7"';

    /** The version tag of every picture these answers give. */
    public const string PICTURE_TAG = '"rb4c5d6e7f8091021324354657687980a"';

    /** When its class started. */
    public const string CLASS_STARTS = '2030-01-10T23:00:00Z';

    /**
     * A review as readSessionReview answers it: by default an open one of the class "Laser basics", with
     * three questions, one of each type, none answered.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    public static function review(array $fields = []): array
    {
        return [
            'id' => self::REVIEW, 'etag' => self::TAG,
            'person' => A::personSummary('reviewer', 'Sample Reviewer'),
            'session' => ['id' => A::id('reviewedClass'), 'etag' => '"r2b3c4d5e6f708192a3b4c5d6e7f80910"', 'title' => 'Laser basics', 'startsAt' => self::CLASS_STARTS],
            'program' => ['id' => A::id('laserProgram'), 'etag' => '"r3c4d5e6f708192a3b4c5d6e7f8091021"', 'name' => 'Laser basics'],
            'state' => 'open', 'askedAt' => A::MOMENT, 'closesAt' => '2030-01-29T09:30:00Z', 'answeredAt' => null,
            'questions' => [self::question('overall', 'Overall, how was the class?', 'scale'), self::question('recommend', 'Would you recommend this class to a friend?', 'yesNo'), self::question('comments', 'What would you change, or what stood out?', 'text')],
            'quotable' => null, 'quoteAnsweredAt' => null, 'pictures' => [],
            ...$fields,
        ];
    }

    /**
     * A picture of the review as its answer gives it: at the URL of its own read, which names no review.
     *
     * @param  string  $name  The word its id is made from.
     * @param  ?string  $approvedAt  When an admin approved it; null for not approved.
     * @return array<string, mixed>
     */
    public static function picture(string $name, ?string $approvedAt = null): array
    {
        $id = A::id($name);

        return ['id' => $id, 'etag' => self::PICTURE_TAG, 'url' => 'https://server.example.org/api/v1/sessionReviewPictures/'.$id, 'width' => 1600, 'height' => 1200, 'approvedAt' => $approvedAt];
    }

    /**
     * The same review once answered: a rating of 4, Yes, words, and leave to quote.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    public static function answered(array $fields = []): array
    {
        return self::review([
            'state' => 'answered', 'answeredAt' => '2030-01-16T12:00:00Z', 'quotable' => true, 'quoteAnsweredAt' => '2030-01-16T12:00:00Z',
            'questions' => [self::question('overall', 'Overall, how was the class?', 'scale', ['rating' => 4]), self::question('recommend', 'Would you recommend this class to a friend?', 'yesNo', ['yes' => true]), self::question('comments', 'What would you change, or what stood out?', 'text', ['words' => 'More time on the cutter.'])],
            ...$fields,
        ]);
    }

    /**
     * One question as it was asked, with its answer.
     *
     * @param  string  $key  Its key.
     * @param  string  $text  Its words.
     * @param  string  $type  Its type.
     * @param  array<string, mixed>  $answer  Its answer.
     * @return array<string, mixed>
     */
    public static function question(string $key, string $text, string $type, array $answer = []): array
    {
        return ['key' => $key, 'etag' => '"r4d5e6f708192a3b4c5d6e7f809102132"', 'text' => $text, 'type' => $type, 'rating' => null, 'yes' => null, 'words' => null, ...$answer];
    }

    /**
     * The review a registration names.
     *
     * @param  string  $state  Where it stands.
     * @param  ?bool  $quotable  Whether its words may be quoted.
     * @return array<string, mixed>
     */
    public static function onRegistration(string $state = 'open', ?bool $quotable = null): array
    {
        return ['id' => self::REVIEW, 'etag' => self::TAG, 'state' => $state, 'closesAt' => '2030-01-29T09:30:00Z', 'quotable' => $quotable];
    }

    /**
     * A program's summary of its reviews: two sessions, the newer under the minimum of 3, the older shown.
     *
     * @return array<string, mixed>
     */
    public static function summary(): array
    {
        $figures = [
            ['key' => 'overall', 'etag' => '"r5e6f708192a3b4c5d6e7f80910213243"', 'text' => 'Overall, how was the class?', 'type' => 'scale', 'answered' => 4, 'mean' => 4.3, 'yesPercent' => null],
            ['key' => 'recommend', 'etag' => '"r6f708192a3b4c5d6e7f8091021324354"', 'text' => 'Would you recommend this class to a friend?', 'type' => 'yesNo', 'answered' => 4, 'mean' => null, 'yesPercent' => 75],
        ];

        return IncludedPages::fold([
            'etag' => '"r708192a3b4c5d6e7f809102132435465"',
            'program' => ['id' => A::id('laserProgram'), 'etag' => '"r3c4d5e6f708192a3b4c5d6e7f8091021"', 'name' => 'Laser basics'],
            'minimum' => 3, 'answered' => 6, 'figures' => $figures,
            'sessions' => [
                ['etag' => '"r88fce2f43944a3a5cdae1448657c32c1"', 'session' => ['id' => A::id('olderClass'), 'etag' => '"r8192a3b4c5d6e7f80910213243546576"', 'title' => 'Laser basics', 'startsAt' => '2029-11-10T23:00:00Z'], 'asked' => 6, 'answered' => 4, 'shown' => true,
                    'figures' => $figures, 'comments' => [['key' => 'comments', 'etag' => '"r92a3b4c5d6e7f8091021324354657687"', 'text' => 'What would you change, or what stood out?', 'words' => ['More time on the cutter.', 'Great class.']]], 'pictures' => []],
                ['etag' => '"ra3ce06fd01b4f4d432d1e93c46507623"', 'session' => ['id' => A::id('newerClass'), 'etag' => '"ra3b4c5d6e7f809102132435465768798"', 'title' => 'Laser basics', 'startsAt' => '2030-01-10T23:00:00Z'], 'asked' => 5, 'answered' => 2, 'shown' => false,
                    'figures' => [], 'comments' => [], 'pictures' => [self::picture('waitingPicture'), self::picture('shownPicture', '2030-01-20T12:00:00Z')]],
            ],
        ], ['sessions']);
    }
}
