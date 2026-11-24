<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonMerger;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonGravatar;
use App\Models\People\PersonPhoto;
use App\Models\People\PersonPrivatePhoto;
use App\Models\People\ProfileField;
use App\Models\People\ProfileFieldValue;
use App\Models\WebsiteDirectory\WebsiteDirectoryListing;
use App\Services\People\PersonPhotos;
use App\Support\WebsiteDirectory\ListingChoices;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The directory part's records pass the audit census (docs/design.md AUD-9, R51), and a merge leaves no
 * row naming the person merged (MEM-14): a value, the photo and the listing the kept person lacks move to
 * them, and those the kept person has stay, the merged person's removed, a photo's file first.
 */
final class PersonProfileCensusTest extends PersonProfileTestCase
{
    /** The part's records. */
    private const array MODELS = [ProfileField::class, ProfileFieldValue::class, PersonPhoto::class, PersonPrivatePhoto::class, PersonGravatar::class, WebsiteDirectoryListing::class];

    /** The part's record tables. */
    private const array TABLES = ['profile_fields', 'profile_field_values', 'person_photos', 'person_private_photos', 'person_gravatars', 'website_directory_listings'];

    public function test_every_directory_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_directory_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_merge_moves_what_the_kept_person_lacks_and_keeps_what_they_have(): void
    {
        $shared = $this->field();
        $own = $this->field();
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->setValue($kept, $shared, 'Kept words');
        $this->setValue($merged, $shared, 'Merged words');
        $this->setValue($merged, $own, 'Only the merged');
        $keptPicture = $this->photo($kept);
        $this->photo($merged);
        $mergedPhoto = $this->stored(PersonPhoto::class)->where('person_id', $merged->id)->sole();
        $this->choose($merged, new ListingChoices(true, true, false, [$own->key]));

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        foreach ([ProfileFieldValue::class, PersonPhoto::class, WebsiteDirectoryListing::class] as $model) {
            $this->assertSame(0, $this->stored($model)->where('person_id', $merged->id)->count(), "{$model} still names the person merged.");
        }
        $valueOf = fn (ProfileField $field): string|int|float|bool|array => $this->stored(ProfileFieldValue::class)->where('person_id', $kept->id)->where('profile_field_id', $field->id)->sole()->value;
        $this->assertSame(['Kept words', 'Only the merged'], [$valueOf($shared), $valueOf($own)]);
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', PersonPhotos::PURPOSE)->where('owner_id', $mergedPhoto->id)->count(), 'The merged photo\'s file went with it.');
        $this->assertSame(strlen($keptPicture), $this->app->make(PersonPhotos::class)->fileOf($kept)?->size_bytes);
        $this->assertSame([true, [$own->key]], [$this->websiteDirectory->choicesOf($kept)->listed, $this->websiteDirectory->choicesOf($kept)->shownFields], 'The listing the kept person lacked moved to them, with the values it shows.');
    }
}
