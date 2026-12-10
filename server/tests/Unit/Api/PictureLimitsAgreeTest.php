<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Services\ClassReviews\ClassReviewPictures;
use App\Services\Events\EventPictures;
use App\Services\Items\ItemPictures;
use App\Services\People\PersonPhotos;
use App\Services\Reimbursements\ReimbursementReceipts;
use PHPUnit\Framework\TestCase;

/**
 * The reference frontend's limits for a picture are the API's own (docs/design.md MEM-13, SVC-1, EVT-38, EVT-42): its
 * picture field makes a picture smaller in the browser where it is past them, and no answer of the API
 * gives them, so the frontend keeps the numbers in one file. The two apps share no code and the
 * frontend's own checks forbid it a path into the server, so the comparison is held here, with the most pictures
 * of a receipt the frontend's form takes. A course's
 * picture is measured by an event's picture's limits, so it has no numbers of its own to compare.
 */
final class PictureLimitsAgreeTest extends TestCase
{
    public function test_the_frontends_picture_field_states_the_limits_the_api_takes(): void
    {
        $field = (string) file_get_contents(dirname(__DIR__, 4).'/referenceFrontend/app/Enums/PictureField.php');

        $this->assertSame(
            [PersonPhotos::MAX_BYTES, ItemPictures::MAX_BYTES, EventPictures::MAX_BYTES],
            array_fill(0, 3, self::stated($field, 'mostBytes')),
            'A photo, an item\'s picture and an event\'s picture are taken up to one number of bytes, the one the frontend states.',
        );
        $this->assertSame(
            [PersonPhotos::MAX_WIDTH, PersonPhotos::MAX_HEIGHT, ItemPictures::MAX_WIDTH, ItemPictures::MAX_HEIGHT, EventPictures::MAX_WIDTH, EventPictures::MAX_HEIGHT],
            array_fill(0, 6, self::stated($field, 'longestSide')),
            'A photo, an item\'s picture and an event\'s picture are taken up to one number of pixels on a side, the one the frontend states.',
        );
        $this->assertSame([ReimbursementReceipts::MAX_BYTES, ReimbursementReceipts::MAX_PIXELS], [self::stated($field, 'mostBytes', true), self::stated($field, 'longestSide', true)], 'A receipt of a reimbursement request is taken up to the numbers the frontend states for it.');
        $ask = (string) file_get_contents(dirname(__DIR__, 4).'/referenceFrontend/app/Http/Controllers/Portal/Reimbursements/AskReimbursement.php');
        if (preg_match('/const int MOST_RECEIPTS = (\d+);/', $ask, $most) !== 1) {
            self::fail('The frontend\'s form does not state the most pictures of a receipt it draws rows for.');
        }
        $this->assertSame(ReimbursementReceipts::MOST, (int) $most[1], 'The form draws rows for as many pictures of a receipt as a request takes.');
        $this->assertSame([ClassReviewPictures::MAX_BYTES, ClassReviewPictures::MAX_WIDTH, ClassReviewPictures::MAX_HEIGHT], [self::ofReview($field, 'mostBytes'), self::ofReview($field, 'longestSide'), self::ofReview($field, 'longestSide')], 'A class review\'s picture is taken up to the limits the frontend states for it.');
    }

    /**
     * The number a function of the frontend's file answers for a class review's picture.
     *
     * @param  string  $file  The file's text.
     * @param  string  $function  The function's name.
     */
    private static function ofReview(string $file, string $function): int
    {
        if (preg_match('/function '.preg_quote($function, '/').'\(\): int\s*\{\s*return match \(\$this\) \{[^}]*self::ClassReviewPicture => ([0-9_]+),\s*\};/', $file, $number) !== 1) {
            self::fail("The frontend's picture field does not state a number in {$function}() for a class review's picture.");
        }

        return (int) str_replace('_', '', $number[1]);
    }

    /**
     * The one number a function of the frontend's file answers for a photo, an item's, an event's and a course's
     * picture, or for a receipt of a reimbursement request.
     *
     * @param  string  $file  The file's text.
     * @param  string  $function  The function's name.
     * @param  bool  $receipt  Whether the number for a receipt is asked.
     */
    private static function stated(string $file, string $function, bool $receipt = false): int
    {
        if (preg_match('/function '.preg_quote($function, '/').'\(\): int\s*\{\s*return match \(\$this\) \{\s*self::PersonPhoto, self::ItemPicture, self::EventPicture, self::CoursePicture => ([0-9_]+),\s*self::ReimbursementReceipt => ([0-9_]+),/', $file, $number) !== 1) {
            self::fail("The frontend's picture field does not state one number in {$function}() for a photo, an item's picture, an event's picture and a course's picture, and one for a receipt.");
        }

        return (int) str_replace('_', '', $number[$receipt ? 2 : 1]);
    }
}
