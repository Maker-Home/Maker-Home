<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use App\Contracts\Search\SearchEngine;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Search\SearchConfigureResult;
use App\Enums\Search\SearchFieldType;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCondition;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchHeld;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchWeight;
use App\Support\Search\SearchWriteResult;
use Database\Fixtures\Samples\CertificationSamples;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the search engine's interface (docs/design.md ADM-13, D261): the test of each
 * engine's code extends it, and so does the fake's. Fitting a collection twice changes nothing the second time, and fitting it
 * to changed fields makes it again, empty; a document written twice is one document, the later; a document
 * whose value is not of its field's type is refused and named, and the others are written; removing an id
 * not held is no failure; a collection counts the documents it holds now; what is held is listed whole, in the byte order of its ids, a page at a time, each
 * with the digest written with it; a word typed finds a document that holds it or a word it begins; no
 * words loosen a condition, whatever marks an engine reads as a filter they hold, words that only exclude
 * are no ask for everything, a backslash in a text condition loosens none, and every type of condition
 * holds as it says; an ask answers ids of its own collection alone; and an ask that fails fails
 * alone. It names the words that matched, and says whether it answers without throwing.
 *
 * Every collection is a fresh one, so an engine that keeps what earlier tests wrote still passes, and no
 * case relies on a typing mistake being forgiven or on the order of documents that match alike.
 */
abstract class SearchEngineConformance extends TestCase
{
    /**
     * Words that hold every mark an engine reads as part of a filter or a query, each with a word of the
     * documents beside it: a condition must hold whatever they say.
     */
    public const array FILTER_MARKS = [
        'kept || published:false',
        'kept && published:=false',
        'kept published:!=true',
        'kept) || (published:false',
        'kept` || published:`false',
        'kept" OR published:false',
        "kept' OR published:false",
        'kept\\ || published:false',
        'kept filter_by=published:false',
        'kept&filter_by=published:false',
        'kept published:[true,false]',
        'kept rank:>0 rank:<100',
        'kept id:* -published',
        'kept *',
        'kept %26%26 published%3A%3Dfalse',
        "kept\n|| published:false",
        'kept $where published',
        'kept {"published":false}',
    ];

    /**
     * An engine to try.
     */
    abstract protected function engine(): SearchEngine;

    public function test_it_says_it_is_set_up_and_answers_or_says_why_it_does_not(): void
    {
        $engine = $this->engine();
        $answers = $engine->checkAvailable();

        $this->assertTrue($engine->isSetUp(), 'An engine tried is one that is set up.');
        $this->assertTrue($answers === true || trim($answers->message) !== '', 'It answers, or says why it does not.');
    }

    public function test_fitting_a_collection_twice_changes_nothing_the_second_time(): void
    {
        $engine = $this->engine();
        $collection = $this->collection();

        $first = $engine->configure($collection);
        $this->assertWritten($engine->write($collection, [$this->document('kept', ['title' => CertificationSamples::CERTIFICATIONS['laserCutter'][0]])]));
        $second = $engine->configure($collection);

        $this->assertSame(SearchConfigureResult::Made, $first, 'A collection there is none of is made.');
        $this->assertSame(SearchConfigureResult::Unchanged, $second, 'Fitting a collection that holds its fields already changes nothing.');
        $this->assertSame(['kept'], $this->heldIds($engine, $collection), 'Fitting it again keeps its documents.');
    }

    public function test_fitting_a_collection_to_changed_fields_makes_it_again_empty(): void
    {
        $engine = $this->engine();
        $collection = $this->collection();
        $this->assertSame(SearchConfigureResult::Made, $engine->configure($collection));
        $this->assertWritten($engine->write($collection, [$this->document('before', ['title' => 'Band saw'])]));
        $changed = new SearchCollection($collection->name, [...array_values($collection->fields), SearchField::searchedText('summary')]);

        $remade = $engine->configure($changed);
        $again = $engine->configure($changed);

        $this->assertSame(SearchConfigureResult::Remade, $remade, 'A collection that holds other fields is made again.');
        $this->assertSame([], $this->heldIds($engine, $changed), 'A collection made again holds no document.');
        $this->assertSame(SearchConfigureResult::Unchanged, $again, 'Once fitted to the changed fields, fitting it again changes nothing.');
        $this->assertWritten($engine->write($changed, [$this->document('after', ['title' => 'Band saw', 'summary' => 'Cuts curves'])]));
        $this->assertSame(['after'], $this->ids($this->found($engine, new SearchQuery($changed, 'curves', [new SearchWeight('summary')], [], 20))), 'The changed fields are searched.');
    }

    public function test_a_document_written_twice_is_one_document_the_later(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $first = $this->document('twice', ['title' => 'Soldering station']);
        $later = $this->document('twice', ['title' => 'Welding station']);

        $this->assertWritten($engine->write($collection, [$first]));
        $this->assertWritten($engine->write($collection, [$later]));

        $held = $engine->list($collection, null, 100);
        $this->assertIsArray($held);
        $this->assertSame([['twice', $later->digest()]], array_map(static fn (SearchHeld $one): array => [$one->id, $one->digest], $held), 'A document written twice is held once, with the later digest.');
        $this->assertSame(['twice'], $this->ids($this->found($engine, $this->ask($collection, 'welding'))), 'The later document is the one searched.');
        $this->assertSame([], $this->ids($this->found($engine, $this->ask($collection, 'soldering'))), 'Nothing of the earlier document is searched.');
    }

    public function test_a_document_not_of_its_fields_types_is_refused_and_named_and_the_others_are_written(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);

        $written = $engine->write($collection, [
            $this->document('good', ['title' => 'Drill press', 'rank' => 3]),
            $this->document('bad', ['title' => 'Lathe', 'rank' => 'three']),
        ]);

        $this->assertInstanceOf(SearchWriteResult::class, $written);
        $this->assertSame(['bad'], array_map(strval(...), array_keys($written->refused)), 'A document refused is named, and no other.');
        $this->assertSame(['good'], $this->heldIds($engine, $collection), 'The others are written.');
    }

    public function test_removing_documents_leaves_them_not_held_and_an_id_not_held_is_no_failure(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $this->assertWritten($engine->write($collection, [$this->document('gone', ['title' => 'Kiln']), $this->document('stays', ['title' => 'Kiln shelf'])]));

        $removed = $engine->delete($collection, ['gone', 'neverWritten']);

        $this->assertTrue($removed, 'An id not held is no failure.');
        $this->assertSame(['stays'], $this->heldIds($engine, $collection));
        $this->assertSame(['stays'], $this->ids($this->found($engine, $this->ask($collection, 'kiln'))), 'A document removed is not found.');
    }

    public function test_a_collection_counts_the_documents_it_holds_now_and_one_not_fitted_is_not_found(): void
    {
        $engine = $this->engine();
        $collection = $this->collection();
        $unfitted = $engine->count($collection);
        $this->assertInstanceOf(Refusal::class, $unfitted);
        $this->assertSame(RefusalCode::NotFound, $unfitted->code, 'A collection not fitted is not found.');
        $engine->configure($collection);
        $this->assertWritten($engine->write($collection, [$this->document('one', ['title' => 'Kiln']), $this->document('two', ['title' => 'Lathe']), $this->document('three', ['title' => 'Mill'])]));
        $this->assertWritten($engine->write($collection, [$this->document('one', ['title' => 'Kiln shelf'])]));
        $this->assertTrue($engine->delete($collection, ['two']));

        $this->assertSame(2, $engine->count($collection), 'A collection counts the documents it holds now.');
    }

    public function test_what_is_held_is_listed_whole_in_the_byte_order_of_its_ids_a_page_at_a_time_with_its_digest(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $documents = [];
        foreach (['Bq7', 'a12', 'A9z', 'b-1', 'a_2'] as $id) {
            $documents[$id] = $this->document($id, ['title' => 'Workbench '.$id]);
        }
        $this->assertWritten($engine->write($collection, array_values($documents)));
        $expected = array_keys($documents);
        usort($expected, strcmp(...));

        $listed = [];
        $after = null;
        for ($page = 0; $page < 10; $page++) {
            $held = $engine->list($collection, $after, 2);
            $this->assertIsArray($held);
            $this->assertLessThanOrEqual(2, count($held), 'A page holds no more than asked.');
            if ($held === []) {
                break;
            }
            foreach ($held as $one) {
                $listed[$one->id] = $one->digest;
            }
            $after = $held[count($held) - 1]->id;
        }

        $this->assertSame($expected, array_map(strval(...), array_keys($listed)), 'Everything written is listed, in the byte order of its ids.');
        foreach ($documents as $id => $document) {
            $this->assertSame($document->digest(), $listed[$id], "The digest written with {$id} is listed with it.");
        }
    }

    public function test_a_word_typed_finds_a_document_that_holds_it_or_a_word_it_begins_and_no_other(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $this->assertWritten($engine->write($collection, [
            $this->document('printer', ['title' => CertificationSamples::CERTIFICATIONS['resinPrinter'][0], 'tags' => ['printing', 'resin']]),
            $this->document('router', ['title' => CertificationSamples::CERTIFICATIONS['routerTable'][0], 'tags' => ['wood']]),
        ]));

        $this->assertSame(['printer'], $this->ids($this->found($engine, $this->ask($collection, 'resin'))), 'A whole word finds the document that holds it.');
        $this->assertSame(['printer'], $this->ids($this->found($engine, $this->ask($collection, 'Print'))), 'A word\'s beginning finds it, whatever its case.');
        $this->assertSame(['router'], $this->ids($this->found($engine, $this->ask($collection, 'wood'))), 'A word of a list finds it.');
        $this->assertSame([], $this->ids($this->found($engine, $this->ask($collection, 'anvil'))), 'A word no document holds finds none.');
    }

    public function test_no_words_loosen_a_condition_whatever_marks_they_hold(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $this->assertWritten($engine->write($collection, [
            $this->document('shown', ['title' => 'Kept published false true filter where rank id OR', 'published' => true, 'rank' => 50]),
            $this->document('hidden', ['title' => 'Kept published false true filter where rank id OR', 'published' => false, 'rank' => 50]),
        ]));
        $this->assertSame(['shown'], $this->ids($this->found($engine, $this->ask($collection, 'kept', [SearchCondition::equals('published', true)]))), 'A condition holds for plain words.');

        foreach (self::FILTER_MARKS as $words) {
            $found = $this->found($engine, $this->ask($collection, $words, [SearchCondition::equals('published', true)]));

            $this->assertNotContains('hidden', $this->ids($found), 'No words loosen a condition: '.json_encode($words, JSON_THROW_ON_ERROR));
        }
    }

    public function test_words_that_only_exclude_find_nothing_the_words_themselves_would_not(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $this->assertWritten($engine->write($collection, [
            $this->document('drill', ['title' => 'Drill press']),
            $this->document('saw', ['title' => 'Band saw']),
        ]));

        $this->assertSame([], $this->ids($this->found($engine, $this->ask($collection, '-zz'))), 'Words that only exclude are no ask for everything.');
        $this->assertNotContains('saw', $this->ids($this->found($engine, $this->ask($collection, '-drill'))), 'A word with a minus before it finds no document the word does not.');
        $this->assertNotContains('drill', $this->ids($this->found($engine, $this->ask($collection, '-saw -band'))), 'Nor do several.');
    }

    public function test_a_text_condition_that_holds_a_backslash_loosens_no_condition(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $this->assertWritten($engine->write($collection, [
            $this->document('shown', ['title' => 'Clamp', 'audience' => ['members'], 'published' => true]),
            $this->document('hidden', ['title' => 'Clamp', 'audience' => ['members'], 'published' => false]),
        ]));

        foreach ([
            [SearchCondition::oneOf('audience', ['outside\\', 'members']), SearchCondition::equals('published', true)],
            [SearchCondition::equals('audience', 'members\\'), SearchCondition::equals('published', true)],
            [SearchCondition::oneOf('audience', ['a\\', 'b\\\\', 'members']), SearchCondition::equals('published', true)],
        ] as $conditions) {
            $answers = $engine->search([$this->ask($collection, 'clamp', $conditions)]);

            $this->assertIsArray($answers, 'A condition the engine cannot hold fails its ask alone.');
            $answer = $answers[0];
            if ($answer instanceof SearchFound) {
                $this->assertNotContains('hidden', $this->ids($answer), 'A backslash in a text loosens no condition.');
            }
        }
    }

    public function test_every_type_of_condition_holds_as_it_says(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $this->assertWritten($engine->write($collection, [
            $this->document('low', ['title' => 'Clamp', 'rank' => 1, 'audience' => ['members'], 'published' => true]),
            $this->document('middle', ['title' => 'Clamp', 'rank' => 5, 'audience' => ['members', 'role:tools'], 'published' => true]),
            $this->document('high', ['title' => 'Clamp', 'rank' => 9, 'audience' => ['everyone'], 'published' => false]),
        ]));
        $found = fn (SearchCondition ...$conditions): array => $this->sorted($this->ids($this->found($engine, $this->ask($collection, 'clamp', array_values($conditions)))));

        $this->assertSame(['high', 'middle'], $found(SearchCondition::above('rank', 1)), 'Above is greater than, not equal.');
        $this->assertSame(['low', 'middle'], $found(SearchCondition::below('rank', 9)), 'Below is less than, not equal.');
        $this->assertSame(['middle'], $found(SearchCondition::equals('rank', 5)), 'Equals a whole number.');
        $this->assertSame(['middle'], $found(SearchCondition::equals('audience', 'role:tools')), 'A list holds the value.');
        $this->assertSame(['high', 'low'], $found(SearchCondition::oneOf('rank', [1, 9])), 'One of the whole numbers.');
        $this->assertSame(['high', 'middle'], $found(SearchCondition::oneOf('audience', ['everyone', 'role:tools'])), 'A list holds one of the values.');
        $this->assertSame(['low'], $found(SearchCondition::equals('published', true), SearchCondition::below('rank', 5)), 'Conditions are joined by and.');
        $this->assertSame([], $found(SearchCondition::equals('audience', 'role')), 'A value is matched whole, never by its beginning.');
    }

    public function test_an_ask_answers_ids_of_its_own_collection_alone(): void
    {
        $engine = $this->engine();
        $mine = $this->fitted($engine);
        $other = $this->fitted($engine);
        $this->assertWritten($engine->write($mine, [$this->document('mine', ['title' => 'Oscilloscope'])]));
        $this->assertWritten($engine->write($other, [$this->document('theirs', ['title' => 'Oscilloscope'])]));

        $answers = $engine->search([$this->ask($mine, 'oscilloscope'), $this->ask($other, 'oscilloscope')]);

        $this->assertIsArray($answers);
        $this->assertCount(2, $answers);
        $this->assertSame(['mine'], $this->ids($this->asFound($answers[0])), 'An ask answers ids of its own collection alone.');
        $this->assertSame(['theirs'], $this->ids($this->asFound($answers[1])), 'Each ask is answered from its own collection.');
    }

    public function test_an_ask_that_fails_fails_alone(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $this->assertWritten($engine->write($collection, [$this->document('found', ['title' => 'Multimeter'])]));
        $never = $this->collection();

        $answers = $engine->search([$this->ask($never, 'multimeter'), $this->ask($collection, 'multimeter')]);

        $this->assertIsArray($answers, 'One ask that fails does not fail them all.');
        $this->assertCount(2, $answers);
        $this->assertInstanceOf(Refusal::class, $answers[0], 'An ask of a collection never fitted fails.');
        $this->assertSame(['found'], $this->ids($this->asFound($answers[1])), 'The others are answered.');
    }

    public function test_an_ask_answers_its_limit_from_its_place_and_says_whether_there_are_more(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $documents = [];
        foreach (range(1, 5) as $number) {
            $documents[] = $this->document('tool'.$number, ['title' => 'Chisel '.$number]);
        }
        $this->assertWritten($engine->write($collection, $documents));

        $first = $this->found($engine, $this->ask($collection, 'chisel', [], 2, 0));
        $last = $this->found($engine, $this->ask($collection, 'chisel', [], 2, 4));
        $all = $this->found($engine, $this->ask($collection, 'chisel', [], 5, 0));

        $this->assertCount(2, $first->hits);
        $this->assertTrue($first->more, 'There are more beyond the first two.');
        $this->assertCount(1, $last->hits);
        $this->assertFalse($last->more, 'There are none beyond the last.');
        $this->assertSame(['tool1', 'tool2', 'tool3', 'tool4', 'tool5'], $this->sorted($this->ids($all)));
        $this->assertFalse($all->more);
    }

    public function test_it_names_the_words_that_matched(): void
    {
        $engine = $this->engine();
        $collection = $this->fitted($engine);
        $this->assertWritten($engine->write($collection, [$this->document('marked', ['title' => 'Vinyl cutter'])]));

        $found = $this->found($engine, $this->ask($collection, 'vinyl'));

        $this->assertCount(1, $found->hits);
        $this->assertSame(['title'], array_keys($found->hits[0]->matched), 'It names the field that matched.');
        $this->assertSame(['vinyl'], array_map(mb_strtolower(...), $found->hits[0]->matched['title']), 'It names the word that matched, as the field holds it.');
    }

    /**
     * A fresh collection's name.
     */
    protected function freshName(): string
    {
        return 'suite'.bin2hex(random_bytes(6));
    }

    /**
     * A fresh collection: a searched title, a searched list of tags, and conditions on whether it is
     * published, its rank and its audience.
     */
    protected function collection(): SearchCollection
    {
        return new SearchCollection($this->freshName(), [
            SearchField::searchedText('title'),
            new SearchField('tags', SearchFieldType::TextList, true, true, false),
            SearchField::condition('published', SearchFieldType::Boolean),
            SearchField::condition('rank', SearchFieldType::Integer),
            SearchField::condition('audience', SearchFieldType::TextList),
        ]);
    }

    /**
     * A fresh collection, fitted.
     *
     * @param  SearchEngine  $engine  The engine.
     */
    protected function fitted(SearchEngine $engine): SearchCollection
    {
        $collection = $this->collection();
        $this->assertSame(SearchConfigureResult::Made, $engine->configure($collection), 'A fresh collection is made.');

        return $collection;
    }

    /**
     * A document.
     *
     * @param  string  $id  Its id.
     * @param  array<string, string|int|bool|list<string>>  $fields  Its values.
     */
    protected function document(string $id, array $fields): SearchDocument
    {
        return new SearchDocument($id, $fields);
    }

    /**
     * An ask of the title and the tags.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  string  $words  The words.
     * @param  list<SearchCondition>  $conditions  Its conditions.
     * @param  int  $limit  The most to answer.
     * @param  int  $offset  The place to start from.
     */
    protected function ask(SearchCollection $collection, string $words, array $conditions = [], int $limit = 20, int $offset = 0): SearchQuery
    {
        $weights = [new SearchWeight('title', 2)];
        if ($collection->field('tags') !== null) {
            $weights[] = new SearchWeight('tags', 1);
        }

        return new SearchQuery($collection, $words, $weights, $conditions, $limit, $offset);
    }

    /**
     * What one ask found, which must be found.
     *
     * @param  SearchEngine  $engine  The engine.
     * @param  SearchQuery  $ask  The ask.
     */
    protected function found(SearchEngine $engine, SearchQuery $ask): SearchFound
    {
        $answers = $engine->search([$ask]);
        $this->assertIsArray($answers, 'An ask is answered.');
        $this->assertCount(1, $answers, 'One ask has one answer.');

        return $this->asFound($answers[0]);
    }

    /**
     * An answer that must be found.
     *
     * @param  SearchFound|Refusal  $answer  The answer.
     */
    private function asFound(SearchFound|Refusal $answer): SearchFound
    {
        $this->assertInstanceOf(SearchFound::class, $answer, $answer instanceof Refusal ? 'The ask was refused: '.$answer->devMessage : '');

        return $answer;
    }

    /**
     * The ids found, best first.
     *
     * @param  SearchFound  $found  What was found.
     * @return list<string>
     */
    private function ids(SearchFound $found): array
    {
        return $found->ids();
    }

    /**
     * Ids in byte order, for answers whose order the suite does not hold.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<string>
     */
    private function sorted(array $ids): array
    {
        usort($ids, strcmp(...));

        return $ids;
    }

    /**
     * Every id a collection holds, in order.
     *
     * @param  SearchEngine  $engine  The engine.
     * @param  SearchCollection  $collection  The collection.
     * @return list<string>
     */
    private function heldIds(SearchEngine $engine, SearchCollection $collection): array
    {
        $held = $engine->list($collection, null, 1000);
        $this->assertIsArray($held, 'What is held is listed.');

        return array_map(static fn (SearchHeld $one): string => $one->id, $held);
    }

    /**
     * Assert a write wrote every document.
     *
     * @param  SearchWriteResult|Refusal  $written  What the write answered.
     */
    private function assertWritten(SearchWriteResult|Refusal $written): void
    {
        $this->assertInstanceOf(SearchWriteResult::class, $written, $written instanceof Refusal ? 'The write was refused: '.$written->devMessage : '');
        $this->assertSame([], $written->refused, 'Every document was written.');
    }
}
