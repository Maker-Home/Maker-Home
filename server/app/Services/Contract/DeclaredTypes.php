<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Support\Contract\DocType;

/**
 * Reads the types a doc comment declares where PHP's own types cannot say enough: the items of a list
 * (`@param list<BlockedAddress> $items`) and the items of a page (`@return Page<BlockedAddress>|Refusal`),
 * and the description beside a parameter. A class name in a doc comment is resolved as PHP resolves one
 * in that file: through its `use` imports, else in its namespace.
 *
 * The grammar is small on purpose: names, `?`, `|`, and angle brackets with commas. Anything else is not
 * a declaration the generator reads.
 */
final class DeclaredTypes
{
    /** @var array<string, array{namespace: string, imports: array<string, string>}> File to its namespace and imports. */
    private array $files = [];

    /**
     * The type and description a function's doc comment gives one parameter.
     *
     * @param  \ReflectionFunctionAbstract  $function  The function.
     * @param  string  $parameter  The parameter's name, without `$`.
     * @return ?array{type: string, description: string} Null when no `@param` line names it.
     */
    public function parameter(\ReflectionFunctionAbstract $function, string $parameter): ?array
    {
        foreach ($this->tags((string) $function->getDocComment(), 'param') as $text) {
            [$type, $rest] = $this->splitType($text);
            if (preg_match('/^(?:\.\.\.)?\$'.preg_quote($parameter, '/').'\b\s*(.*)$/s', $rest, $match) === 1) {
                return ['type' => $type, 'description' => trim($match[1])];
            }
        }

        return null;
    }

    /**
     * The type a function's doc comment gives its return.
     *
     * @param  \ReflectionFunctionAbstract  $function  The function.
     */
    public function returned(\ReflectionFunctionAbstract $function): ?string
    {
        foreach ($this->tags((string) $function->getDocComment(), 'return') as $text) {
            return $this->splitType($text)[0];
        }

        return null;
    }

    /**
     * The type and description a property's own doc comment gives it (`@var`).
     *
     * @param  \ReflectionProperty  $property  The property.
     * @return ?array{type: string, description: string}
     */
    public function property(\ReflectionProperty $property): ?array
    {
        foreach ($this->tags((string) $property->getDocComment(), 'var') as $text) {
            [$type, $rest] = $this->splitType($text);

            return ['type' => $type, 'description' => trim((string) preg_replace('/^\$\w+\s*/', '', $rest))];
        }

        return null;
    }

    /**
     * Whether a property's own doc comment (`@var`) lets it hold null: the type an answer holds for a
     * field whose PHP type may be null for another reason, as a field read alone is in a row. A property
     * with no `@var`, or one whose type cannot be read, holds null as its PHP type says.
     *
     * @param  \ReflectionProperty  $property  The property.
     */
    public function allowsNull(\ReflectionProperty $property): bool
    {
        $doc = $this->property($property);
        if ($doc === null) {
            return (bool) $property->getType()?->allowsNull();
        }
        try {
            $union = $this->parse($doc['type'], $property->getDeclaringClass());
        } catch (\InvalidArgumentException) {
            return (bool) $property->getType()?->allowsNull();
        }
        foreach ($union as $type) {
            if ($type->name === 'null') {
                return true;
            }
        }

        return false;
    }

    /**
     * The summary of an operation: the first sentence of its controller's header, up to a colon if it
     * has one, without its full stop.
     *
     * @param  \ReflectionClass<covariant object>  $class  The controller.
     */
    public function summary(\ReflectionClass $class): ?string
    {
        return $this->operationText($class)[0];
    }

    /**
     * The description of an operation: the rest of its controller's header after the summary, what
     * followed the first sentence's colon first, its paragraphs kept apart by a blank line. Null where
     * the header is one sentence with no colon.
     *
     * @param  \ReflectionClass<covariant object>  $class  The controller.
     */
    public function description(\ReflectionClass $class): ?string
    {
        return $this->operationText($class)[1];
    }

    /**
     * The first sentence of a class's doc comment, as it is written: the description of the schema a
     * resource class is.
     *
     * @param  \ReflectionClass<covariant object>  $class  The class.
     */
    public function firstSentence(\ReflectionClass $class): ?string
    {
        $paragraphs = $this->paragraphs((string) $class->getDocComment());
        if ($paragraphs === []) {
            return null;
        }

        return self::splitSentence($paragraphs[0])[0];
    }

    /**
     * The first paragraph of a class's doc comment: the description of the schema an enum is, above the
     * lines that say what each value means.
     *
     * @param  \ReflectionClass<covariant object>  $class  The class.
     */
    public function firstParagraph(\ReflectionClass $class): ?string
    {
        return $this->paragraphs((string) $class->getDocComment())[0] ?? null;
    }

    /**
     * An operation's summary and description, from its controller's header.
     *
     * @param  \ReflectionClass<covariant object>  $class  The controller.
     * @return array{0: ?string, 1: ?string}
     */
    private function operationText(\ReflectionClass $class): array
    {
        $paragraphs = $this->paragraphs((string) $class->getDocComment());
        if ($paragraphs === []) {
            return [null, null];
        }
        [$sentence, $rest] = self::splitSentence(array_shift($paragraphs));
        $colon = strpos($sentence, ': ');
        $first = [];
        if ($colon !== false) {
            $first[] = ucfirst(substr($sentence, $colon + 2));
            $sentence = substr($sentence, 0, $colon);
        }
        if ($rest !== '') {
            $first[] = $rest;
        }
        if ($first !== []) {
            array_unshift($paragraphs, implode(' ', $first));
        }

        return [rtrim($sentence, '.'), $paragraphs === [] ? null : implode("\n\n", $paragraphs)];
    }

    /**
     * A paragraph's first sentence, and the rest of it.
     *
     * @param  string  $paragraph  The paragraph.
     * @return array{0: string, 1: string}
     */
    private static function splitSentence(string $paragraph): array
    {
        if (preg_match('/^(.+?[.!?])(?:\s+(.*))?$/s', $paragraph, $match) !== 1) {
            return [$paragraph, ''];
        }

        return [$match[1], trim($match[2] ?? '')];
    }

    /**
     * The paragraphs of a doc comment's prose, each on one line, as a caller reads them: a reference into
     * the project's own documents in brackets, a citation by bare id (`ACC-8`, `D266`, `R592`, `P6`, `W-3`) with
     * whatever follows it in the brackets, or a class in brackets, means nothing to a caller and is left out;
     * a reference to Google's API guide (`AIP-234`) stays, since a client may follow it,
     * and a class named in the text is named by its short name.
     *
     * @param  string  $docComment  The doc comment, or empty.
     * @return list<string>
     */
    private function paragraphs(string $docComment): array
    {
        $paragraphs = [];
        $current = [];
        foreach ([...$this->prose($docComment), ''] as $line) {
            if ($line !== '') {
                $current[] = $line;

                continue;
            }
            if ($current !== []) {
                $text = (string) preg_replace(['#\s*\((?:docs/|(?!AIP-)(?:[A-Z]{2,5}-\d+|W-\d+|[DRP]\d+)(?=[,;)]|\s(?:to|and|step)\s))[^)]*\)#', '#\s*\(\{@see [^}]*\}\)#'], '', implode(' ', $current));
                $paragraphs[] = (string) preg_replace('#\{@see (?:[A-Za-z0-9_]+\\\\)*([A-Za-z0-9_]+)(?:::[^}]*)?\}#', '$1', $text);
                $current = [];
            }
        }

        return $paragraphs;
    }

    /**
     * What an enum case's doc comment says: the meaning of a catalogue's value.
     *
     * @param  \ReflectionEnumBackedCase  $case  The case.
     */
    public function meaning(\ReflectionEnumBackedCase $case): ?string
    {
        $text = trim(implode(' ', $this->prose((string) $case->getDocComment())));

        return $text === '' ? null : $text;
    }

    /**
     * Parse a doc type as written in a class's file.
     *
     * @param  string  $text  The type, such as `list<BlockedAddress>|null`.
     * @param  \ReflectionClass<covariant object>  $context  The class whose file it is written in.
     * @return list<DocType> The alternatives.
     *
     * @throws \InvalidArgumentException When the text is not a type of the small grammar.
     */
    public function parse(string $text, \ReflectionClass $context): array
    {
        $tokens = preg_split('/\s*([<>,|?])\s*/', trim($text), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $tokens = $tokens === false ? [] : $tokens;
        $position = 0;
        $union = $this->union($tokens, $position, $context);
        if ($position !== count($tokens)) {
            throw new \InvalidArgumentException("The doc type '{$text}' is not one the contract reads.");
        }

        return $union;
    }

    /**
     * Read a union from the tokens.
     *
     * @param  list<string>  $tokens  The tokens.
     * @param  int  $position  Where to start; moved past the union.
     * @param  \ReflectionClass<covariant object>  $context  The class whose file it is.
     * @return list<DocType>
     *
     * @throws \InvalidArgumentException When the tokens do not make a type.
     */
    private function union(array $tokens, int &$position, \ReflectionClass $context): array
    {
        $alternatives = [];
        do {
            $nullable = ($tokens[$position] ?? '') === '?';
            if ($nullable) {
                $position++;
            }
            $name = $tokens[$position] ?? '';
            if (preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\-]*$/', $name) !== 1) {
                throw new \InvalidArgumentException("The doc type has '{$name}' where a name belongs.");
            }
            $position++;
            $arguments = [];
            if (($tokens[$position] ?? '') === '<') {
                do {
                    $position++;
                    $arguments[] = $this->union($tokens, $position, $context);
                } while (($tokens[$position] ?? '') === ',');
                if (($tokens[$position] ?? '') !== '>') {
                    throw new \InvalidArgumentException('The doc type does not close its angle brackets.');
                }
                $position++;
            }
            $alternatives[] = new DocType($this->resolve($name, $context), $arguments);
            if ($nullable) {
                $alternatives[] = new DocType('null');
            }
            $more = ($tokens[$position] ?? '') === '|';
            if ($more) {
                $position++;
            }
        } while ($more);

        return $alternatives;
    }

    /**
     * A name as PHP resolves it in the class's file: a keyword as it is, else a class.
     *
     * @param  string  $name  The name as written.
     * @param  \ReflectionClass<covariant object>  $context  The class whose file it is.
     */
    private function resolve(string $name, \ReflectionClass $context): string
    {
        if (in_array(strtolower($name), DocType::KEYWORDS, true)) {
            return strtolower($name);
        }
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }
        $file = $this->file($context);
        $first = explode('\\', $name, 2);
        $imported = $file['imports'][strtolower($first[0])] ?? null;
        if ($imported !== null) {
            return isset($first[1]) ? $imported.'\\'.$first[1] : $imported;
        }

        return ltrim($file['namespace'].'\\'.$name, '\\');
    }

    /**
     * A class's file's namespace and imports, read once.
     *
     * @param  \ReflectionClass<covariant object>  $class  The class.
     * @return array{namespace: string, imports: array<string, string>} Imports by lower-case alias.
     */
    private function file(\ReflectionClass $class): array
    {
        $path = (string) $class->getFileName();
        if (isset($this->files[$path])) {
            return $this->files[$path];
        }
        $imports = [];
        $tokens = $path === '' ? [] : array_values(\PhpToken::tokenize((string) file_get_contents($path)));
        $depth = 0;
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            if ($token->text === '{') {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            } elseif ($depth === 0 && $token->id === T_USE) {
                $index = $this->readUse($tokens, $index + 1, $imports);
            }
        }

        return $this->files[$path] = ['namespace' => $class->getNamespaceName(), 'imports' => $imports];
    }

    /**
     * Read one `use` statement of a file's head into its imports.
     *
     * @param  list<\PhpToken>  $tokens  The file's tokens.
     * @param  int  $index  The token after `use`.
     * @param  array<string, string>  $imports  The imports so far, by lower-case alias.
     * @return int The index of the statement's last token.
     *
     * @param-out array<string, string> $imports
     */
    private function readUse(array $tokens, int $index, array &$imports): int
    {
        $prefix = '';
        $name = '';
        $alias = null;
        $count = count($tokens);
        for (; $index < $count; $index++) {
            $token = $tokens[$index];
            if ($token->isIgnorable()) {
                continue;
            }
            if ($token->id === T_FUNCTION || $token->id === T_CONST) {
                while ($index < $count && $tokens[$index]->text !== ';') {
                    $index++;
                }

                return $index;
            }
            if (in_array($token->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                if ($alias === '') {
                    $alias = $token->text;
                } else {
                    $name .= $token->text;
                }
            } elseif ($token->id === T_NS_SEPARATOR) {
                $name .= '\\';
            } elseif ($token->id === T_AS) {
                $alias = '';
            } elseif (in_array($token->text, ['{', ',', '}', ';'], true)) {
                if ($token->text === '{') {
                    $prefix = $name;
                    $name = '';

                    continue;
                }
                if ($name !== '') {
                    $full = ltrim($prefix.$name, '\\');
                    $parts = explode('\\', $full);
                    $imports[strtolower($alias ?? end($parts))] = $full;
                }
                $name = '';
                $alias = null;
                if ($token->text === ';') {
                    return $index;
                }
            }
        }

        return $index;
    }

    /**
     * The text of each tag of a type in a doc comment, continuation lines joined.
     *
     * @param  string  $docComment  The doc comment, or empty.
     * @param  string  $tag  The tag, without `@`: `param`.
     * @return list<string>
     */
    private function tags(string $docComment, string $tag): array
    {
        $found = [];
        $current = null;
        foreach ($this->lines($docComment) as $line) {
            if (str_starts_with($line, '@')) {
                if ($current !== null) {
                    $found[] = $current;
                    $current = null;
                }
                if (preg_match('/^@'.$tag.'\s+(.*)$/', $line, $match) === 1) {
                    $current = $match[1];
                }
            } elseif ($current !== null) {
                if ($line === '') {
                    $found[] = $current;
                    $current = null;
                } else {
                    $current .= ' '.$line;
                }
            }
        }
        if ($current !== null) {
            $found[] = $current;
        }

        return $found;
    }

    /**
     * The lines of a doc comment's prose, before its first tag.
     *
     * @param  string  $docComment  The doc comment, or empty.
     * @return list<string>
     */
    private function prose(string $docComment): array
    {
        $prose = [];
        foreach ($this->lines($docComment) as $line) {
            if (str_starts_with($line, '@')) {
                break;
            }
            $prose[] = $line;
        }

        return $prose;
    }

    /**
     * The lines of a doc comment, with the comment's marks taken off.
     *
     * @param  string  $docComment  The doc comment, or empty.
     * @return list<string>
     */
    private function lines(string $docComment): array
    {
        $body = (string) preg_replace(['#^\s*/\*\*#', '#\*/\s*$#'], '', $docComment);
        $lines = [];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $lines[] = trim((string) preg_replace('/^\s*\*?\s?/', '', $line));
        }
        while ($lines !== [] && $lines[0] === '') {
            array_shift($lines);
        }

        return $lines;
    }

    /**
     * Split a tag's text into its type and the rest, the type ending at the first space outside brackets.
     *
     * @param  string  $text  The tag's text.
     * @return array{0: string, 1: string}
     */
    private function splitType(string $text): array
    {
        $depth = 0;
        $length = strlen($text);
        for ($index = 0; $index < $length; $index++) {
            $character = $text[$index];
            if (str_contains('<({[', $character)) {
                $depth++;
            } elseif (str_contains('>)}]', $character)) {
                $depth--;
            } elseif ($depth === 0 && ctype_space($character)) {
                $rest = ltrim(substr($text, $index));
                $before = substr($text, 0, $index);
                // A union's bar may stand between spaces: `Page<A> | Refusal`.
                if (str_starts_with($rest, '|') || str_ends_with($before, '|') || str_ends_with($before, ',')) {
                    continue;
                }

                return [$before, $rest];
            }
        }

        return [$text, ''];
    }
}
