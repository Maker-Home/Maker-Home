<?php

declare(strict_types=1);

namespace Tests\Feature\WebsiteDirectory;

use App\Contracts\People\PersonRepository;
use App\Models\People\Person;
use App\Support\People\NewPerson;
use App\Support\WebsiteDirectory\ListingChoices;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\People\PersonProfileTestCase;

/**
 * The website directory's two reads of one person decide by themselves whom they give, since a member who
 * searches may see nobody's name by a role (docs/design.md DIR-1 to DIR-4, R129, SEC-10, SEC-28): a
 * person who never chose to be listed, one who chose not to be, and one listed whose standing has gone
 * are each answered exactly as an id that names nobody, and so is a listed member under 18 or with no
 * date of birth on record (D231), and the photo of a listed person who did not choose to show it;
 * nothing of them is in the answer, and each call counts one refusal against the caller, as an unknown
 * id does.
 */
final class WebsiteDirectoryNotShownTest extends PersonProfileTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
    }

    public function test_a_person_the_directory_does_not_show_is_answered_as_an_unknown_id_with_nothing_of_them(): void
    {
        [$searcher, $as] = $this->member();
        $field = $this->field();
        $neverChose = $this->people->person();
        $this->fixture->inGoodStanding(holder: $neverChose);
        [$choseNot] = $this->member();
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->firstOrFail();
        [$young] = $this->member(age: 16);
        $undated = $this->app->make(PersonRepository::class)->create(new NewPerson('Undated '.bin2hex(random_bytes(4)), null, 'undated-'.bin2hex(random_bytes(4)).'@example.org'));
        $this->fixture->inGoodStanding(holder: $undated);
        foreach ([$neverChose, $choseNot, $lapsed, $young, $undated] as $person) {
            $this->setValue($person, $field, 'Welding '.$person->public_id);
            $this->photo($person);
        }
        $this->choose($choseNot, new ListingChoices(false, true, false, [$field->key]));
        foreach ([$lapsed, $young, $undated] as $person) {
            $this->choose($person, new ListingChoices(true, true, false, [$field->key]));
        }

        foreach (['never chose' => $neverChose, 'chose not to be listed' => $choseNot, 'lapsed' => $lapsed, 'is under 18' => $young, 'has no date of birth on record' => $undated] as $who => $person) {
            foreach (['', '/photo'] as $tail) {
                $this->assertAnsweredAsNobody($searcher, $as, $person, $tail, "A person who {$who}");
            }
        }
    }

    public function test_a_photo_the_directory_does_not_show_is_answered_as_an_unknown_id(): void
    {
        [$searcher, $as] = $this->member();
        [$noPhotoChosen] = $this->member();
        [$young] = $this->member(age: 16);
        foreach ([$noPhotoChosen, $young] as $person) {
            $this->photo($person);
        }
        $this->choose($noPhotoChosen, new ListingChoices(true, false, false, []));
        $this->choose($young, new ListingChoices(true, true, false, []));

        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$noPhotoChosen->public_id, headers: $as)->assertStatus(200)->assertJsonPath('photoUrl', null);
        $this->assertAnsweredAsNobody($searcher, $as, $noPhotoChosen, '/photo', 'A listed person who did not choose to show their photo');
        $this->assertAnsweredAsNobody($searcher, $as, $young, '/photo', 'A listed person under 18');
        $this->assertAnsweredAsNobody($searcher, $as, $young, '', 'A listed person under 18');
    }

    /**
     * Assert that a read of a person's entry, or of its photo, is answered exactly as one of an id that
     * names nobody, with nothing of the person in it, and that each counts one refusal against the caller.
     *
     * @param  Person  $searcher  The member reading.
     * @param  array<string, string>  $as  Their headers.
     * @param  Person  $person  The person read.
     * @param  string  $tail  What follows the person's id in the path.
     * @param  string  $who  Who the person is, for the message.
     */
    private function assertAnsweredAsNobody(Person $searcher, array $as, Person $person, string $tail, string $who): void
    {
        $before = $this->refusals($searcher);
        $hidden = $this->read($person->public_id, $tail, $as);
        $afterHidden = $this->refusals($searcher);
        $unknown = $this->read($this->unknownId()->value, $tail, $as);

        $unknown->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->getStatusCode(), $hidden->getStatusCode(), "{$who} is answered with the status of nobody.");
        $this->assertSame($unknown->getContent(), $hidden->getContent(), "{$who} is answered in the words of nobody.");
        $content = (string) $hidden->getContent();
        $this->assertStringNotContainsString($person->public_id, $content);
        $this->assertStringNotContainsString($person->display_name, $content);
        $this->assertSame([$before + 1, $afterHidden + 1], [$afterHidden, $this->refusals($searcher)], "{$who} counts one refusal, as an unknown id does.");
    }

    /**
     * Read a person's website directory entry, or its photo.
     *
     * @param  string  $personId  The id in the path.
     * @param  string  $tail  What follows it.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function read(string $personId, string $tail, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$personId.$tail, headers: $as);
    }

    /**
     * How many refusals of a permission are counted against a person.
     *
     * @param  Person  $person  The person calling.
     */
    private function refusals(Person $person): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->where('subject', 'person:'.$person->public_id)->sum('count');
    }
}
