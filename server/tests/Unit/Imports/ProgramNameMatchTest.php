<?php

declare(strict_types=1);

namespace Tests\Unit\Imports;

use App\Support\Imports\ProgramNameMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Sessions\FakeProgramRepository;

/**
 * The rule that finds the program an imported session's title names (docs/design.md MIG-6): only the whole
 * title matches a program, compared normalized, among the programs in use alone; where it matches none, its
 * parts between separators are held to the same names, and the programs they hold are told apart from a match.
 * Two names are the same words where their words as compared are the same in any order (MIG-2).
 */
final class ProgramNameMatchTest extends TestCase
{
    /**
     * Each case: the programs in use, the session's title, the names of the programs its whole title matches,
     * and the names of those a part of it holds where the whole matches none.
     *
     * @return array<string, array{0: list<string>, 1: string, 2: list<string>, 3: list<string>}>
     */
    public static function cases(): array
    {
        return [
            'case' => [['Laser Engraver Orientation'], 'laser engraver orientation', ['Laser Engraver Orientation'], []],
            'spaces' => [['Laser Engraver Orientation'], '  Laser  Engraver   Orientation ', ['Laser Engraver Orientation'], []],
            'a hyphen with no space' => [['Laser Engraver Orientation'], 'Laser-Engraver Orientation', ['Laser Engraver Orientation'], []],
            'other punctuation' => [['Laser Engraver Orientation'], 'LASER ENGRAVER, ORIENTATION!', ['Laser Engraver Orientation'], []],
            'a part after a dash' => [['Laser Engraver Orientation'], 'Laser Engraver Orientation - November', [], ['Laser Engraver Orientation']],
            'a part after a colon' => [['Intro to Brazing'], 'Members Only: Intro to Brazing', [], ['Intro to Brazing']],
            'a part in a parenthesis' => [['Intro to Brazing'], 'Advanced Joining (Prerequisite: Intro to Brazing)', [], ['Intro to Brazing']],
            'parts of two programs' => [['Intro to Brazing', 'Shop Safety'], 'Intro to Brazing | Shop Safety', [], ['Intro to Brazing', 'Shop Safety']],
            'an apostrophe' => [['Beginners Lathe'], "Beginner\u{2019}s Lathe", ['Beginners Lathe'], []],
            'an ampersand' => [['Wood and Metal Shop Safety'], 'Wood & Metal Shop Safety', ['Wood and Metal Shop Safety'], []],
            'more words' => [['3D Printing'], '3D Printing 101', [], []],
            'the whole name first' => [['Intro to Brazing', 'Intro to Brazing 2'], 'Intro to Brazing', ['Intro to Brazing'], []],
            'two of one name' => [['CNC Router Basics', 'cnc router basics'], 'CNC Router Basics', ['CNC Router Basics', 'cnc router basics'], []],
        ];
    }

    /**
     * @param  list<string>  $programs  The names of the programs in use.
     * @param  string  $title  The session's title.
     * @param  list<string>  $whole  The names of the programs its whole title matches.
     * @param  list<string>  $inParts  The names of the programs a part of it holds.
     */
    #[DataProvider('cases')]
    public function test_a_title_matches_the_programs_the_rule_finds(array $programs, string $title, array $whole, array $inParts): void
    {
        $book = new FakeProgramRepository;
        foreach ($programs as $name) {
            $book->add($name);
        }

        $match = (new ProgramNameMatch($book))->of($title);

        $this->assertSame([$whole, $inParts], [array_values($match['whole']), array_values($match['inParts'])]);
    }

    public function test_each_title_of_many_is_matched_by_its_key(): void
    {
        $book = new FakeProgramRepository;
        $book->add('Intro to Brazing');

        $matches = (new ProgramNameMatch($book))->ofEach(['ev-1' => 'intro to brazing', 'ev-2' => 'Intro to Brazing: Evening', 'ev-3' => null]);

        $this->assertSame([['Intro to Brazing'], [], []], array_map(static fn (array $match): array => array_values($match['whole']), array_values($matches)));
        $this->assertSame(['Intro to Brazing'], array_values($matches['ev-2']['inParts']));
    }

    public function test_a_retired_program_alone_of_that_name_matches_none(): void
    {
        $book = new FakeProgramRepository;
        $book->add('Intro to Brazing', retired: true);

        $this->assertSame(['whole' => [], 'inParts' => []], (new ProgramNameMatch($book))->of('Intro to Brazing'));
    }

    public function test_a_program_whose_name_normalizes_to_nothing_matches_nothing(): void
    {
        $book = new FakeProgramRepository;
        $book->add(' - ');
        $book->add('!!!');

        $this->assertSame(['whole' => [], 'inParts' => []], (new ProgramNameMatch($book))->of('!!!'));
        $this->assertSame(['whole' => [], 'inParts' => []], (new ProgramNameMatch($book))->of('Open Shop - !!!'));
    }

    /**
     * Each case: two names, and whether they are the same words.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function wordCases(): array
    {
        return [
            'a group name joined by a dash against a reordered title' => ['Orientation - Drill Press', 'Drill Press Orientation', true],
            'case and punctuation' => ['METAL SHOP: Welding!', 'welding metal shop', true],
            'a word more' => ['Wood Shop - Saw Stop', 'Saw Stop Sign-Off', false],
            'a near miss by one word' => ['Orientation - Drill Press', 'Laser Engraver Orientation', false],
            'a word twice on one side' => ['Laser Laser Orientation', 'Laser Orientation', false],
            'nothing' => [' - ', '!!!', false],
        ];
    }

    #[DataProvider('wordCases')]
    public function test_two_names_are_the_same_words_in_any_order(string $a, string $b, bool $same): void
    {
        $this->assertSame($same, ProgramNameMatch::sameWords($a, $b));
    }
}
