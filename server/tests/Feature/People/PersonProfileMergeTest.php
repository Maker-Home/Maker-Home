<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonPhoto;
use App\Models\People\ProfileFieldValue;
use App\Models\WebsiteDirectory\WebsiteDirectoryListing;
use App\Services\People\PersonPhotos;
use App\Support\Files\FileRefused;
use App\Support\People\ProfileFieldValueToSet;
use App\Support\Refusal;
use App\Support\WebsiteDirectory\ListingChoices;
use Illuminate\Support\Facades\DB;

/**
 * A merge of two people meets their directory choices (docs/design.md MEM-14, DIR-1): where the person
 * kept has a listing of their own, theirs stays, and the values that move from the merged person are not
 * shown, since the person kept never chose them; where only the merged person had a listing, it moves
 * with the values it showed, still shown. A write for a person read before their merge, as a call that
 * waited behind the merge holds them, finds them merged and is answered not found, leaving nothing on the
 * record merged away.
 */
final class PersonProfileMergeTest extends PersonProfileTestCase
{
    /** The tests of the website directory's operations, skipped while it is switched off until its form is decided again (DIR-1 to DIR-5). */
    private const array SWITCHED_OFF = ['test_a_value_moved_onto_a_person_with_a_listing_of_their_own_is_not_shown', 'test_a_listing_that_moves_keeps_the_values_it_showed'];

    #[\Override]
    protected function setUp(): void
    {
        if (in_array($this->name(), self::SWITCHED_OFF, true)) {
            $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
        }
        parent::setUp();
    }

    public function test_a_value_moved_onto_a_person_with_a_listing_of_their_own_is_not_shown(): void
    {
        [, $as] = $this->member();
        $skills = $this->field();
        $word = 'Merged'.bin2hex(random_bytes(4));
        [$kept] = $this->member();
        [$merged] = $this->member();
        $this->choose($kept, new ListingChoices(true, false, false, []));
        $this->setValue($merged, $skills, $word);
        $this->choose($merged, new ListingChoices(true, false, false, [$skills->key]));

        $this->merged($kept, $merged);

        $this->assertFalse($this->stored(ProfileFieldValue::class)->where('person_id', $kept->id)->where('profile_field_id', $skills->id)->sole()->shown_in_website_directory);
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$kept->public_id, headers: $as)->assertStatus(200)->assertJsonPath('fields', []);
        $this->assertSame([], $this->callOperation('GET', '/api/v1/websiteDirectoryListings?words='.$word, headers: $as)->assertStatus(200)->json('items'));
        $this->assertSame([], $this->websiteDirectory->choicesOf($kept)->shownFields);
    }

    public function test_a_listing_that_moves_keeps_the_values_it_showed(): void
    {
        [, $as] = $this->member();
        $skills = $this->field();
        $word = 'Moved'.bin2hex(random_bytes(4));
        [$kept] = $this->member();
        [$merged] = $this->member();
        $this->setValue($merged, $skills, $word);
        $this->choose($merged, new ListingChoices(true, false, false, [$skills->key]));

        $this->merged($kept, $merged);

        $this->assertSame([$kept->public_id], array_column((array) $this->callOperation('GET', '/api/v1/websiteDirectoryListings?words='.$word, headers: $as)->assertStatus(200)->json('items'), 'personId'));
        $this->assertSame([$skills->key], $this->websiteDirectory->choicesOf($kept)->shownFields);
    }

    public function test_a_choice_a_value_and_a_photo_written_for_a_person_read_before_their_merge_are_answered_not_found_and_leave_nothing(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $field = $this->field();
        $picture = new \SplTempFileObject;
        $picture->fwrite(self::png(2, 2));
        $picture->rewind();
        $photos = $this->app->make(PersonPhotos::class);

        $this->merged($kept, $merged);

        $this->assertSame('notFound', $this->refusalCode($this->websiteDirectory->choose($merged, new ListingChoices(true, false, false, []))));
        $this->assertSame('notFound', $this->refusalCode($this->fields->set($merged, [new ProfileFieldValueToSet($field->key, 'Too late')], [VisibilityClass::Profile])));
        $this->assertSame('notFound', $this->refusalCode(DB::transaction(static fn (): StoredFile|FileRefused|Refusal => $photos->put($merged, $picture))));
        $this->assertFalse($photos->remove($merged));
        $this->assertSame(0, $this->stored(WebsiteDirectoryListing::class)->where('person_id', $merged->id)->count());
        $this->assertSame(0, $this->stored(ProfileFieldValue::class)->where('person_id', $merged->id)->count());
        $this->assertSame(0, $this->stored(PersonPhoto::class)->where('person_id', $merged->id)->count());
    }

    /**
     * The code of a refusal, or what was answered in its place.
     *
     * @param  object|bool  $result  The answer.
     */
    private function refusalCode(object|bool $result): string
    {
        return $result instanceof Refusal ? $result->code->value : get_debug_type($result);
    }

    /**
     * Merge one person into another, as an admin would.
     *
     * @param  Person  $kept  The person kept.
     * @param  Person  $merged  The person merged into them.
     */
    private function merged(Person $kept, Person $merged): void
    {
        $result = $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept);
        $this->assertInstanceOf(Person::class, $result, $result instanceof Refusal ? $result->devMessage : '');
    }
}
