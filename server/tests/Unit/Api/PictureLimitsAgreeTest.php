<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Services\Events\EventPictures;
use App\Services\Items\ItemPictures;
use App\Services\People\PersonPhotos;
use PHPUnit\Framework\TestCase;

/**
 * The reference frontend's limits for a picture are the API's own (docs/design.md MEM-13, SVC-1, EVT-38, EVT-42): its
 * picture field makes a picture smaller in the browser where it is past them, and no answer of the API
 * gives them, so the frontend keeps the numbers in one file. The two apps share no code and the
 * frontend's own checks forbid it a path into the server, so the comparison is held here. A course's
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
    }

    /**
     * The one number a function of the frontend's file answers for every picture field.
     *
     * @param  string  $file  The file's text.
     * @param  string  $function  The function's name.
     */
    private static function stated(string $file, string $function): int
    {
        if (preg_match('/function '.preg_quote($function, '/').'\(\): int\s*\{\s*return match \(\$this\) \{\s*self::PersonPhoto, self::ItemPicture, self::EventPicture, self::CoursePicture => ([0-9_]+),\s*\};/', $file, $number) !== 1) {
            self::fail("The frontend's picture field does not state one number in {$function}() for a photo, an item's picture, an event's picture and a course's picture.");
        }

        return (int) str_replace('_', '', $number[1]);
    }
}
