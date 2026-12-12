<?php

declare(strict_types=1);

namespace Tests\Unit\Search;

use App\Contracts\Capabilities\PluginNonsense;
use App\Enums\Search\SearchFieldType;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCondition;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchWeight;
use App\Support\Search\SearchWriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The search engine's values keep their rules (docs/design.md ADM-13): the core's own refuse a
 * declaration or an ask that breaks them, an answer of an engine that breaks them is nonsense, and a
 * document's digest is its id and values whatever their order.
 */
final class SearchValuesTest extends TestCase
{
    public function test_a_digest_is_the_id_and_the_values_whatever_their_order(): void
    {
        $one = new SearchDocument('abc', ['title' => 'Lathe', 'rank' => 2]);
        $same = new SearchDocument('abc', ['rank' => 2, 'title' => 'Lathe']);

        $this->assertSame($one->digest(), $same->digest());
        $this->assertNotSame($one->digest(), (new SearchDocument('abd', ['title' => 'Lathe', 'rank' => 2]))->digest(), 'Another id, another digest.');
        $this->assertNotSame($one->digest(), (new SearchDocument('abc', ['title' => 'Lathe', 'rank' => 3]))->digest(), 'Another value, another digest.');
        $this->assertNotSame($one->digest(), (new SearchDocument('abc', ['title' => 'Lathe', 'rank' => '2']))->digest(), 'A value of another type, another digest.');
    }

    public function test_a_collection_s_digest_changes_exactly_when_its_fields_do(): void
    {
        $fields = [SearchField::searchedText('name'), SearchField::condition('retired', SearchFieldType::Boolean)];

        $this->assertSame((new SearchCollection('areas', $fields))->fieldsDigest(), (new SearchCollection('areas', $fields))->fieldsDigest());
        $this->assertNotSame((new SearchCollection('areas', $fields))->fieldsDigest(), (new SearchCollection('areas', [SearchField::searchedText('name', false), $fields[1]]))->fieldsDigest());
    }

    /**
     * Declarations and asks the core never makes.
     *
     * @return array<string, array{\Closure(): mixed}>
     */
    public static function refusedDeclarations(): array
    {
        $collection = static fn (): SearchCollection => new SearchCollection('areas', [SearchField::searchedText('name'), SearchField::condition('retired', SearchFieldType::Boolean), SearchField::condition('floor', SearchFieldType::Integer)]);

        return [
            'a field name not in lowerCamelCase' => [static fn (): SearchField => SearchField::searchedText('Area name')],
            'a whole number searched' => [static fn (): SearchField => new SearchField('floor', SearchFieldType::Integer, true, false, false)],
            'a mistake forgiven in a field not searched' => [static fn (): SearchField => new SearchField('code', SearchFieldType::Text, false, true, true)],
            'a field for nothing' => [static fn (): SearchField => new SearchField('code', SearchFieldType::Text, false, false, false)],
            'a collection with no field' => [static fn (): SearchCollection => new SearchCollection('areas', [])],
            'a field named twice' => [static fn (): SearchCollection => new SearchCollection('areas', [SearchField::searchedText('name'), SearchField::searchedText('name')])],
            'a field named id' => [static fn (): SearchCollection => new SearchCollection('areas', [SearchField::searchedText('id')])],
            'a document id that is not plain' => [static fn (): SearchDocument => new SearchDocument('a b', [])],
            'one of with no value' => [static fn (): SearchCondition => SearchCondition::oneOf('floor', [])],
            'no words' => [static fn (): SearchQuery => new SearchQuery($collection(), '  ', [new SearchWeight('name')], [], 5)],
            'too many words' => [static fn (): SearchQuery => new SearchQuery($collection(), str_repeat('a', SearchQuery::WORDS_MAX_LENGTH + 1), [new SearchWeight('name')], [], 5)],
            'no field matched' => [static fn (): SearchQuery => new SearchQuery($collection(), 'area', [], [], 5)],
            'a field matched that is not searched' => [static fn (): SearchQuery => new SearchQuery($collection(), 'area', [new SearchWeight('retired')], [], 5)],
            'a condition on a field that is no condition' => [static fn (): SearchQuery => new SearchQuery($collection(), 'area', [new SearchWeight('name')], [SearchCondition::equals('name', 'x')], 5)],
            'a condition of another type' => [static fn (): SearchQuery => new SearchQuery($collection(), 'area', [new SearchWeight('name')], [SearchCondition::equals('retired', 'no')], 5)],
            'a limit past the most' => [static fn (): SearchQuery => new SearchQuery($collection(), 'area', [new SearchWeight('name')], [], SearchQuery::MOST_LIMIT + 1)],
            'an offset past the deepest' => [static fn (): SearchQuery => new SearchQuery($collection(), 'area', [new SearchWeight('name')], [], 5, SearchQuery::MOST_OFFSET + 1)],
            'a weight of nothing' => [static fn (): SearchWeight => new SearchWeight('name', 0)],
        ];
    }

    /**
     * @param  \Closure(): mixed  $make  Makes it.
     */
    #[DataProvider('refusedDeclarations')]
    public function test_a_declaration_or_an_ask_the_core_never_makes_is_refused(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $make();
    }

    /**
     * Answers of an engine that break the interface's rules.
     *
     * @return array<string, array{\Closure(): mixed}>
     */
    public static function nonsense(): array
    {
        return [
            'a hit with no id' => [static fn (): SearchHit => new SearchHit('')],
            'a document found twice' => [static fn (): SearchFound => new SearchFound([new SearchHit('a'), new SearchHit('a')], false)],
            'a refusal with no reason' => [static fn (): SearchWriteResult => new SearchWriteResult(['a' => ' '])],
        ];
    }

    /**
     * @param  \Closure(): mixed  $make  Makes it.
     */
    #[DataProvider('nonsense')]
    public function test_an_answer_that_breaks_the_rules_is_nonsense(\Closure $make): void
    {
        $this->expectException(PluginNonsense::class);

        $make();
    }

    public function test_a_condition_is_met_as_it_says(): void
    {
        $this->assertTrue(SearchCondition::equals('a', 'x')->metBy(['y', 'x']));
        $this->assertFalse(SearchCondition::equals('a', 1)->metBy('1'), 'A value of another type does not meet it.');
        $this->assertTrue(SearchCondition::oneOf('a', [1, 2])->metBy(2));
        $this->assertFalse(SearchCondition::above('a', 2)->metBy(2));
        $this->assertTrue(SearchCondition::below('a', 2)->metBy(1));
        $this->assertFalse(SearchCondition::equals('a', true)->metBy(null), 'No value meets nothing.');
    }
}
