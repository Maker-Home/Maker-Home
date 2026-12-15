<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\People\Person;
use App\Services\Certifications\CertificationsSearchSource;
use App\Services\People\PeopleSearchSource;
use App\Services\Programs\ProgramsSearchSource;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionsSearchSource;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchSources;
use App\Support\Sessions\SessionPlaceInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Sessions\SetUpForSessions;

/**
 * The census of what the parts' search sources copy (docs/design.md ADM-13, D212, P6): each part offers its
 * source from its own service provider, and no source's document carries a field of a person outside the
 * name and the contact details, nor an online link or a reason, whatever records it is handed.
 */
final class SearchSourcesCensusTest extends MembershipsTestCase
{
    public function test_each_part_offers_its_source_of_search(): void
    {
        $sources = $this->app->make(SearchSources::class);

        $this->assertInstanceOf(PeopleSearchSource::class, $sources->source(SearchGroup::People));
        $this->assertInstanceOf(SessionsSearchSource::class, $sources->source(SearchGroup::Sessions));
        $this->assertInstanceOf(ProgramsSearchSource::class, $sources->source(SearchGroup::Programs));
        $this->assertInstanceOf(CertificationsSearchSource::class, $sources->source(SearchGroup::Certifications));
    }

    public function test_no_document_carries_a_field_of_a_person_outside_the_name_and_the_contact_details_nor_a_link_or_a_reason(): void
    {
        $person = $this->people->personWithEveryDetail();
        $suspension = $this->app->make(SuspensionRepository::class)->suspend($person, 'Census reason '.bin2hex(random_bytes(4)).'.', ActedBy::person($this->people->person(50)));
        $this->assertNotInstanceOf(Refusal::class, $suspension);
        $ground = $this->app->make(SetUpForSessions::class);
        $fixture = $this->app->make(SessionFixture::class);
        $link = 'https://meet.example.org/census-'.bin2hex(random_bytes(4));
        $online = $fixture->event('Census online', [$ground->category()], new SessionPlaceInput(SessionPlaceType::Online, onlineLink: $link), CarbonImmutable::now()->addDays(3)->toDateTimeImmutable(), ['registration' => SessionRegistration::None, 'description' => 'Plain words.']);
        $reason = 'Census canceling '.bin2hex(random_bytes(4)).'.';
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($online, $reason));
        $program = $ground->membersProgram($fixture->money(0));
        $ids = [$person->public_id, $online->public_id, $program->id];
        $forbidden = [$link, $reason, $suspension->reason, ...$this->personValues($person)];

        $documents = [];
        foreach ($this->app->make(SearchSources::class)->all() as $source) {
            foreach ($source->getDocuments($ids) as $document) {
                $documents[$source->group()->value][] = $document;
                $this->assertSame([], array_diff(array_keys($document->fields), array_keys($source->collection()->fields)), 'A document holds only the fields its collection declares.');
                $this->assertSame([], array_values(array_filter($forbidden, static fn (string $value): bool => $value !== '' && str_contains(self::text($document), $value))), "A document of {$source->group()->value} copies nothing it may not.");
            }
        }

        $fields = array_keys($documents['people'][0]->fields ?? []);
        sort($fields, SORT_STRING);
        $this->assertSame(['displayName', 'email', 'legalName', 'phone', 'phoneDigits'], $fields, 'A person\'s document holds the two names and the contact details alone.');
        foreach (['sessions', 'programs'] as $group) {
            $this->assertCount(1, $documents[$group] ?? [], "The {$group} have a document of their record.");
        }
    }

    /**
     * Every value the person's own row holds but the id and the name, which no document may copy.
     *
     * @param  Person  $person  The person.
     * @return list<string>
     */
    private function personValues(Person $person): array
    {
        $stored = $this->stored(Person::class)->whereKey($person->id)->sole();
        $values = [];
        foreach ($stored->getAttributes() as $column => $value) {
            if (! in_array($column, ['id', 'public_id', 'display_name', 'legal_name', 'created_at', 'updated_at'], true) && is_string($value) && strlen($value) > 3) {
                $values[] = $value;
            }
        }
        $this->assertNotSame([], $values, 'The person holds details beyond the names.');

        return $values;
    }

    /**
     * A document's values as one text, to look in.
     *
     * @param  SearchDocument  $document  The document.
     */
    private static function text(SearchDocument $document): string
    {
        return json_encode($document->fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
