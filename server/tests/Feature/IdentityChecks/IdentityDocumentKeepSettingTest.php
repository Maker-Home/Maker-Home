<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Services\Settings\SettingsStore;
use App\Support\IdentityChecks\IdentityCheckSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingView;
use Illuminate\Support\Facades\DB;

/**
 * The setting of what is kept of an identity document (docs/design.md MEM-18, D114, OPS-16) is declared
 * by the part, starts at the record alone, and its check stands in front of every write: the record alone
 * and an image as well are taken, and anything else is refused before it is stored.
 */
final class IdentityDocumentKeepSettingTest extends IdentityChecksTestCase
{
    public function test_the_setting_starts_at_the_record_alone_and_a_write_of_anything_but_record_or_image_is_refused(): void
    {
        $declaration = $this->app->make(SettingDeclarations::class)->find(IdentityCheckSettings::DOCUMENT_KEEP);
        $this->assertNotNull($declaration);
        $this->assertSame('record', $declaration->default);
        $store = $this->app->make(SettingsStore::class);

        DB::beginTransaction();
        try {
            $refused = $this->asSomeone(fn (): SettingView|Refusal => $store->set($declaration, 'everything'));
            $taken = $this->asSomeone(fn (): SettingView|Refusal => $store->set($declaration, 'image'));
        } finally {
            DB::rollBack();
        }

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('malformed', $refused->code->value);
        $this->assertInstanceOf(SettingView::class, $taken);
        $this->assertSame('image', $taken->value);
    }
}
