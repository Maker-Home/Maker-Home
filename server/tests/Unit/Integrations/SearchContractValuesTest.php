<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchCondition;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchField;
use App\Contracts\Capabilities\SearchFound;
use App\Contracts\Capabilities\SearchHit;
use App\Contracts\Capabilities\SearchInterface;
use App\Contracts\Capabilities\SearchWeight;
use App\Contracts\Capabilities\SearchWritten;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\SearchAbility;
use App\Enums\Integrations\SearchFieldType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The search interface's values keep their rules (docs/design.md ADM-13, INT-11, INT-12): the core's own
 * refuse a declaration or an ask that breaks them, an answer of a plugin that breaks them is nonsense, a
 * document's digest is its id and values whatever their order, and the capability names its contract,
 * its version and its abilities.
 */
final class SearchContractValuesTest extends TestCase
{
    public function test_the_capability_names_its_contract_its_version_and_its_abilities(): void
    {
        $this->assertSame(SearchInterface::class, Capability::SearchInterface->contract());
        $this->assertSame('1', Capability::SearchInterface->contractVersion());
        $this->assertSame(SearchAbility::cases(), Capability::SearchInterface->abilities());
        $this->assertSame(['forgivesTypos', 'reportsMatches', 'makesNarrowKey'], array_map(static fn (SearchAbility $ability): string => $ability->value, SearchAbility::cases()));
        $this->assertSame('searchInterface', Capability::SearchInterface->listed()->value);
    }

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

        $this->assertSame((new SearchCollection('rooms', $fields))->fieldsDigest(), (new SearchCollection('rooms', $fields))->fieldsDigest());
        $this->assertNotSame((new SearchCollection('rooms', $fields))->fieldsDigest(), (new SearchCollection('rooms', [SearchField::searchedText('name', false), $fields[1]]))->fieldsDigest());
    }

    /**
     * Declarations and asks the core never makes.
     *
     * @return array<string, array{\Closure(): mixed}>
     */
    public static function refusedDeclarations(): array
    {
        $collection = static fn (): SearchCollection => new SearchCollection('rooms', [SearchField::searchedText('name'), SearchField::condition('retired', SearchFieldType::Boolean), SearchField::condition('floor', SearchFieldType::Integer)]);

        return [
            'a field name not in lowerCamelCase' => [static fn (): SearchField => SearchField::searchedText('Room name')],
            'a whole number searched' => [static fn (): SearchField => new SearchField('floor', SearchFieldType::Integer, true, false, false)],
            'a mistake forgiven in a field not searched' => [static fn (): SearchField => new SearchField('code', SearchFieldType::Text, false, true, true)],
            'a field for nothing' => [static fn (): SearchField => new SearchField('code', SearchFieldType::Text, false, false, false)],
            'a collection with no field' => [static fn (): SearchCollection => new SearchCollection('rooms', [])],
            'a field named twice' => [static fn (): SearchCollection => new SearchCollection('rooms', [SearchField::searchedText('name'), SearchField::searchedText('name')])],
            'a field named id' => [static fn (): SearchCollection => new SearchCollection('rooms', [SearchField::searchedText('id')])],
            'a document id that is not plain' => [static fn (): SearchDocument => new SearchDocument('a b', [])],
            'one of with no value' => [static fn (): SearchCondition => SearchCondition::oneOf('floor', [])],
            'no words' => [static fn (): SearchAsk => new SearchAsk($collection(), '  ', [new SearchWeight('name')], [], 5)],
            'too many words' => [static fn (): SearchAsk => new SearchAsk($collection(), str_repeat('a', SearchAsk::WORDS_MAX_LENGTH + 1), [new SearchWeight('name')], [], 5)],
            'no field matched' => [static fn (): SearchAsk => new SearchAsk($collection(), 'room', [], [], 5)],
            'a field matched that is not searched' => [static fn (): SearchAsk => new SearchAsk($collection(), 'room', [new SearchWeight('retired')], [], 5)],
            'a condition on a field that is no condition' => [static fn (): SearchAsk => new SearchAsk($collection(), 'room', [new SearchWeight('name')], [SearchCondition::equals('name', 'x')], 5)],
            'a condition of another type' => [static fn (): SearchAsk => new SearchAsk($collection(), 'room', [new SearchWeight('name')], [SearchCondition::equals('retired', 'no')], 5)],
            'a limit past the most' => [static fn (): SearchAsk => new SearchAsk($collection(), 'room', [new SearchWeight('name')], [], SearchAsk::MOST_LIMIT + 1)],
            'an offset past the deepest' => [static fn (): SearchAsk => new SearchAsk($collection(), 'room', [new SearchWeight('name')], [], 5, SearchAsk::MOST_OFFSET + 1)],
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
     * Answers of a plugin that break the contract's rules.
     *
     * @return array<string, array{\Closure(): mixed}>
     */
    public static function nonsense(): array
    {
        return [
            'a hit with no id' => [static fn (): SearchHit => new SearchHit('')],
            'a document found twice' => [static fn (): SearchFound => new SearchFound([new SearchHit('a'), new SearchHit('a')], false)],
            'a refusal with no reason' => [static fn (): SearchWritten => new SearchWritten(['a' => ' '])],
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
