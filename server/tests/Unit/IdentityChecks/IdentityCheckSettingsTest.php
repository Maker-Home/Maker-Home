<?php

declare(strict_types=1);

namespace Tests\Unit\IdentityChecks;

use App\Enums\SettingType;
use App\Support\IdentityChecks\IdentityCheckSettings;
use PHPUnit\Framework\TestCase;

/**
 * The identity checks part's setting (docs/design.md MEM-18, D114): what is kept of a document checked
 * starts at the record alone, and its check takes the record alone or an image as well, and nothing else.
 */
final class IdentityCheckSettingsTest extends TestCase
{
    public function test_what_is_kept_starts_at_the_record_alone_as_text(): void
    {
        $declarations = IdentityCheckSettings::declarations();

        $this->assertCount(1, $declarations);
        $this->assertSame([IdentityCheckSettings::DOCUMENT_KEEP, 'identityDocumentKeep', SettingType::Text, 'record', false], [$declarations[0]->name, IdentityCheckSettings::DOCUMENT_KEEP, $declarations[0]->type, $declarations[0]->default, $declarations[0]->secret]);
    }

    public function test_the_check_takes_the_record_or_an_image_and_refuses_anything_else(): void
    {
        $check = IdentityCheckSettings::checks()[IdentityCheckSettings::DOCUMENT_KEEP];

        $this->assertNull($check('record'));
        $this->assertNull($check('image'));
        foreach (['', 'Record', 'images', 'none', 1, true, ['record']] as $refused) {
            $this->assertSame('What is kept of an identity document is record or image.', $check($refused), var_export($refused, true));
        }
    }
}
