<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Enums\StatementKind;
use App\Enums\WriteVerb;
use App\Support\Audit\StatementTargets;
use App\Support\Audit\WriteTarget;

/**
 * Reads the text of a statement sent to PostgreSQL and says what it writes, for the write guard.
 *
 * A read is decided on the text alone, before anything else: a text that begins with SELECT and holds
 * none of the words that can write (INSERT, UPDATE, DELETE, MERGE, TRUNCATE, COPY, INTO, DO, CALL,
 * EXECUTE) and no `;` is a read, after one anchored match and one search. Every other text is taken
 * apart: comments and string literals (plain, escape and dollar-quoted) are set aside, so a word inside
 * them is never read as SQL; the text is split into statements at each `;`; and each statement is
 * searched for every place a table is written: INSERT INTO, UPDATE (not FOR UPDATE, DO UPDATE SET or
 * THEN UPDATE SET), DELETE FROM, MERGE INTO, TRUNCATE with its list, COPY ... FROM, and SELECT ... INTO.
 * So a write inside a WITH, an EXPLAIN ANALYZE or a PREPARE is found too.
 *
 * It fails closed. A statement it cannot read is opaque: DO, CALL and EXECUTE, whose writes the text
 * does not show; a first word it does not know; a write whose table it cannot name; an unterminated
 * literal or comment. A function called from a SELECT that writes is the one write it cannot see.
 *
 * What it has read is kept by text, up to a thousand texts, since the query builder sends the same few
 * texts again and again.
 */
final class StatementClassifier
{
    /** A text that may be a read: it begins with SELECT. */
    private const string READ_START = '/^\s*select\b/i';

    /** A word or mark that may mean a write, or a second statement. */
    private const string MAY_WRITE = '/\b(?:insert|update|delete|merge|truncate|copy|into|do|call|execute)\b|;/i';

    /** The first words of a statement that reads or writes rows. */
    private const array DATA_WORDS = ['select', 'with', 'insert', 'update', 'delete', 'merge', 'values', 'table', 'explain', 'copy', 'truncate', 'prepare'];

    /** The first words of a statement that writes, which must name at least one table. */
    private const array WRITE_WORDS = ['insert', 'update', 'delete', 'merge', 'truncate'];

    /** The first words of a statement that changes no row. */
    private const array CONTROL_WORDS = ['begin', 'start', 'commit', 'end', 'rollback', 'abort', 'savepoint', 'release', 'set', 'reset', 'show', 'lock', 'listen', 'unlisten', 'notify', 'discard', 'deallocate', 'checkpoint', 'load'];

    /** The first words of a statement that changes the schema. */
    private const array SCHEMA_WORDS = ['create', 'alter', 'drop', 'comment', 'grant', 'revoke', 'reindex', 'vacuum', 'analyze', 'analyse', 'cluster', 'refresh', 'security', 'import', 'reassign'];

    /** The words before UPDATE that make it a row lock or an action of another statement, not a statement. */
    private const array NOT_AN_UPDATE_AFTER = ['for', 'key', 'do', 'then'];

    /** How many texts are kept. */
    private const int KEPT = 1000;

    /** @var array<string, StatementTargets> What each text kept was found to do. */
    private array $known = [];

    /**
     * What a text does.
     *
     * @param  string  $sql  The text as it is sent, one statement or several.
     */
    public function classify(string $sql): StatementTargets
    {
        if (preg_match(self::READ_START, $sql) === 1 && preg_match(self::MAY_WRITE, $sql) !== 1) {
            return new StatementTargets(StatementKind::Read);
        }
        if (isset($this->known[$sql])) {
            return $this->known[$sql];
        }
        if (count($this->known) >= self::KEPT) {
            $this->known = [];
        }

        return $this->known[$sql] = $this->analyse($sql);
    }

    /**
     * Take a text apart and classify each of its statements.
     *
     * @param  string  $sql  The text.
     */
    private function analyse(string $sql): StatementTargets
    {
        $tokens = $this->tokens($sql);
        if ($tokens === null) {
            return new StatementTargets(StatementKind::Opaque);
        }
        $statements = [[]];
        foreach ($tokens as $token) {
            if ($token === [';', ';']) {
                $statements[] = [];
            } else {
                $statements[count($statements) - 1][] = $token;
            }
        }

        $kinds = [];
        $targets = [];
        foreach ($statements as $statement) {
            if ($statement === []) {
                continue;
            }
            $found = $this->statement($statement);
            $kinds[] = $found->kind;
            array_push($targets, ...$found->targets);
        }
        if (in_array(StatementKind::Opaque, $kinds, true)) {
            return new StatementTargets(StatementKind::Opaque);
        }
        if ($targets !== []) {
            return new StatementTargets(StatementKind::Write, $targets);
        }
        foreach ([StatementKind::Schema, StatementKind::Control] as $kind) {
            if (in_array($kind, $kinds, true)) {
                return new StatementTargets($kind);
            }
        }

        return new StatementTargets(StatementKind::Read);
    }

    /**
     * Classify one statement.
     *
     * @param  non-empty-list<array{0: string, 1: string}>  $tokens  Its tokens.
     */
    private function statement(array $tokens): StatementTargets
    {
        [$type, $first] = $tokens[0];
        if ($type === 'punct' && $first === '(') {
            $first = 'select';
        } elseif ($type !== 'word') {
            return new StatementTargets(StatementKind::Opaque);
        }
        if (in_array($first, self::CONTROL_WORDS, true)) {
            return new StatementTargets(StatementKind::Control);
        }
        if (in_array($first, self::SCHEMA_WORDS, true)) {
            return new StatementTargets(StatementKind::Schema);
        }
        if (! in_array($first, self::DATA_WORDS, true)) {
            return new StatementTargets(StatementKind::Opaque);
        }
        $targets = $this->writeTargets($tokens);
        if ($targets === null || ($targets === [] && in_array($first, self::WRITE_WORDS, true))) {
            return new StatementTargets(StatementKind::Opaque);
        }

        return $targets === [] ? new StatementTargets(StatementKind::Read) : new StatementTargets(StatementKind::Write, $targets);
    }

    /**
     * Every table a statement writes.
     *
     * @param  list<array{0: string, 1: string}>  $tokens  The statement's tokens.
     * @return ?list<WriteTarget> Null when a write's table cannot be named.
     */
    private function writeTargets(array $tokens): ?array
    {
        $targets = [];
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            if ($tokens[$index][0] !== 'word') {
                continue;
            }
            $word = $tokens[$index][1];
            $next = $tokens[$index + 1][1] ?? '';
            $previous = $index > 0 ? $tokens[$index - 1][1] : '';
            $found = match (true) {
                $word === 'insert' && $next === 'into' => [$this->tableAt($tokens, $index + 2), WriteVerb::Insert],
                $word === 'merge' && $next === 'into' => [$this->tableAt($tokens, $index + 2), WriteVerb::Merge],
                $word === 'delete' && $next === 'from' => [$this->tableAt($tokens, $index + 2), WriteVerb::Delete],
                $word === 'update' && $next !== 'set' && ! in_array($previous, self::NOT_AN_UPDATE_AFTER, true) => [$this->tableAt($tokens, $index + 1), WriteVerb::Update],
                $word === 'into' && ! in_array($previous, ['insert', 'merge'], true) => [$this->tableAt($tokens, $index + 1, ['temporary', 'temp', 'unlogged', 'table']), WriteVerb::Insert],
                default => null,
            };
            if ($found !== null) {
                if ($found[0] === null) {
                    return null;
                }
                $targets[] = new WriteTarget($found[0][0], $found[1]);

                continue;
            }
            // COPY and TRUNCATE are statements of their own, never part of another.
            if ($word === 'truncate' && $index === 0) {
                $truncated = $this->truncated($tokens, $index + 1);
                if ($truncated === null) {
                    return null;
                }
                array_push($targets, ...$truncated);
            } elseif ($word === 'copy' && $index === 0 && $next !== '(') {
                $copied = $this->copiedInto($tokens, $index + 1);
                if ($copied === false) {
                    return null;
                }
                if ($copied !== null) {
                    $targets[] = $copied;
                }
            }
        }

        return $targets;
    }

    /**
     * The table named at a position, past ONLY and any words given, and the position after it.
     *
     * @param  list<array{0: string, 1: string}>  $tokens  The statement's tokens.
     * @param  int  $index  Where the name should start.
     * @param  list<string>  $skipped  Words that may come first.
     * @return ?array{0: string, 1: int} The unqualified name and the next position; null when no name is there.
     */
    private function tableAt(array $tokens, int $index, array $skipped = []): ?array
    {
        while (isset($tokens[$index]) && $tokens[$index][0] === 'word' && in_array($tokens[$index][1], ['only', ...$skipped], true)) {
            $index++;
        }
        $name = null;
        while (isset($tokens[$index]) && in_array($tokens[$index][0], ['word', 'ident'], true)) {
            $name = $tokens[$index][1];
            if (($tokens[$index + 1] ?? null) !== ['punct', '.']) {
                return [$name, $index + 1];
            }
            $index += 2;
        }

        return null;
    }

    /**
     * The tables of a TRUNCATE's list.
     *
     * @param  list<array{0: string, 1: string}>  $tokens  The statement's tokens.
     * @param  int  $index  The position after TRUNCATE.
     * @return ?list<WriteTarget> Null when a name cannot be read.
     */
    private function truncated(array $tokens, int $index): ?array
    {
        $targets = [];
        do {
            $found = $this->tableAt($tokens, $index, $targets === [] ? ['table'] : []);
            if ($found === null) {
                return null;
            }
            $targets[] = new WriteTarget($found[0], WriteVerb::Truncate);
            $index = $found[1];
            if (($tokens[$index][1] ?? '') === '*') {
                $index++;
            }
            $more = ($tokens[$index][1] ?? '') === ',';
            $index++;
        } while ($more);

        return $targets;
    }

    /**
     * The table a COPY fills, when it copies from a source into a table.
     *
     * @param  list<array{0: string, 1: string}>  $tokens  The statement's tokens.
     * @param  int  $index  The position after COPY.
     * @return WriteTarget|false|null The table filled; null for a COPY ... TO, which reads; false when it cannot be read.
     */
    private function copiedInto(array $tokens, int $index): WriteTarget|false|null
    {
        $found = $this->tableAt($tokens, $index);
        if ($found === null) {
            return false;
        }
        $position = $found[1];
        if (($tokens[$position][1] ?? '') === '(') {
            while (isset($tokens[$position]) && $tokens[$position][1] !== ')') {
                $position++;
            }
            $position++;
        }

        return match ($tokens[$position][1] ?? '') {
            'from' => new WriteTarget($found[0], WriteVerb::Insert),
            'to' => null,
            default => false,
        };
    }

    /**
     * The text as tokens: words lower-cased, quoted names as written, punctuation, and literals in place
     * of their contents. Comments are dropped.
     *
     * @param  string  $sql  The text.
     * @return ?list<array{0: string, 1: string}> Null when a literal, a quoted name or a comment is not closed.
     */
    private function tokens(string $sql): ?array
    {
        $tokens = [];
        $length = strlen($sql);
        $position = 0;
        while ($position < $length) {
            $character = $sql[$position];
            $pair = substr($sql, $position, 2);
            if (ctype_space($character)) {
                $position++;
            } elseif ($pair === '--') {
                $end = strpos($sql, "\n", $position);
                $position = $end === false ? $length : $end + 1;
            } elseif ($pair === '/*') {
                $position = $this->afterBlockComment($sql, $position);
                if ($position === null) {
                    return null;
                }
            } elseif ($character === "'") {
                $position = $this->afterQuoted($sql, $position, "'", false);
                if ($position === null) {
                    return null;
                }
                $tokens[] = ['literal', "''"];
            } elseif ($character === '"') {
                $end = $this->afterQuoted($sql, $position, '"', false);
                if ($end === null) {
                    return null;
                }
                $tokens[] = ['ident', str_replace('""', '"', substr($sql, $position + 1, $end - $position - 2))];
                $position = $end;
            } elseif ($character === '$') {
                if (preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $match, 0, $position) === 1) {
                    $end = strpos($sql, $match[0], $position + strlen($match[0]));
                    if ($end === false) {
                        return null;
                    }
                    $position = $end + strlen($match[0]);
                    $tokens[] = ['literal', '$$'];
                } else {
                    $position += 1 + strspn($sql, '0123456789', $position + 1);
                    $tokens[] = ['literal', '$'];
                }
            } elseif (preg_match('/\G[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*/', $sql, $match, 0, $position) === 1) {
                $position += strlen($match[0]);
                if (($sql[$position] ?? '') === "'") {
                    $position = $this->afterQuoted($sql, $position, "'", strtolower($match[0]) === 'e');
                    if ($position === null) {
                        return null;
                    }
                    $tokens[] = ['literal', "''"];
                } else {
                    $tokens[] = ['word', strtolower($match[0])];
                }
            } elseif (preg_match('/\G[0-9]+(?:\.[0-9]*)?(?:[eE][+-]?[0-9]+)?/', $sql, $match, 0, $position) === 1) {
                $position += strlen($match[0]);
                $tokens[] = ['literal', '0'];
            } elseif (in_array($character, [';', '(', ')', ',', '.', '*'], true)) {
                $tokens[] = [$character === ';' ? ';' : 'punct', $character];
                $position++;
            } else {
                $tokens[] = ['other', $character];
                $position++;
            }
        }

        return $tokens;
    }

    /**
     * The position after a quoted literal or name that starts at a position.
     *
     * @param  string  $sql  The text.
     * @param  int  $position  Where the opening quote is.
     * @param  string  $quote  The quote character.
     * @param  bool  $backslashEscapes  Whether a backslash escapes the next character, as in E'...'.
     * @return ?int Null when it is not closed.
     */
    private function afterQuoted(string $sql, int $position, string $quote, bool $backslashEscapes): ?int
    {
        $length = strlen($sql);
        for ($index = $position + 1; $index < $length; $index++) {
            if ($backslashEscapes && $sql[$index] === '\\') {
                $index++;
            } elseif ($sql[$index] === $quote) {
                if (($sql[$index + 1] ?? '') !== $quote) {
                    return $index + 1;
                }
                $index++;
            }
        }

        return null;
    }

    /**
     * The position after a block comment, which may nest.
     *
     * @param  string  $sql  The text.
     * @param  int  $position  Where it opens.
     * @return ?int Null when it is not closed.
     */
    private function afterBlockComment(string $sql, int $position): ?int
    {
        $depth = 0;
        $length = strlen($sql);
        while ($position < $length) {
            $pair = substr($sql, $position, 2);
            if ($pair === '/*') {
                $depth++;
                $position += 2;
            } elseif ($pair === '*/') {
                $depth--;
                $position += 2;
                if ($depth === 0) {
                    return $position;
                }
            } else {
                $position++;
            }
        }

        return null;
    }
}
