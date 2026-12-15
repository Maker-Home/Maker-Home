<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewPicture;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\SessionReviews\SessionReviewPictureRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * The pictures a person took at a class, added to their review of it (docs/design.md EVT-47, SEC-17): kept,
 * approved, removed and given through the stored files as an item's pictures are, under the purpose
 * {@see PURPOSE}, whose files belong to their {@see SessionReviewPicture} record. A picture's type is decided from
 * its bytes, and its width and height are read from its own header ({@see PictureMeasure}); it is never
 * decoded, so it is kept as it was sent. The kit's picture field makes a larger one smaller before it is sent.
 *
 * A review has at most {@see MOST} pictures, added one at a time while it is open, answered or not. Adding
 * takes the review's row for update, so the count that guards the limit cannot be raced. A picture removed
 * loses its file first and then its record, since a record that holds a file is never deleted. An admin's
 * approval sets the moment once; a repeat answers the first. The order is the newest first.
 *
 * A picture is not kept encrypted: it is bound for the program's public page once approved, as an item's is.
 */
final readonly class SessionReviewPictures
{
    /** The purpose of the stored files a picture is kept under. */
    public const string PURPOSE = 'sessionReviewPicture';

    /** The most pictures a review has. */
    public const int MOST = 5;

    /** The most approved pictures a program's answer carries. */
    public const int MOST_ON_PROGRAM = 24;

    /** The largest picture taken, in bytes. */
    public const int MAX_BYTES = 2_000_000;

    /** The widest picture taken, in pixels, as its header gives it: the kit's picture field's longest side. */
    public const int MAX_WIDTH = 1600;

    /** The tallest picture taken, in pixels, as its header gives it. */
    public const int MAX_HEIGHT = 1600;

    /**
     * @param  StoredFiles  $files  Keeps, gives and removes the pictures.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  SessionReviewStatus  $status  When a review closes.
     * @param  ClockInterface  $clock  The moment now.
     */
    public function __construct(
        private StoredFiles $files,
        private ConnectionResolverInterface $connections,
        private SessionReviewStatus $status,
        private ClockInterface $clock,
    ) {}

    /**
     * The purpose a picture is kept under, which the part declares once: no person's class and no encryption.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, SessionReviewPicture::class, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Webp], self::MAX_BYTES, false);
    }

    /**
     * The largest picture taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files->largestBytes(self::PURPOSE);
    }

    /**
     * Add a picture to a review while it is open, answered or not.
     *
     * @param  SessionReview  $review  The review.
     * @param  \SplFileObject  $picture  The picture, read once from its start.
     * @return array{0: SessionReviewPicture, 1: StoredFile}|FileRefused|Refusal The picture and its file; refused
     *                                                                           for its type, its size, its width
     *                                                                           and height, or as empty; a refusal
     *                                                                           with code `reviewClosed` past the
     *                                                                           review's close,
     *                                                                           `reviewPictureLimitReached`
     *                                                                           where it has five, or
     *                                                                           `unavailable` when no storage
     *                                                                           plugin can take it now; and
     *                                                                           nothing changed.
     */
    public function add(SessionReview $review, \SplFileObject $picture): array|FileRefused|Refusal
    {
        $measured = new PictureMeasure(self::MAX_BYTES, self::MAX_WIDTH, self::MAX_HEIGHT)->of($picture);
        if ($measured instanceof FileRefused) {
            return $measured;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($review, $picture, $measured): array|Refusal {
                $locked = SessionReview::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();
                if (CarbonImmutable::instance($this->clock->now()) >= $this->status->closesAt($locked)) {
                    return new Refusal(RefusalCode::ReviewClosed, 'This review has closed, so pictures can\'t be added to it any more.', 'The session review is closed.');
                }
                if (SessionReviewPicture::query()->where('session_review_id', $locked->id)->count() >= self::MOST) {
                    return new Refusal(RefusalCode::ReviewPictureLimitReached, 'A review takes five pictures at most. Remove one before adding another.', 'The session review has as many pictures as a review may have, '.self::MOST.'.');
                }
                // A picture not measured is empty or too large, which the stored files refuse below.
                [$width, $height] = $measured ?? [1, 1];
                $record = new SessionReviewPicture(['session_review_id' => $locked->id, 'width' => $width, 'height' => $height]);
                $record->save();
                $kept = $this->files->keep(self::PURPOSE, $record, $picture);
                if (! $kept instanceof StoredFile) {
                    // Undone whole, the record and its audit entries with it.
                    throw new SessionReviewPictureRefused($kept);
                }

                return [$record, $kept];
            });
        } catch (SessionReviewPictureRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Remove a picture of a review: its file, then its record.
     *
     * @param  SessionReview  $review  The review.
     * @param  SessionReviewPicture  $picture  One of its pictures.
     * @return bool Whether it was there to remove.
     */
    public function remove(SessionReview $review, SessionReviewPicture $picture): bool
    {
        return $this->connections->connection()->transaction(function () use ($review, $picture): bool {
            $stored = SessionReviewPicture::query()->whereKey($picture->id)->where('session_review_id', $review->id)->lockForUpdate()->first();
            if ($stored === null) {
                return false;
            }
            $this->files->removeAllOf(self::PURPOSE, $stored);
            $stored->delete();

            return true;
        });
    }

    /**
     * Approve a picture for the program's page: the moment is set once, and a repeat leaves it as it is.
     *
     * @param  SessionReviewPicture  $picture  The picture.
     * @return SessionReviewPicture|null The picture as it now stands; null where it was removed meanwhile.
     */
    public function approve(SessionReviewPicture $picture): ?SessionReviewPicture
    {
        return $this->connections->connection()->transaction(function () use ($picture): ?SessionReviewPicture {
            $stored = SessionReviewPicture::query()->whereKey($picture->id)->lockForUpdate()->first();
            if ($stored !== null && $stored->approved_at === null) {
                $stored->approved_at = CarbonImmutable::instance($this->clock->now());
                $stored->save();
            }

            return $stored;
        });
    }

    /**
     * The pictures of reviews, the newest first, read in one statement.
     *
     * @param  list<int>  $reviewKeys  The reviews' row keys.
     * @return array<int, list<SessionReviewPicture>> By review row key; a review with none is left out.
     */
    public function of(array $reviewKeys): array
    {
        if ($reviewKeys === []) {
            return [];
        }
        $found = [];
        foreach (SessionReviewPicture::query()->whereIn('session_review_id', $reviewKeys)->orderByDesc('created_at')->orderByDesc('id')->get()->all() as $picture) {
            $found[$picture->session_review_id][] = $picture;
        }

        return $found;
    }

    /**
     * The approved pictures of the reviews of programs' classes, for each program the newest first, at most
     * {@see MOST_ON_PROGRAM}, each with the row keys of its program and class, read in one statement however many
     * programs are asked.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<array{0: SessionReviewPicture, 1: int}>> By program row key, each picture with its session's row key; a program with none is left out.
     */
    public function approvedOfPrograms(array $programKeys): array
    {
        if ($programKeys === []) {
            return [];
        }
        $ranked = SessionReviewPicture::query()
            ->join('session_reviews', 'session_reviews.id', '=', 'session_review_pictures.session_review_id')
            ->whereIn('session_reviews.program_id', $programKeys)
            ->whereNotNull('session_review_pictures.approved_at')
            ->select(['session_review_pictures.*', 'session_reviews.program_id as review_program_id', 'session_reviews.session_id as review_session_id'])
            ->selectRaw('row_number() over (partition by session_reviews.program_id order by session_review_pictures.created_at desc, session_review_pictures.id desc) as place');
        $found = [];
        foreach (SessionReviewPicture::query()->fromSub($ranked, 'session_review_pictures')->where('place', '<=', self::MOST_ON_PROGRAM)->orderByDesc('created_at')->orderByDesc('id')->get()->all() as $picture) {
            $found[(int) $picture->getAttribute('review_program_id')][] = [$picture, (int) $picture->getAttribute('review_session_id')];
        }

        return $found;
    }

    /**
     * A picture of a review by its id, or null where the review has no such picture.
     *
     * @param  SessionReview  $review  The review.
     * @param  string  $publicId  The picture's id.
     */
    public function find(SessionReview $review, string $publicId): ?SessionReviewPicture
    {
        return SessionReviewPicture::query()->where('session_review_id', $review->id)->where('public_id', $publicId)->first();
    }

    /**
     * A picture by its id alone, or null where none has it.
     *
     * @param  string  $publicId  The picture's id.
     */
    public function findAlone(string $publicId): ?SessionReviewPicture
    {
        return SessionReviewPicture::query()->where('public_id', $publicId)->first();
    }

    /**
     * An approved picture of a review of a session of a program by its id, or null where the program has no such
     * picture approved.
     *
     * @param  int  $programKey  The program's row key.
     * @param  string  $publicId  The picture's id.
     */
    public function findApproved(int $programKey, string $publicId): ?SessionReviewPicture
    {
        return SessionReviewPicture::query()
            ->where('public_id', $publicId)
            ->whereNotNull('approved_at')
            ->whereIn('session_review_id', SessionReview::query()->select('id')->where('program_id', $programKey))
            ->first();
    }

    /**
     * A picture as an answer: the file, with the stored files' own headers.
     *
     * @param  SessionReviewPicture  $picture  The picture.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where its file is gone; `unavailable`
     *                                    when the plugin that keeps it cannot give it now.
     */
    public function download(SessionReviewPicture $picture): StoredFileDownload|Refusal
    {
        $files = $this->files->of(self::PURPOSE, $picture);
        if ($files === []) {
            return StandardRefusals::notFound();
        }

        return $this->files->download(self::PURPOSE, $picture, $files[0]->public_id, 'picture');
    }
}
