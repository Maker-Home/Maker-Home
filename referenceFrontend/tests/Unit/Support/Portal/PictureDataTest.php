<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\ApiClient\FileAnswer;
use App\Support\Portal\PictureData;
use PHPUnit\Framework\TestCase;

/**
 * A picture of a type drawn is a data address of its type, and anything else is not drawn.
 */
final class PictureDataTest extends TestCase
{
    public function test_a_picture_of_a_type_drawn_is_a_data_address_of_its_type(): void
    {
        $this->assertSame('data:image/jpeg;base64,'.base64_encode('jpegBytes'), PictureData::of(new FileAnswer('jpegBytes', 'image/jpeg; charset=binary', 'attachment')));
        $this->assertSame('data:image/webp;base64,'.base64_encode('webpBytes'), PictureData::of(new FileAnswer('webpBytes', 'IMAGE/WEBP', 'attachment')));
    }

    public function test_anything_else_is_not_drawn(): void
    {
        $this->assertNull(PictureData::of(new FileAnswer('<svg onload="x"/>', 'image/svg+xml', 'attachment')));
        $this->assertNull(PictureData::of(new FileAnswer('<html></html>', 'text/html', 'attachment')));
        $this->assertNull(PictureData::of(new FileAnswer('', 'image/png', 'attachment')), 'No bytes, no picture.');
    }
}
