<?php

declare(strict_types=1);

namespace Tests\Feature\SessionReviews;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Requests\SessionReviews\AddSessionReviewPictureRequest;
use App\Models\Files\StoredFile;
use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewPicture;
use App\Services\SessionReviews\SessionReviewPictures;
use App\Support\SessionReviews\SessionReviewSettings;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Files\LocalStorageInTest;

/**
 * The pictures of a session review through the operations (docs/design.md EVT-47, POR-8, SEC-17): added by the
 * review's person or its link while it is open, five at most, each measured from its header and kept as it was
 * sent; removed by the person or an admin; approved by an admin for the program's page, where anyone reads the
 * approved ones and nothing else; seen by the program's instructors with each class, apart from the words.
 */
final class SessionReviewPicturesTest extends SessionReviewsTestCase
{
    use LocalStorageInTest;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
    }

    /**
     * Call an operation with a body that is not JSON, forgetting the form request it bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  string  $body  The body as it is sent.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperationWithBody(string $method, string $uri, string $body, string $contentType, array $headers = []): TestResponse
    {
        $response = parent::callOperationWithBody($method, $uri, $body, $contentType, $headers);
        $this->app->forgetInstance(AddSessionReviewPictureRequest::class);

        return $response;
    }

    public function test_a_picture_is_added_by_its_bytes_listed_on_the_review_and_read_back_byte_for_byte(): void
    {
        [$review, $person] = $this->aReview();
        $sent = self::png(40, 30).random_bytes(200);

        $added = $this->add($review, $person, $sent, 'image/gif')->assertStatus(201);
        $this->add($review, $person, self::jpeg(1600, 1200))->assertStatus(201);

        $url = rtrim((string) config('app.url'), '/').'/api/v1/sessionReviewPictures/'.$added->json('id');
        $this->assertSame(['id', 'etag', 'url', 'width', 'height', 'approvedAt'], array_keys((array) $added->json()));
        $this->assertSame([$url, 40, 30, null], [$added->json('url'), $added->json('width'), $added->json('height'), $added->json('approvedAt')], 'Its address names no review.');
        $read = $this->read($review, $person)->assertStatus(200);
        $this->assertSame([1600, 40], array_column((array) $read->json('pictures'), 'width'), 'The newest first.');
        $file = $this->callOperation('GET', $url, headers: $person)->assertStatus(200);
        $this->assertSame($sent, $file->streamedContent());
        $this->assertSame('image/png', $file->headers->get('Content-Type'));
        $this->assertSame(1, $this->stored(StoredFile::class)->where('purpose', SessionReviewPictures::PURPOSE)->where('owner_id', $this->pictureOf($added)->id)->whereNull('encrypted_key')->count(), 'Bound for the public page, it is not kept encrypted.');
    }

    public function test_a_sixth_picture_is_refused_and_keeps_nothing(): void
    {
        [$review, $person] = $this->aReview();
        for ($picture = 0; $picture < SessionReviewPictures::MOST; $picture++) {
            $this->add($review, $person, self::png(2, 2).random_bytes(30))->assertStatus(201);
        }

        $this->add($review, $person, self::png(2, 2))->assertStatus(422)->assertJsonPath('error.code', 'reviewPictureLimitReached')->assertJsonPath('error.message', 'A review takes five pictures at most. Remove one before adding another.');

        $this->assertSame(SessionReviewPictures::MOST, $this->stored(SessionReviewPicture::class)->where('session_review_id', $review->id)->count());
    }

    public function test_a_file_that_is_no_picture_one_too_large_and_one_over_1600_pixels_are_refused(): void
    {
        [$review, $person] = $this->aReview();
        $head = self::png(2, 2);

        $this->add($review, $person, '%PDF-1.7 not a picture')->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->add($review, $person, $head.str_repeat("\xA5", SessionReviewPictures::MAX_BYTES - strlen($head) + 1))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->add($review, $person, self::jpeg(SessionReviewPictures::MAX_WIDTH + 1, 900))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->add($review, $person, self::png(900, SessionReviewPictures::MAX_HEIGHT + 1))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');

        $this->assertSame(0, $this->stored(SessionReviewPicture::class)->where('session_review_id', $review->id)->count());
    }

    public function test_a_closed_review_takes_no_picture_and_one_answered_takes_one_from_its_person(): void
    {
        [$review, $person] = $this->aReview();
        $this->submitReview($review, $person)->assertStatus(200);

        $this->add($review, $person, self::png(3, 3))->assertStatus(201);
        $this->travel(SessionReviewSettings::DEFAULT_OPEN_DAYS)->days();
        $this->add($review, $person, self::png(3, 3))->assertStatus(422)->assertJsonPath('error.code', 'reviewClosed');

        $this->assertSame(1, $this->stored(SessionReviewPicture::class)->where('session_review_id', $review->id)->count());
    }

    public function test_the_link_adds_and_removes_before_the_review_is_sent_and_not_after(): void
    {
        [$review] = $this->aReview();
        $token = $this->exchanged($this->issued($review));

        $kept = $this->add($review, $token, self::png(4, 4))->assertStatus(201);
        $gone = $this->add($review, $token, self::png(5, 5))->assertStatus(201);
        $this->callOperation('DELETE', $this->picturePath($review, (string) $gone->json('id')), headers: $token)->assertStatus(204);
        $this->callOperation('GET', (string) $kept->json('url'), headers: $token)->assertStatus(200);
        $this->submitReview($review, $token)->assertStatus(200);

        $this->add($review, $token, self::png(6, 6))->assertStatus(401);
        $this->callOperation('DELETE', $this->picturePath($review, (string) $kept->json('id')), headers: $token)->assertStatus(401);
        $this->assertSame([(string) $kept->json('id')], $this->stored(SessionReviewPicture::class)->where('session_review_id', $review->id)->pluck('public_id')->all());
    }

    public function test_the_person_removes_their_own_an_admin_removes_any_and_nobody_else_removes_one(): void
    {
        [$review, $person] = $this->aReview();
        $own = (string) $this->add($review, $person, self::png(3, 3))->assertStatus(201)->json('id');
        $other = (string) $this->add($review, $person, self::png(4, 4))->assertStatus(201)->json('id');
        $stranger = $this->signedIn(person: $this->member(null))[1];

        $this->callOperation('DELETE', $this->picturePath($review, $own), headers: $stranger)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', $this->picturePath($review, $own), headers: $person)->assertStatus(204);
        $this->callOperation('DELETE', $this->picturePath($review, $other), headers: $this->signedIn([Permission::EventsSessionReviewPictureDelete])[1])->assertStatus(204);

        $this->assertSame(0, $this->stored(SessionReviewPicture::class)->where('session_review_id', $review->id)->count());
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', SessionReviewPictures::PURPOSE)->whereIn('owner_id', [$this->stored(SessionReviewPicture::class)->where('public_id', $own)->value('id') ?? 0])->count(), 'Its file is gone.');
    }

    public function test_an_admin_approves_a_picture_once_and_a_person_without_the_permission_is_refused(): void
    {
        [$review, $person] = $this->aReview();
        $id = (string) $this->add($review, $person, self::png(3, 3))->assertStatus(201)->json('id');
        $admin = $this->signedIn([Permission::EventsSessionReviewView, Permission::EventsSessionReviewPictureView, Permission::EventsSessionReviewPictureApprove, Permission::MembersPersonView])[1];

        $this->approve($review, $id, $person)->assertStatus(403)->assertJsonPath('error.permission', 'events.sessionReviewPicture.approve');
        $approved = $this->approve($review, $id, $admin)->assertStatus(200);
        $first = $approved->json('approvedAt');
        $this->travel(1)->hours();
        $again = $this->approve($review, $id, $admin)->assertStatus(200);

        $this->assertNotNull($first);
        $this->assertSame(['id', 'etag', 'url', 'width', 'height', 'approvedAt'], array_keys((array) $approved->json()), 'It answers the picture, and nothing of the review.');
        $this->assertSame($first, $again->json('approvedAt'), 'A repeat answers the first approval.');
        $this->assertSame($first, $this->read($review, $person)->json('pictures.0.approvedAt'), 'Its person sees it approved.');
    }

    public function test_the_program_answers_its_approved_pictures_newest_first_at_most_24_and_anyone_reads_those_alone(): void
    {
        $session = $this->reviewedClass();
        ['came' => $came] = $this->handedIn($session, 5);
        $this->deliver($session);
        $admin = $this->signedIn([Permission::EventsSessionReviewView, Permission::EventsSessionReviewPictureView, Permission::EventsSessionReviewPictureApprove, Permission::MembersPersonView])[1];
        $ids = [];
        foreach ($came as $registration) {
            $review = $this->reviewOf($registration);
            for ($picture = 0; $picture < SessionReviewPictures::MOST; $picture++) {
                $this->travel(1)->minutes();
                $id = (string) $this->add($review, $this->asPersonOf($registration), self::png(2 + count($ids), 2))->assertStatus(201)->json('id');
                $this->approve($review, $id, $admin)->assertStatus(200);
                $ids[] = $id;
            }
        }
        $this->callOperation('DELETE', $this->picturePath($this->reviewOf($came[0]), $ids[0]), headers: $this->asPersonOf($came[0]))->assertStatus(204);
        $waiting = (string) $this->add($this->reviewOf($came[0]), $this->asPersonOf($came[0]), self::png(9, 9))->assertStatus(201)->json('id');
        $program = '/api/v1/programs/'.$this->programOf($session)->public_id;

        // The class is for members, so a member reads the program whole; a visitor reads its pictures all the same.
        $read = $this->callOperation('GET', $program, headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(200);

        $shown = array_column((array) $read->json('sessionReviewPictures'), 'id');
        $this->assertSame(array_slice(array_reverse(array_slice($ids, 1)), 0, SessionReviewPictures::MOST_ON_PROGRAM), $shown, 'The approved, newest first, 24 at most; neither one removed nor one waiting.');
        $this->assertSame($session->public_id, $read->json('sessionReviewPictures.0.session.id'));
        $this->assertSame(rtrim((string) config('app.url'), '/').$program.'/sessionReviewPictures/'.$shown[0], $read->json('sessionReviewPictures.0.url'));
        $this->callOperation('GET', (string) $read->json('sessionReviewPictures.0.url'))->assertStatus(200);
        $this->callOperation('GET', $program.'/sessionReviewPictures/'.$waiting)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', $program.'/sessionReviewPictures/'.$this->unknownId()->value)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/programs/'.$this->programOf($this->aClass(4))->public_id.'/sessionReviewPictures/'.$shown[0])->assertStatus(404);
        // The run's other tests leave programs too, so the list is followed page by page to this one's row.
        $viewer = $this->signedIn([Permission::EventsProgramView])[1];
        $row = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/programs?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $viewer)->assertStatus(200);
            $row = array_values(array_filter((array) $page->json('items'), fn (array $one): bool => $one['id'] === $this->programOf($session)->public_id));
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($row === [] && $cursor !== null);
        $this->assertCount(1, $row);
        $this->assertSame($read->json('sessionReviewPictures'), $row[0]['sessionReviewPictures'], 'A row of the list carries them too.');
    }

    public function test_the_programs_instructor_reads_each_classs_pictures_apart_from_the_words_and_another_member_does_not(): void
    {
        $session = $this->reviewedClass();
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        ['came' => [$registration]] = $this->handedIn($session, 1);
        $this->deliver($session);
        $review = $this->reviewOf($registration);
        $this->submitReview($review, $this->asPersonOf($registration), null, [['key' => 'comments', 'words' => 'Bring snacks.']])->assertStatus(200);
        $added = $this->add($review, $this->asPersonOf($registration), self::png(7, 5))->assertStatus(201);
        $teacher = $this->signedIn(person: $instructor)[1];

        $summary = $this->callOperation('GET', '/api/v1/programs/'.$this->programOf($session)->public_id.'/sessionReviewSummary', headers: $teacher)->assertStatus(200);

        $this->assertSame([[$added->json('id'), $added->json('url'), null]], array_map(static fn (array $one): array => [$one['id'], $one['url'], $one['approvedAt']], (array) $summary->json('sessions.0.pictures')), 'The picture is given under its class whatever the count of answers.');
        $this->assertSame([], $summary->json('sessions.0.comments'), 'The class under the fewest gives no words.');
        $this->assertStringNotContainsString($review->public_id, (string) $summary->getContent(), 'A picture tells nothing of which review it came with.');
        $this->callOperation('GET', (string) $added->json('url'), headers: $teacher)->assertStatus(200);
        $this->read($review, $teacher)->assertStatus(403);
        $this->callOperation('GET', (string) $added->json('url'), headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', (string) $added->json('url'))->assertStatus(401);
    }

    public function test_the_list_keeps_the_reviews_with_a_picture_waiting_or_approved(): void
    {
        $session = $this->reviewedClass();
        ['came' => [$waits, $shown, $none]] = $this->handedIn($session, 3);
        $this->deliver($session);
        $admin = $this->signedIn([Permission::EventsSessionReviewView, Permission::EventsSessionReviewPictureView, Permission::EventsSessionReviewPictureApprove, Permission::MembersPersonView])[1];
        $this->add($this->reviewOf($waits), $this->asPersonOf($waits), self::png(3, 3))->assertStatus(201);
        $approved = (string) $this->add($this->reviewOf($shown), $this->asPersonOf($shown), self::png(3, 3))->assertStatus(201)->json('id');
        $this->approve($this->reviewOf($shown), $approved, $admin)->assertStatus(200);
        $path = '/api/v1/sessionReviews?sessionId='.$session->public_id;

        $this->assertSame([$this->reviewOf($waits)->public_id], array_column((array) $this->callOperation('GET', $path.'&pictures=waiting', headers: $admin)->assertStatus(200)->json('items'), 'id'));
        $this->assertSame([$this->reviewOf($shown)->public_id], array_column((array) $this->callOperation('GET', $path.'&pictures=approved', headers: $admin)->assertStatus(200)->json('items'), 'id'));
        $rows = (array) $this->callOperation('GET', $path, headers: $admin)->assertStatus(200)->json('items');
        $counts = array_combine(array_column($rows, 'id'), array_map(static fn (array $row): int => count($row['pictures']), $rows));
        $this->assertArrayNotHasKey('pictures', (array) $this->callOperation('GET', $path, headers: $this->reviewsAdmin())->json('items.0'), 'A reader of reviews without the pictures\' permission is given none.');
        $this->assertSame([1, 1, 0], [$counts[$this->reviewOf($waits)->public_id], $counts[$this->reviewOf($shown)->public_id], $counts[$this->reviewOf($none)->public_id]], 'Each row carries its pictures.');
    }

    /**
     * A review asked of one person checked in at a class, with the headers of that person signed in.
     *
     * @return array{0: SessionReview, 1: array<string, string>}
     */
    private function aReview(): array
    {
        $session = $this->reviewedClass();
        ['came' => [$registration]] = $this->handedIn($session, 1);
        $this->deliver($session);

        return [$this->reviewOf($registration), $this->asPersonOf($registration)];
    }

    /**
     * Add a picture to a review, under a key of its own.
     *
     * @param  SessionReview  $review  The review.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $picture  The picture's bytes.
     * @param  string  $contentType  What it is said to be.
     * @return TestResponse<Response>
     */
    private function add(SessionReview $review, array $as, string $picture, string $contentType = 'image/png'): TestResponse
    {
        return $this->callOperationWithBody('POST', '/api/v1/sessionReviews/'.$review->public_id.'/pictures', $picture, $contentType, [...$as, KeepIdempotency::HEADER => 'picture-'.bin2hex(random_bytes(8))]);
    }

    /**
     * Approve a picture, from the picture's tag as the caller reads it on the review.
     *
     * @param  SessionReview  $review  The review.
     * @param  string  $pictureId  The picture's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function approve(SessionReview $review, string $pictureId, array $as): TestResponse
    {
        $pictures = (array) $this->read($review, $as)->json('pictures');
        $tag = array_values(array_filter($pictures, static fn (array $picture): bool => $picture['id'] === $pictureId))[0]['etag'] ?? null;

        return $this->callOperation('POST', $this->picturePath($review, $pictureId).'/approve', null, [...$as, ...($tag === null ? [] : [RequireIfMatch::HEADER => $tag]), KeepIdempotency::HEADER => 'approve-'.bin2hex(random_bytes(8))]);
    }

    /**
     * The path of a picture of a review.
     *
     * @param  SessionReview  $review  The review.
     * @param  string  $pictureId  The picture's id.
     */
    private function picturePath(SessionReview $review, string $pictureId): string
    {
        return '/api/v1/sessionReviews/'.$review->public_id.'/pictures/'.$pictureId;
    }

    /**
     * The record of the picture an answer gave.
     *
     * @param  TestResponse<Response>  $answer  The answer.
     */
    private function pictureOf(TestResponse $answer): SessionReviewPicture
    {
        return $this->stored(SessionReviewPicture::class)->where('public_id', $answer->json('id'))->sole();
    }

    /**
     * A PNG picture of a width and height: its signature, its header, a few pixels and its end; only its header is read.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    private static function png(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress("\0\xFF\x80\x00")).$chunk('IEND', '');
    }

    /**
     * The start of a JPEG picture of a width and height, as a camera writes one, and its end.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    private static function jpeg(int $width, int $height): string
    {
        return "\xFF\xD8\xFF\xE0".pack('n', 16)."JFIF\0\x01\x01\0\0\x01\0\x01\0\0"
            ."\xFF\xC0".pack('n', 17)."\x08".pack('nn', $height, $width)."\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00\xFF\xD9";
    }
}
