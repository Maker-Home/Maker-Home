<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * The tables a migration touches, read from its file's text (docs/design.md OPS-5), so `mh update` can
 * say what its migrations change before it applies them. It reads the code as tokens and runs nothing,
 * since the front runs without Laravel and without a database.
 *
 * A table is read where the file names it: the first argument of `Schema::create`, `Schema::table`,
 * `Schema::drop` and `Schema::dropIfExists` and of a query's `table`, both names of `Schema::rename`,
 * and, in the SQL the file hands to `statement`, `unprepared`, `update`, `insert`, `delete` or
 * `affectingStatement`, the table named by `CREATE TABLE`, `DROP TABLE`, `ALTER TABLE`,
 * `CREATE INDEX ... ON`, `UPDATE ... SET`, `INSERT INTO` and `DELETE FROM`. A name is read where it is
 * a literal string, a constant of the file's class set to one, a variable last set to one, or the
 * variable of a `foreach` over a literal list or such a constant, which stands for each of its strings.
 * A name worked out any other way is not read, nor is a table a service the migration calls touches.
 */
final class MigrationTables
{
    /** The `Schema` methods whose first argument is a table it changes. */
    private const array SCHEMA_METHODS = ['create', 'table', 'drop', 'dropIfExists', 'rename'];

    /** The methods that run SQL written out in the migration. */
    private const array SQL_METHODS = ['statement', 'unprepared', 'update', 'insert', 'delete', 'affectingStatement'];

    /** A table's name in SQL: quoted or not, its schema left out. */
    private const string NAME = '(?:"?[A-Za-z_][A-Za-z0-9_]*"?\.)?"?([A-Za-z_][A-Za-z0-9_]*)"?';

    /** Where SQL names a table it changes, each with the name as its one group. */
    private const array SQL_PATTERNS = [
        '/\bCREATE\s+(?:UNLOGGED\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?'.self::NAME.'/i',
        '/\bDROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?'.self::NAME.'/i',
        '/\bALTER\s+TABLE\s+(?:IF\s+EXISTS\s+)?(?:ONLY\s+)?'.self::NAME.'/i',
        '/\bCREATE\s+(?:UNIQUE\s+)?INDEX\s+(?:CONCURRENTLY\s+)?(?:IF\s+NOT\s+EXISTS\s+)?(?:"?[A-Za-z_][A-Za-z0-9_]*"?\s+)?ON\s+(?:ONLY\s+)?'.self::NAME.'/i',
        '/\bUPDATE\s+(?:ONLY\s+)?'.self::NAME.'\s+(?:(?:AS\s+)?[A-Za-z_][A-Za-z0-9_]*\s+)?SET\b/i',
        '/\bINSERT\s+INTO\s+'.self::NAME.'/i',
        '/\bDELETE\s+FROM\s+(?:ONLY\s+)?'.self::NAME.'/i',
    ];

    /** What stands in the SQL text where a value it cannot read parts two pieces, so no name runs across it. */
    private const string GAP = "\0";

    /** How a variable the reader knows stands in the SQL text, by its place in the list of them, so a pattern can name it. */
    private const string STAND_IN = 'mhStandIn%dx';

    /** @var list<\PhpToken> The file's tokens, with no whitespace or comment. */
    private array $tokens;

    /** @var array<string, list<string>> What each constant of the file names, by its name. */
    private array $constants = [];

    /** @var array<string, array{keys: list<string>, values: list<string>}> Each constant set to a literal list, its keys and values, by its name. */
    private array $constantLists = [];

    /** @var array<string, list<string>> What each variable last set names, by its name with its `$`. */
    private array $variables = [];

    /**
     * @param  string  $source  The migration file's PHP.
     */
    private function __construct(string $source)
    {
        $this->tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
    }

    /**
     * The tables a migration's source touches, each once, in the order the file first names it.
     *
     * @param  string  $source  The migration file's PHP.
     * @return list<string> Empty where none is read.
     */
    public static function in(string $source): array
    {
        return (new self($source))->read();
    }

    /**
     * Walk the tokens once: learn each constant and variable as it is set, and read each call that names
     * a table.
     *
     * @return list<string>
     */
    private function read(): array
    {
        $tables = [];
        foreach ($this->tokens as $at => $token) {
            $next = $this->tokens[$at + 1]->text ?? '';
            if ($token->is(T_CONST)) {
                $this->learnConstant($at);
            } elseif ($token->is(T_VARIABLE) && $next === '=') {
                $this->variables[$token->text] = $this->strings($at + 2, [';']) ?? [];
            } elseif ($token->is(T_FOREACH)) {
                $this->learnLoop($at);
            } elseif ($token->is(T_STRING) && $next === '(' && isset($this->tokens[$at - 1])) {
                array_push($tables, ...$this->called($at));
            }
        }

        return array_values(array_unique(array_filter($tables, static fn (string $table): bool => $table !== '')));
    }

    /**
     * The tables a call names, where it is one of those the reader reads.
     *
     * @param  int  $at  Where the method's name is.
     * @return list<string>
     */
    private function called(int $at): array
    {
        $method = $this->tokens[$at]->text;
        $before = $this->tokens[$at - 1];
        $static = $before->is(T_DOUBLE_COLON);
        $onSchema = $static && ($this->tokens[$at - 2]->text ?? '') === 'Schema';
        if ($onSchema && in_array($method, self::SCHEMA_METHODS, true)) {
            $arguments = $this->arguments($at + 1);

            return array_merge(...array_slice($arguments, 0, $method === 'rename' ? 2 : 1));
        }
        if (! $onSchema && ($static || $before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]))) {
            if ($method === 'table') {
                return $this->arguments($at + 1)[0] ?? [];
            }
            if (in_array($method, self::SQL_METHODS, true)) {
                return $this->inSql($at + 1);
            }
        }

        return [];
    }

    /**
     * Learn a constant the class sets to a string or a list of them: `const string TABLE = 'people';`.
     *
     * @param  int  $at  Where `const` is.
     */
    private function learnConstant(int $at): void
    {
        $name = $at + 1;
        while (isset($this->tokens[$name + 1]) && $this->tokens[$name + 1]->text !== '=') {
            $name++;
        }
        if (! isset($this->tokens[$name + 2])) {
            return;
        }
        $constant = $this->tokens[$name]->text;
        if ($this->tokens[$name + 2]->text === '[') {
            $this->constantLists[$constant] = $this->literalList($name + 2);
            $this->constants[$constant] = $this->constantLists[$constant]['values'];

            return;
        }
        $this->constants[$constant] = $this->strings($name + 2, [';']) ?? [];
    }

    /**
     * Learn the variable of a `foreach` over a literal list, or a constant set to one: its values, or its
     * keys where the loop takes them.
     *
     * @param  int  $at  Where `foreach` is.
     */
    private function learnLoop(int $at): void
    {
        $as = $at + 2;
        $depth = 0;
        for (; isset($this->tokens[$as]) && ! ($depth === 0 && $this->tokens[$as]->is(T_AS)); $as++) {
            $depth += match ($this->tokens[$as]->text) {
                '(', '[' => 1,
                ')', ']' => -1,
                default => 0,
            };
        }
        $over = $this->listAt($at + 2);
        $first = $this->tokens[$as + 1] ?? null;
        if ($over === null || $first === null || ! $first->is(T_VARIABLE)) {
            return;
        }
        $keyed = ($this->tokens[$as + 2]->text ?? '') === '=>';
        $this->variables[$first->text] = $keyed ? $over['keys'] : $over['values'];
        $value = $keyed ? ($this->tokens[$as + 3] ?? null) : null;
        if ($value !== null && $value->is(T_VARIABLE)) {
            $this->variables[$value->text] = $over['values'];
        }
    }

    /**
     * The strings of a literal list, or of a constant the file set to one, that starts at a token: its
     * keys and its values, each a string where it is one.
     *
     * @param  int  $at  Where the list, or `self`, starts.
     * @return ?array{keys: list<string>, values: list<string>} Null where it is neither.
     */
    private function listAt(int $at): ?array
    {
        if (($this->tokens[$at]->text ?? '') === 'self' && ($this->tokens[$at + 1] ?? null)?->is(T_DOUBLE_COLON)) {
            return $this->constantLists[$this->tokens[$at + 2]->text ?? ''] ?? null;
        }
        if (($this->tokens[$at]->text ?? '') !== '[') {
            return null;
        }

        return $this->literalList($at);
    }

    /**
     * The keys and the values of a literal list that opens at a token, each a string where it is a literal
     * one; a value that is a list of its own counts as none.
     *
     * @param  int  $open  Where its `[` is.
     * @return array{keys: list<string>, values: list<string>}
     */
    private function literalList(int $open): array
    {
        $keys = [];
        $values = [];
        $depth = 0;
        $item = [];
        for ($at = $open; isset($this->tokens[$at]); $at++) {
            $text = $this->tokens[$at]->text;
            if (in_array($text, ['[', '('], true)) {
                $depth++;
                if ($depth === 1) {
                    continue;
                }
            } elseif (in_array($text, [']', ')'], true)) {
                $depth--;
            }
            if ($depth === 0 || ($depth === 1 && $text === ',')) {
                $arrow = array_search('=>', array_map(static fn (\PhpToken $token): string => $token->text, $item), true);
                $value = $arrow === false ? $item : array_slice($item, $arrow + 1);
                if ($arrow !== false && count($key = array_slice($item, 0, $arrow)) === 1 && $key[0]->is(T_CONSTANT_ENCAPSED_STRING)) {
                    $keys[] = self::unquoted($key[0]->text);
                }
                if (count($value) === 1 && $value[0]->is(T_CONSTANT_ENCAPSED_STRING)) {
                    $values[] = self::unquoted($value[0]->text);
                }
                $item = [];
                if ($depth === 0) {
                    break;
                }

                continue;
            }
            $item[] = $this->tokens[$at];
        }

        return ['keys' => $keys, 'values' => $values];
    }

    /**
     * What an expression that ends at one of the given tokens names, where it is one the reader knows: a
     * literal string, a constant of the class or a variable it knows.
     *
     * @param  int  $at  Where the expression starts.
     * @param  list<string>  $ends  The tokens that end it.
     * @return ?list<string> Null where it is not one the reader knows.
     */
    private function strings(int $at, array $ends): ?array
    {
        $token = $this->tokens[$at] ?? null;
        if ($token === null) {
            return null;
        }
        $last = $this->tokens[$at + 1]->text ?? '';
        if ($token->is(T_CONSTANT_ENCAPSED_STRING) && in_array($last, $ends, true)) {
            return [self::unquoted($token->text)];
        }
        if ($token->is(T_VARIABLE) && in_array($last, $ends, true)) {
            return $this->variables[$token->text] ?? null;
        }
        if ($token->text === 'self' && ($this->tokens[$at + 1] ?? null)?->is(T_DOUBLE_COLON) && in_array($this->tokens[$at + 3]->text ?? '', $ends, true)) {
            return $this->constants[$this->tokens[$at + 2]->text ?? ''] ?? null;
        }

        return null;
    }

    /**
     * What each argument of a call names, where it is one the reader knows; an empty list where not.
     *
     * @param  int  $open  Where the call's opening parenthesis is.
     * @return list<list<string>>
     */
    private function arguments(int $open): array
    {
        $arguments = [];
        $start = $open + 1;
        $depth = 0;
        for ($at = $open; isset($this->tokens[$at]); $at++) {
            $text = $this->tokens[$at]->text;
            if (in_array($text, ['(', '[', '{'], true) || $this->tokens[$at]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            }
            if ($depth === 0 || ($depth === 1 && $text === ',')) {
                $arguments[] = $this->strings($start, [',', ')']) ?? [];
                $start = $at + 1;
                if ($depth === 0) {
                    break;
                }
            }
        }

        return $arguments;
    }

    /**
     * The tables the SQL of a call names where it changes them, in the order it names them.
     *
     * @param  int  $open  Where the call's opening parenthesis is.
     * @return list<string>
     */
    private function inSql(int $open): array
    {
        [$sql, $standIns] = $this->sqlText($open);
        $found = [];
        foreach (self::SQL_PATTERNS as $pattern) {
            if (preg_match_all($pattern, $sql, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[1] as [$name, $offset]) {
                    $found[$offset] = $standIns[$name] ?? [$name];
                }
            }
        }
        ksort($found);

        return array_merge(...array_values($found));
    }

    /**
     * The text of the strings written inside a call, in order: a variable the reader knows stands in it by
     * a name a pattern can read, and anything else it cannot read parts the text with {@see GAP}.
     *
     * @param  int  $open  Where the call's opening parenthesis is.
     * @return array{0: string, 1: array<string, list<string>>} The text, and what each stand-in names.
     */
    private function sqlText(int $open): array
    {
        $sql = '';
        $standIns = [];
        $depth = 0;
        for ($at = $open; isset($this->tokens[$at]); $at++) {
            $token = $this->tokens[$at];
            if ($token->text === '(') {
                $depth++;
            } elseif ($token->text === ')' && --$depth === 0) {
                break;
            }
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $sql .= self::unquoted($token->text);
            } elseif ($token->is(T_ENCAPSED_AND_WHITESPACE)) {
                $sql .= $token->text;
            } elseif ($token->is(T_VARIABLE) && isset($this->variables[$token->text])) {
                $standIn = sprintf(self::STAND_IN, count($standIns));
                $standIns[$standIn] = $this->variables[$token->text];
                $sql .= $standIn;
            } elseif (! $token->is([T_START_HEREDOC, T_END_HEREDOC, T_CURLY_OPEN]) && ! in_array($token->text, ['"', '.', '}'], true)) {
                $sql .= self::GAP;
            }
        }

        return [$sql, $standIns];
    }

    /**
     * A literal string's text, its quotes taken off and its escaped quotes and backslashes read.
     *
     * @param  string  $literal  The literal as written, quotes and all.
     */
    private static function unquoted(string $literal): string
    {
        $inner = substr($literal, 1, -1);

        return $literal[0] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $inner) : stripcslashes($inner);
    }
}
