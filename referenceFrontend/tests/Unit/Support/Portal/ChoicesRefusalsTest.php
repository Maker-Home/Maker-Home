<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\ApiClient\RefusalCode;
use App\Support\Portal\ChoicesRefusals;
use PHPUnit\Framework\TestCase;

/**
 * A notice not held is not found, and a form with no picture is malformed.
 */
final class ChoicesRefusalsTest extends TestCase
{
    public function test_a_notice_not_held_is_not_found_and_a_form_with_no_picture_is_malformed(): void
    {
        $notice = ChoicesRefusals::noSuchNotice();
        $photo = ChoicesRefusals::noPhoto();

        $this->assertSame(RefusalCode::NotFound->value, $notice->error->code);
        $this->assertSame('There is no such notification among yours.', $notice->error->message);
        $this->assertSame(RefusalCode::InvalidArgument->value, $photo->error->code);
        $this->assertSame('Choose a picture to use as your photo.', $photo->error->message);
        $this->assertNotSame($photo->error->message, $photo->error->devMessage, 'The log has its own words.');
    }
}
