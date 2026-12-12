<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ViewMarkup;
use Tests\Support\ViewParts;
use Tests\TestCase;

/**
 * A write is answered through FormOutcome, once, where the person is looking (docs/codingStandards.md,
 * Pages: every write that succeeds is answered the same way). Every route that is not a read is walked,
 * and its controller is read, comments removed, for each rule:
 * - `answer`: it, or a service its constructor takes, names FormOutcome, or it carries `#[RespondsWith]`;
 * - `redirect`: it builds no redirect of its own (a RedirectResponse, the helpers redirect(), back() and
 *   to_route(), the facade Redirect or the Redirector), unless it carries `#[RespondsWith]`, whose page
 *   may be reached by one;
 * - `abort`: it calls no abort(), abort_if() or abort_unless(), and throws no error of HTTP;
 * - `flash`: it flashes nothing to the session.
 * And every class of the frontend is read for the rule `feedback`: no class but FormOutcome writes
 * AdminFeedback (its done(), refused(), sentBack() or keep()), and the dialog that confirms it is the
 * person (Reauthentications), which FormOutcome hands a refusal that asks for it, and whose own answers
 * are that dialog's (PageReason::ConfirmItIsYou). A route Laravel registers for every method
 * only to send the browser to another address writes nothing, and is not walked.
 *
 * Each outcome is held to its shape where it is written, in every class of the frontend:
 * - `done()`: its words are one short line, the thing then what happened, two to four words, the first
 *   capitalised, no full stop, and the last a past participle of {@see LAST_WORDS} ("Item saved"). The
 *   words are read where they are written: a string, a constant, either side of a condition (`?:`, `??`,
 *   `match`), a variable given one of these in the same method, or a method that returns one of these,
 *   on an interface each class that implements it. A method that hands one of its own parameters to
 *   `done()` as the words passes them on, and the words are read where that method is called. Where a
 *   parameter takes either the words or a refusal, a refusal made there (`new`, or by RefusalsForPeople)
 *   is no words. Words built from a record's name, or any other way the check cannot read, fail.
 * - `shown()`: it carries no notice (FormOutcome::shown() writes no AdminFeedback, which the rule
 *   `feedback` and the unit test of FormOutcome hold), and each part it names, read as the words are, is
 *   an id some view draws as a part and some press names in its target, so the parts drawn again are
 *   those of a press, one of them holding the control pressed and showing the result.
 * - A refusal is `role="alert"`, beside its field or inside its part, and stays: the kit's refusal draws
 *   it, which ShellNoticesTest holds.
 * Which outcome a write gives follows rule 1, and the review reads it: a switch, a mark, an Add or a
 * Remove on a card are `shown()`; a Save, a send, a refund and a run started are `done()`; a Create
 * that leads to the new record's page and a Delete that leads to the list are a page under
 * `#[RespondsWith]`, with nothing said.
 *
 * It holds a rule over the whole code, so it is in the group rules, which `mh test rules` runs before
 * every change is landed.
 */
#[Group('rules')]
final class WriteAnswersTest extends TestCase
{
    /**
     * The words a done line may end with, each the past participle of an act of the button table or of
     * a record's own verb. It grows only with the button table.
     */
    private const array LAST_WORDS = [
        'accepted', 'acknowledged', 'added', 'applied', 'approved', 'assigned', 'canceled', 'changed', 'charged', 'cleared',
        'closed', 'confirmed', 'connected', 'corrected', 'created', 'declined', 'deleted', 'ended', 'excused', 'given',
        'granted', 'held', 'joined', 'kept', 'left', 'linked', 'lifted', 'locked', 'marked', 'merged', 'moved',
        'ordered', 'paid', 'passed', 'paused', 'published', 'recorded', 'refunded', 'released', 'removed',
        'renamed', 'reopened', 'resumed', 'revoked', 'saved', 'scheduled', 'sent', 'set', 'settled', 'shared',
        'signed', 'started', 'stopped', 'suspended', 'taken', 'unlinked', 'unlocked', 'uploaded', 'voided',
        'waived', 'withdrawn',
    ];

    /** The methods of AdminFeedback that write. */
    private const string WRITES = '(?:done|refused|sentBack|keep)';

    /** The outcomes whose argument is read, each with the place of that argument. */
    private const array SEEDS = [
        'done' => [FormOutcome::class.'::done' => 2],
        'shown' => [FormOutcome::class.'::shown' => 2],
    ];

    /** @var array<string, array{tokens: list<\PhpToken>, uses: array<string, string>, types: array<string, string>, properties: array<string, string>, constants: array<string, list<\PhpToken>>, methods: array<string, array{from: int, to: int, parameters: list<string>}>}> The classes read, by their names: the types of their parameters and variables apart from those of their properties. */
    private array $classes = [];

    public function test_every_write_is_answered_through_form_outcome(): void
    {
        $found = $this->walk();

        $this->assertGreaterThan(300, count($this->writeControllers()), 'Every route that is not a read is walked.');
        $this->assertSame([], array_filter($found), 'Each of these breaks the rule it is listed under: answer through FormOutcome.');
    }

    public function test_every_done_line_is_one_short_line_the_thing_then_what_happened(): void
    {
        $this->readApp();
        [$checked, $faults] = $this->outcomes('done', fn (string $words): ?string => $this->doneFault($words));

        $this->assertGreaterThan(200, $checked, 'Every done line of the frontend is read.');
        $this->assertSame([], $faults, 'Each of these done lines is not one short line, the thing then what happened, as "Item saved".');
    }

    public function test_every_shown_answer_names_a_part_that_a_press_redraws(): void
    {
        $this->readApp();
        $targets = [];
        $parts = [];
        foreach (ViewMarkup::views(resource_path('views')) as $source) {
            $targets = [...$targets, ...ViewParts::targetsNamed($source)];
            $parts = [...$parts, ...ViewParts::partsDrawn($source)];
        }
        $targets = array_flip($targets);
        $parts = array_flip($parts);
        $judge = static function (string $named) use ($parts, $targets): ?string {
            $ids = preg_split('/\s+/', trim($named), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $missing = array_filter($ids, static fn (string $id): bool => ! isset($parts[$id], $targets[$id]));

            return $ids !== [] && $missing === [] ? null : 'no view draws each of these as a part and names it in a press\'s target';
        };
        [$checked, $faults] = $this->outcomes('shown', $judge);

        $this->assertGreaterThan(30, $checked, 'Every shown answer of the frontend is read.');
        $this->assertSame([], $faults, 'Each of these shown answers names no part that holds the control pressed.');
    }

    public function test_the_check_finds_a_write_answered_by_hand_and_passes_one_through_form_outcome(): void
    {
        $byHand = <<<'PHP'
            <?php
            /** Answered through FormOutcome, the comment says, which is not read. */
            final readonly class AddPicture
            {
                public function __construct(private AdminFeedback $feedback, private Pictures $pictures) {}

                public function __invoke(Request $request): RedirectResponse
                {
                    if ($request->input('picture') === null) {
                        abort(404);
                    }
                    $this->feedback->done('Picture added');
                    $request->session()->flash('_old_input', []);

                    return new RedirectResponse('/back', 303);
                }
            }
            PHP;
        $service = <<<'PHP'
            <?php
            final readonly class Pictures
            {
                public function __construct(private FormOutcome $outcome) {}
            }
            PHP;
        $throughOutcome = <<<'PHP'
            <?php
            final readonly class RemovePicture
            {
                public function __construct(private FormOutcome $outcome) {}

                public function __invoke(Request $request): RedirectResponse
                {
                    return $this->outcome->shown($request, '/back', 'itemPictures');
                }
            }
            PHP;
        $page = <<<'PHP'
            <?php
            #[RespondsWith(PageReason::ShownOnce)]
            final readonly class ReplaceKey
            {
                public function __invoke(Request $request): RedirectResponse
                {
                    return redirect('/shown');
                }
            }
            PHP;

        $this->assertSame(['answer', 'redirect', 'abort', 'flash'], $this->faults($this->code($byHand), []));
        $this->assertSame(['redirect', 'abort', 'flash'], $this->faults($this->code($byHand), [$this->code($service)]), 'A service the constructor takes that names FormOutcome is the one path.');
        $this->assertSame([], $this->faults($this->code($throughOutcome), []));
        $this->assertSame([], $this->faults($this->code($page), []), 'A write that says why it answers with a page may be sent there.');
        $this->assertTrue($this->writesFeedback($this->code($byHand)));
        $this->assertFalse($this->writesFeedback($this->code('<?php $notice = app(AdminFeedback::class)->notice();')), 'Reading what was kept is not writing it.');
        $this->assertTrue($this->writesFeedback($this->code('<?php app(\App\Services\Admin\AdminFeedback::class)->refused($refusal);')));
    }

    public function test_the_check_reads_the_words_where_they_are_written_and_finds_words_it_cannot_read(): void
    {
        $this->readSource('Sample\\Saves', <<<'PHP'
            <?php
            namespace Sample;
            final readonly class Saves
            {
                private const string SAVED = 'Item saved';
                public function __construct(private \App\Services\Admin\FormOutcome $outcome) {}
                public function save(Request $request, bool $first): RedirectResponse
                {
                    $said = $first ? 'Picture added' : self::SAVED;

                    return match (true) {
                        $first => $this->outcome->done($request, '/back', $said),
                        default => $this->outcome->done($request, '/back', Words::sent($first) ?? 'Nothing changed'),
                    };
                }
                public function name(Request $request, Item $item): RedirectResponse
                {
                    return $this->outcome->done($request, '/back', $item->name.' was saved.');
                }
                public function stop(Request $request): RedirectResponse
                {
                    return $this->outcome->done($request, '/back', 'The send was stopped.');
                }
                public function on(Request $request, string $words): RedirectResponse
                {
                    return $this->outcome->done($request, '/back', $words);
                }
                public function onward(Request $request): RedirectResponse
                {
                    return $this->on($request, 'Message sent');
                }
            }
            PHP);
        $this->readSource('Sample\\Words', <<<'PHP'
            <?php
            namespace Sample;
            final class Words
            {
                public static function sent(bool $first): string
                {
                    return $first ? 'Message sent' : 'Reminder sent';
                }
            }
            PHP);

        [$checked, $faults] = $this->outcomes('done', fn (string $words): ?string => $this->doneFault($words));

        $this->assertSame(8, $checked, 'Each place the words are written is read: both sides of each condition, the variable, the method, and the words passed on.');
        $this->assertCount(2, $faults, implode("\n", $faults));
        $this->assertStringContainsString('cannot be read', $faults[0], 'Words built from a record are refused.');
        $this->assertStringContainsString('The send was stopped.', $faults[1], 'A sentence is not a done line.');
    }

    /**
     * Read each place an outcome's argument is written, and judge each value.
     *
     * @param  'done'|'shown'  $outcome  The outcome.
     * @param  callable(string): ?string  $judge  What is wrong with a value; null for nothing.
     * @return array{int, list<string>} How many values were read, and each fault found.
     */
    private function outcomes(string $outcome, callable $judge): array
    {
        $takes = self::SEEDS[$outcome];
        do {
            $before = count($takes);
            foreach ($this->calls($takes) as [$class, $method, $argument]) {
                $parameter = $this->passedOn($class, $method, $argument);
                if ($parameter !== null && $method !== null) {
                    $takes[$class.'::'.$method] = $parameter;
                }
            }
        } while (count($takes) > $before);
        $checked = 0;
        $faults = [];
        foreach ($this->calls($takes) as [$class, $method, $argument, $line]) {
            if ($this->passedOn($class, $method, $argument) !== null) {
                continue;
            }
            foreach ($this->values($class, $method, $argument, 0) as $value) {
                $checked++;
                $fault = $value === null ? 'the words cannot be read: write them as a string or a constant' : $judge($value);
                if ($fault !== null) {
                    $faults[] = "{$class} line {$line}: ".($value === null ? '' : "\"{$value}\": ").$fault;
                }
            }
        }

        return [$checked, $faults];
    }

    /**
     * What is wrong with a done line; null where it is of the shape.
     *
     * @param  string  $words  The line.
     */
    private function doneFault(string $words): ?string
    {
        if (preg_match('/^[A-Z][\w\'-]*(?: [\w\'-]+){1,3}$/', $words) !== 1) {
            return 'two to four words, the first capitalised, and no full stop';
        }
        $each = explode(' ', $words);

        return in_array(end($each), self::LAST_WORDS, true) ? null : 'the last word is what happened, one of LAST_WORDS';
    }

    /**
     * Every call of a method that takes the argument read, in every class read: its class, the method it
     * stands in, the tokens of the argument, and its line.
     *
     * @param  array<string, int>  $takes  The methods, as Class::method, with the place of their argument.
     * @return list<array{string, ?string, list<\PhpToken>, int}>
     */
    private function calls(array $takes): array
    {
        $found = [];
        foreach ($this->classes as $class => $read) {
            $tokens = $read['tokens'];
            foreach ($tokens as $at => $token) {
                if (! $token->is(T_STRING) || ($tokens[$at + 1]->text ?? '') !== '(' || ! in_array($tokens[$at - 1]->text ?? '', ['->', '?->', '::'], true)) {
                    continue;
                }
                $receiver = $this->receiver($class, $at - 1);
                $place = $receiver === null ? null : ($takes[$receiver.'::'.$token->text] ?? null);
                if ($place === null) {
                    continue;
                }
                $arguments = $this->split($tokens, $at + 1);
                if (isset($arguments[$place])) {
                    $found[] = [$class, $this->methodAt($class, $at), $arguments[$place], $token->line];
                }
            }
        }

        return $found;
    }

    /**
     * The class a call is made on, where the check can tell: `$this`, a property or a variable the class
     * names with its type, or a class named before `::`.
     *
     * @param  string  $class  The class read.
     * @param  int  $arrow  The place of the `->` or `::` before the method's name.
     */
    private function receiver(string $class, int $arrow): ?string
    {
        $tokens = $this->classes[$class]['tokens'];
        $before = $tokens[$arrow - 1] ?? null;
        if ($before === null) {
            return null;
        }
        if ($tokens[$arrow]->text === '::') {
            return in_array($before->text, ['self', 'static'], true) ? $class : $this->named($class, $before->text);
        }
        if ($before->is(T_VARIABLE)) {
            return $before->text === '$this' ? $class : ($this->classes[$class]['types'][$before->text] ?? null);
        }
        if ($before->is(T_STRING) && ($tokens[$arrow - 2]->text ?? '') === '->' && ($tokens[$arrow - 3]->text ?? '') === '$this') {
            return $this->classes[$class]['properties']['$'.$before->text] ?? null;
        }

        return null;
    }

    /**
     * Where an argument is one of the method's own parameters, as it stands, that parameter's place: the
     * method passes on what its caller gives it.
     *
     * @param  string  $class  The class read.
     * @param  ?string  $method  The method the call stands in.
     * @param  list<\PhpToken>  $argument  The argument's tokens.
     */
    private function passedOn(string $class, ?string $method, array $argument): ?int
    {
        if ($method === null || count($argument) !== 1 || ! $argument[0]->is(T_VARIABLE)) {
            return null;
        }
        $place = array_search($argument[0]->text, $this->classes[$class]['methods'][$method]['parameters'], true);

        return is_int($place) ? $place : null;
    }

    /**
     * The values an expression may take, where the check can read them; null for each place it cannot.
     *
     * @param  string  $class  The class it stands in.
     * @param  ?string  $method  The method it stands in.
     * @param  list<\PhpToken>  $tokens  The expression.
     * @param  int  $depth  How deep the reading has gone, so a method that calls itself ends.
     * @return list<?string>
     */
    private function values(string $class, ?string $method, array $tokens, int $depth): array
    {
        while (count($tokens) > 2 && $tokens[0]->text === '(' && $this->closing($tokens, 0) === count($tokens) - 1) {
            $tokens = array_slice($tokens, 1, -1);
        }
        if ($tokens === [] || $depth > 8) {
            return [null];
        }
        $question = $this->topLevel($tokens, ['?']);
        if ($question !== null) {
            $colon = $this->ternaryColon($tokens, $question);
            if ($colon === null) {
                return [null];
            }
            $then = array_slice($tokens, $question + 1, $colon - $question - 1);

            return [...$this->values($class, $method, $then === [] ? array_slice($tokens, 0, $question) : $then, $depth), ...$this->values($class, $method, array_slice($tokens, $colon + 1), $depth)];
        }
        $coalesce = $this->topLevel($tokens, ['??']);
        if ($coalesce !== null) {
            return [...$this->values($class, $method, array_slice($tokens, 0, $coalesce), $depth), ...$this->values($class, $method, array_slice($tokens, $coalesce + 1), $depth)];
        }
        if ($tokens[0]->is(T_MATCH)) {
            $values = [];
            foreach ($this->split($tokens, $this->closing($tokens, 1) + 1) as $arm) {
                $arrow = $this->topLevel($arm, ['=>']);
                if ($arrow !== null) {
                    $values = [...$values, ...$this->values($class, $method, array_slice($arm, $arrow + 1), $depth)];
                }
            }

            return $values;
        }
        if (count($tokens) === 1 && $tokens[0]->is(T_CONSTANT_ENCAPSED_STRING)) {
            return [$this->literal($tokens[0]->text)];
        }
        if (count($tokens) === 3 && $tokens[1]->text === '::' && $tokens[2]->is(T_STRING)) {
            return $this->constant(in_array($tokens[0]->text, ['self', 'static'], true) ? $class : $this->named($class, $tokens[0]->text), $tokens[2]->text, $depth);
        }
        if (count($tokens) === 1 && $tokens[0]->is(T_VARIABLE) && $method !== null) {
            return $this->assigned($class, $method, $tokens[0]->text, $depth);
        }
        if ($tokens[0]->is(T_NEW)) {
            return [];
        }
        $call = count($tokens) >= 4 && $tokens[count($tokens) - 1]->text === ')' ? $this->callOf($class, $tokens) : null;
        if ($call !== null) {
            [$owner, $name] = $call;
            if ($owner === RefusalsForPeople::class) {
                return [];
            }
            $values = [];
            foreach ($this->implementing($owner) as $each) {
                $values = [...$values, ...(isset($this->classes[$each]['methods'][$name]) ? $this->returned($each, $name, $depth + 1) : [null])];
            }

            return $values === [] ? [null] : $values;
        }

        return [null];
    }

    /**
     * The class and the method a call is made on, where the expression is one call whose receiver the
     * check can tell: `$this`, `self`, a class by its name, a variable or a property the class names with
     * its type.
     *
     * @param  string  $class  The class it stands in.
     * @param  list<\PhpToken>  $tokens  The expression.
     * @return ?array{string, string}
     */
    private function callOf(string $class, array $tokens): ?array
    {
        $open = null;
        foreach ($tokens as $at => $token) {
            if ($token->text === '(') {
                $open = $at;

                break;
            }
        }
        if ($open === null || $open < 3 || $this->closing($tokens, $open) !== count($tokens) - 1 || ! $tokens[$open - 1]->is(T_STRING) || ! in_array($tokens[$open - 2]->text, ['->', '?->', '::'], true)) {
            return null;
        }
        $receiver = array_map(static fn (\PhpToken $token): string => $token->text, array_slice($tokens, 0, $open - 2));
        $types = $this->classes[$class]['types'];
        $owner = match (true) {
            $receiver === ['$this'], $receiver === ['self'], $receiver === ['static'] => $class,
            count($receiver) === 1 && $tokens[$open - 2]->text === '::' => $this->named($class, $receiver[0]),
            count($receiver) === 1 => $types[$receiver[0]] ?? null,
            count($receiver) === 3 && $receiver[0] === '$this' && $receiver[1] === '->' => $this->classes[$class]['properties']['$'.$receiver[2]] ?? null,
            default => null,
        };

        return $owner === null ? null : [$owner, $tokens[$open - 1]->text];
    }

    /**
     * The classes read that a call on a type may reach: the type itself, or each class that implements it
     * where it is an interface.
     *
     * @param  string  $type  The type.
     * @return list<string>
     */
    private function implementing(string $type): array
    {
        if (! interface_exists($type)) {
            return isset($this->classes[$type]) ? [$type] : [];
        }
        $found = [];
        foreach (array_keys($this->classes) as $each) {
            if (class_exists($each) && in_array($type, class_implements($each) ?: [], true)) {
                $found[] = $each;
            }
        }

        return $found;
    }

    /**
     * The value of a class's constant: as PHP knows it, or, for a class PHP cannot load, as the class writes it.
     *
     * @param  ?string  $class  The class.
     * @param  string  $name  The constant's name.
     * @param  int  $depth  How deep the reading has gone.
     * @return list<?string>
     */
    private function constant(?string $class, string $name, int $depth): array
    {
        if ($class === null) {
            return [null];
        }
        $whole = $class.'::'.$name;
        if (defined($whole)) {
            return [is_string(constant($whole)) ? constant($whole) : null];
        }

        return isset($this->classes[$class]['constants'][$name]) ? $this->values($class, null, $this->classes[$class]['constants'][$name], $depth + 1) : [null];
    }

    /**
     * The values a variable is given in a method, each where the check can read it.
     *
     * @param  string  $class  The class.
     * @param  string  $method  The method.
     * @param  string  $variable  The variable, with its `$`.
     * @param  int  $depth  How deep the reading has gone.
     * @return list<?string>
     */
    private function assigned(string $class, string $method, string $variable, int $depth): array
    {
        $values = [];
        $found = $this->statements($class, $method, static fn (array $tokens, int $at): bool => $tokens[$at]->text === $variable && ($tokens[$at + 1]->text ?? '') === '=' && ! in_array($tokens[$at - 1]->text ?? '', ['->', '::'], true), 2);
        foreach ($found as $expression) {
            $values = [...$values, ...$this->values($class, $method, $expression, $depth + 1)];
        }

        return $found === [] ? [null] : $values;
    }

    /**
     * The values a method returns, each where the check can read it. A variable returned at once where it is
     * found to be a refusal (`if ($x instanceof ShownRefusal) { return $x; }`) is no words.
     *
     * @param  string  $class  The class.
     * @param  string  $method  The method.
     * @param  int  $depth  How deep the reading has gone.
     * @return list<?string>
     */
    private function returned(string $class, string $method, int $depth): array
    {
        $values = [];
        $guarded = static fn (array $tokens, int $at): bool => ($tokens[$at + 1] ?? null)?->is(T_VARIABLE) === true && ($tokens[$at + 2]->text ?? '') === ';'
            && ($tokens[$at - 1]->text ?? '') === '{' && ($tokens[$at - 2]->text ?? '') === ')' && in_array($tokens[$at - 3]->text ?? '', ['ShownRefusal', 'Refusal'], true)
            && ($tokens[$at - 4] ?? null)?->is(T_INSTANCEOF) === true && ($tokens[$at - 5]->text ?? '') === $tokens[$at + 1]->text;
        $found = $this->statements($class, $method, static fn (array $tokens, int $at): bool => $tokens[$at]->is(T_RETURN) && ! $guarded($tokens, $at), 1);
        foreach ($found as $expression) {
            $values = [...$values, ...$this->values($class, $method, $expression, $depth)];
        }

        return $found === [] ? [null] : $values;
    }

    /**
     * The expressions of a method's statements that begin as a test says, each up to its `;`.
     *
     * @param  string  $class  The class.
     * @param  string  $method  The method.
     * @param  callable(list<\PhpToken>, int): bool  $begins  Whether a statement begins at a place.
     * @param  int  $skip  The tokens before the expression, as `return` or `$name =`.
     * @return list<list<\PhpToken>>
     */
    private function statements(string $class, string $method, callable $begins, int $skip): array
    {
        $tokens = $this->classes[$class]['tokens'];
        $range = $this->classes[$class]['methods'][$method];
        $found = [];
        for ($at = $range['from']; $at < $range['to']; $at++) {
            if ($begins($tokens, $at)) {
                $end = $at + $skip;
                while ($end < $range['to'] && $tokens[$end]->text !== ';') {
                    $end = in_array($tokens[$end]->text, ['(', '[', '{'], true) ? $this->closing($tokens, $end) + 1 : $end + 1;
                }
                $found[] = array_slice($tokens, $at + $skip, $end - $at - $skip);
            }
        }

        return $found;
    }

    /**
     * The value of a string as written in PHP, single or double quoted with nothing put in it.
     *
     * @param  string  $written  The string's token.
     */
    private function literal(string $written): string
    {
        $inner = substr($written, 1, -1);

        return $written[0] === "'" ? str_replace(['\\\'', '\\\\'], ['\'', '\\'], $inner) : stripcslashes($inner);
    }

    /**
     * The place of the first of these tokens at the top level of an expression; null for none.
     *
     * @param  list<\PhpToken>  $tokens  The expression.
     * @param  list<string>  $texts  The tokens looked for.
     */
    private function topLevel(array $tokens, array $texts): ?int
    {
        $depth = 0;
        foreach ($tokens as $at => $token) {
            if (in_array($token->text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($token->text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($depth === 0 && in_array($token->text, $texts, true)) {
                return $at;
            }
        }

        return null;
    }

    /**
     * The `:` that closes a ternary's `?`, past the ternaries nested in its middle; null for none.
     *
     * @param  list<\PhpToken>  $tokens  The expression.
     * @param  int  $question  The place of the `?`.
     */
    private function ternaryColon(array $tokens, int $question): ?int
    {
        $depth = 0;
        $open = 0;
        for ($at = $question + 1, $count = count($tokens); $at < $count; $at++) {
            $text = $tokens[$at]->text;
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($depth === 0 && $text === '?') {
                $open++;
            } elseif ($depth === 0 && $text === ':') {
                if ($open === 0) {
                    return $at;
                }
                $open--;
            }
        }

        return null;
    }

    /**
     * The place of the bracket that closes the one at a place.
     *
     * @param  list<\PhpToken>  $tokens  The tokens.
     * @param  int  $open  The place of the opening bracket.
     */
    private function closing(array $tokens, int $open): int
    {
        $depth = 0;
        for ($at = $open, $count = count($tokens); $at < $count; $at++) {
            if (in_array($tokens[$at]->text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($tokens[$at]->text, [')', ']', '}'], true)) {
                $depth--;
                if ($depth === 0) {
                    return $at;
                }
            }
        }

        return count($tokens);
    }

    /**
     * The parts between a bracket and the one that closes it, split at its commas.
     *
     * @param  list<\PhpToken>  $tokens  The tokens.
     * @param  int  $open  The place of the opening bracket.
     * @return list<list<\PhpToken>>
     */
    private function split(array $tokens, int $open): array
    {
        $close = $this->closing($tokens, $open);
        $parts = [];
        $part = [];
        $depth = 0;
        for ($at = $open + 1; $at < $close; $at++) {
            $text = $tokens[$at]->text;
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            }
            if ($depth === 0 && $text === ',') {
                $parts[] = $part;
                $part = [];

                continue;
            }
            $part[] = $tokens[$at];
        }
        if ($part !== []) {
            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * The method of a class a place stands in; null for none.
     *
     * @param  string  $class  The class.
     * @param  int  $at  The place.
     */
    private function methodAt(string $class, int $at): ?string
    {
        foreach ($this->classes[$class]['methods'] as $name => $range) {
            if ($at > $range['from'] && $at < $range['to']) {
                return $name;
            }
        }

        return null;
    }

    /**
     * A class's whole name, as a class names it: by its imports, whole, or in its own namespace.
     *
     * @param  string  $class  The class that names it.
     * @param  string  $name  The name as written.
     */
    private function named(string $class, string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $first = explode('\\', $name)[0];
        $uses = $this->classes[$class]['uses'];
        if (isset($uses[$first])) {
            return $uses[$first].substr($name, strlen($first));
        }
        $namespace = substr($class, 0, (int) strrpos($class, '\\'));

        return ($namespace === '' ? '' : $namespace.'\\').$name;
    }

    /**
     * Read every class of the frontend but the API's client.
     */
    private function readApp(): void
    {
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.php') && ! str_starts_with($file->getPathname(), app_path('ApiClient'))) {
                $this->readSource('App\\'.str_replace('/', '\\', substr($file->getPathname(), strlen(app_path()) + 1, -4)), (string) file_get_contents($file->getPathname()));
            }
        }
    }

    /**
     * Read one class: its tokens but its comments and white space, its imports, the types it names its
     * properties, parameters and variables with, its constants, and its methods with their parameters.
     *
     * @param  string  $class  Its whole name.
     * @param  string  $php  Its source.
     */
    private function readSource(string $class, string $php): void
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($php), static fn (\PhpToken $token): bool => ! $token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG])));
        $this->classes[$class] = ['tokens' => $tokens, 'uses' => [], 'types' => [], 'properties' => [], 'constants' => [], 'methods' => []];
        $depth = 0;
        foreach ($tokens as $at => $token) {
            if ($token->is(T_USE) && $depth === 0 && ($tokens[$at + 1] ?? null)?->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING])) {
                $whole = ltrim($tokens[$at + 1]->text, '\\');
                $alias = ($tokens[$at + 2]->text ?? '') === 'as' ? $tokens[$at + 3]->text : substr((string) strrchr('\\'.$whole, '\\'), 1);
                $this->classes[$class]['uses'][$alias] = $whole;
            }
            $depth += match ($token->text) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };
        }
        foreach ($tokens as $at => $token) {
            if ($token->is(T_VARIABLE) && ($tokens[$at - 1] ?? null)?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && ! in_array($tokens[$at - 1]->text, ['self', 'static'], true)) {
                $property = ($tokens[$at - 2] ?? null)?->is([T_PRIVATE, T_PROTECTED, T_PUBLIC, T_READONLY]) === true;
                $this->classes[$class][$property ? 'properties' : 'types'][$token->text] = $this->named($class, $tokens[$at - 1]->text);
            }
            if ($token->is(T_CONST)) {
                $equals = $at + 1;
                while (isset($tokens[$equals]) && $tokens[$equals]->text !== '=') {
                    $equals++;
                }
                $end = $equals + 1;
                while (isset($tokens[$end]) && $tokens[$end]->text !== ';') {
                    $end = in_array($tokens[$end]->text, ['(', '[', '{'], true) ? $this->closing($tokens, $end) + 1 : $end + 1;
                }
                $this->classes[$class]['constants'][$tokens[$equals - 1]->text] = array_slice($tokens, $equals + 1, $end - $equals - 1);
            }
            if ($token->is(T_FUNCTION) && ($tokens[$at + 1] ?? null)?->is(T_STRING) && ($tokens[$at + 2]->text ?? '') === '(') {
                $parameters = [];
                foreach ($this->split($tokens, $at + 2) as $parameter) {
                    foreach ($parameter as $part) {
                        if ($part->is(T_VARIABLE)) {
                            $parameters[] = $part->text;

                            break;
                        }
                    }
                }
                $open = $this->closing($tokens, $at + 2);
                while (isset($tokens[$open]) && ! in_array($tokens[$open]->text, ['{', ';'], true)) {
                    $open++;
                }
                $this->classes[$class]['methods'][$tokens[$at + 1]->text] = ['from' => $open, 'to' => ($tokens[$open]->text ?? '') === '{' ? $this->closing($tokens, $open) : $open, 'parameters' => $parameters];
            }
        }
    }

    /**
     * The names that break each rule, each list in order.
     *
     * @return array<string, list<string>>
     */
    private function walk(): array
    {
        $found = ['answer' => [], 'redirect' => [], 'abort' => [], 'flash' => [], 'feedback' => []];
        foreach ($this->writeControllers() as $class) {
            $reflection = new \ReflectionClass($class);
            $dependencies = [];
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                $taken = $type instanceof \ReflectionNamedType ? $type->getName() : '';
                if (str_starts_with($taken, 'App\\') && ! str_starts_with($taken, 'App\\ApiClient\\') && class_exists($taken)) {
                    $dependencies[] = $this->code((string) file_get_contents((string) (new \ReflectionClass($taken))->getFileName()));
                }
            }
            foreach ($this->faults($this->code((string) file_get_contents((string) $reflection->getFileName())), $dependencies) as $rule) {
                $found[$rule][] = substr($class, strlen('App\\Http\\Controllers\\'));
            }
        }
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $name = str_replace('/', '\\', substr($file->getPathname(), strlen(app_path()) + 1, -4));
            if (! str_starts_with($name, 'ApiClient\\') && ! in_array('App\\'.$name, [FormOutcome::class, AdminFeedback::class, Reauthentications::class], true) && $this->writesFeedback($this->code((string) file_get_contents($file->getPathname())))) {
                $found['feedback'][] = $name;
            }
        }
        foreach ($found as $rule => $names) {
            sort($names);
            $found[$rule] = $names;
        }

        return $found;
    }

    /**
     * The controllers of the routes that are not reads, each once.
     *
     * @return list<class-string>
     */
    private function writeControllers(): array
    {
        $controllers = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            if (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) === []) {
                continue;
            }
            $class = $route->getControllerClass();
            if ($class !== null && ltrim($class, '\\') === RedirectController::class) {
                continue;
            }
            if ($class === null || ! class_exists($class)) {
                $this->fail("The write {$route->uri()} has a controller of its own.");
            }
            $controllers[$class] = true;
        }

        return array_keys($controllers);
    }

    /**
     * The rules a controller breaks, in the order of the walk.
     *
     * @param  string  $code  The controller's code, as {@see code()} gives it.
     * @param  list<string>  $dependencies  The code of each class of the frontend its constructor takes.
     * @return list<string>
     */
    private function faults(string $code, array $dependencies): array
    {
        $page = preg_match('/#\[ \\\\?(?:App\\\\Support\\\\Admin\\\\)?RespondsWith \(/', $code) === 1;
        $named = static fn (string $code): bool => preg_match('/(?<![\w\\\\])(?:\\\\?App\\\\Services\\\\Admin\\\\)?FormOutcome\b/', $code) === 1;
        $called = '(?<!-> )(?<!\?-> )(?<!:: )(?<!function )';
        $faults = [];
        if (! $page && ! $named($code) && array_filter($dependencies, $named) === []) {
            $faults[] = 'answer';
        }
        if (! $page && preg_match('/new [\w\\\\]*RedirectResponse\b|'.$called.'\b(?:redirect|back|to_route) \(|\bRedirect ::|[\w\\\\]*\bRedirector\b/', $code) === 1) {
            $faults[] = 'redirect';
        }
        if (preg_match('/'.$called.'\babort(?:_if|_unless)? \(|throw new [\w\\\\]*HttpException\b/', $code) === 1) {
            $faults[] = 'abort';
        }
        if (preg_match('/-> (?:flash|flashOnly|flashExcept|flashInput|reflash|withInput|withErrors) \(/', $code) === 1) {
            $faults[] = 'flash';
        }

        return $faults;
    }

    /**
     * Whether a class writes AdminFeedback: calls a method that writes on a value it takes as one, or on
     * one the container gives it.
     *
     * @param  string  $code  The class's code, as {@see code()} gives it.
     */
    private function writesFeedback(string $code): bool
    {
        preg_match_all('/\bAdminFeedback \$(\w+)/', $code, $held);
        foreach ($held[1] as $name) {
            if (preg_match('/\$(?:this -> )?'.$name.' -> '.self::WRITES.' \(/', $code) === 1) {
                return true;
            }
        }

        return preg_match('/\b(?:app|resolve) \( [\w\\\\]*AdminFeedback :: class \) -> '.self::WRITES.' \(/', $code) === 1;
    }

    /**
     * A PHP source as the rules read it: its tokens but its comments and its white space, one space
     * between each two.
     *
     * @param  string  $php  The source.
     */
    private function code(string $php): string
    {
        $tokens = array_filter(\PhpToken::tokenize($php), static fn (\PhpToken $token): bool => ! $token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG]));

        return implode(' ', array_map(static fn (\PhpToken $token): string => $token->text, $tokens));
    }
}
