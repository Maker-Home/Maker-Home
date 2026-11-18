<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * What a report of a failure would show, for a test that looks in it for a secret (docs/design.md LOG-3).
 *
 * The frontend runs with arguments left out of traces (`zend.exception_ignore_args`, dev/phpIni.ini),
 * which is the first guard: a test that searched a trace made so would find nothing whatever was marked.
 * So a test runs the failing request with arguments kept ({@see keepingArguments()}) and searches what a
 * report that keeps them would show: each failure's message and trace as text, and every argument
 * that is text of every call in it, of the frontend's code, the framework's and the libraries', whole,
 * since the trace as text cuts each one short. An argument marked `#[\SensitiveParameter]` shows as its
 * marker, which a test can find to know that arguments were kept. The calls of the test that sent the
 * request, which hold its body, of Laravel's testing tools that it sends through, and of the test runner
 * are not the application's, and are left out.
 */
final class ReportedFailures
{
    /** What a marked argument shows as. */
    public const string HIDDEN = 'SensitiveParameterValue';

    /**
     * Run a request with arguments kept in the traces of the failures it raises, and put the settings back.
     * A trace as text then shows the first characters of each argument that is text, whatever the machine's
     * own PHP settings cut it to, so the test finds the same on every machine.
     *
     * @template TAnswer
     *
     * @param  callable(): TAnswer  $request  The request.
     * @return TAnswer What it answered.
     */
    public static function keepingArguments(callable $request): mixed
    {
        $ignored = ini_set('zend.exception_ignore_args', '0');
        $length = ini_set('zend.exception_string_param_max_length', '15');
        try {
            return $request();
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
            ini_set('zend.exception_string_param_max_length', (string) $length);
        }
    }

    /**
     * Every failure in a log's entries as a report shows it: its message, its trace and its arguments,
     * and those of each failure it wraps.
     *
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $entries  The log's entries.
     */
    public static function in(array $entries): string
    {
        $text = '';
        foreach ($entries as $entry) {
            foreach ($entry['context'] as $value) {
                for ($failure = $value; $failure instanceof \Throwable; $failure = $failure->getPrevious()) {
                    $text .= $failure->getMessage()."\n".$failure->getTraceAsString()."\n".self::argumentsOf($failure)."\n";
                }
            }
        }

        return $text;
    }

    /**
     * Whether a failure in a log's entries kept the arguments of its calls in its trace, so that a search
     * of them is not made of nothing.
     *
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $entries  The log's entries.
     */
    public static function keptArguments(array $entries): bool
    {
        foreach ($entries as $entry) {
            foreach ($entry['context'] as $value) {
                if ($value instanceof \Throwable && array_filter($value->getTrace(), static fn (array $frame): bool => ($frame['args'] ?? []) !== []) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The text of every argument of every call of the application in a failure's trace that is text, or
     * that hides a value.
     *
     * @param  \Throwable  $failure  The failure.
     */
    public static function argumentsOf(\Throwable $failure): string
    {
        $text = '';
        foreach ($failure->getTrace() as $frame) {
            $class = $frame['class'] ?? '';
            if (str_starts_with($class, 'Tests\\') || str_starts_with($class, 'PHPUnit\\') || str_starts_with($class, 'Illuminate\\Foundation\\Testing\\')) {
                continue;
            }
            foreach ($frame['args'] ?? [] as $argument) {
                if (is_scalar($argument)) {
                    $text .= ' '.$argument;
                } elseif ($argument instanceof \SensitiveParameterValue) {
                    $text .= ' '.self::HIDDEN;
                }
            }
        }

        return $text;
    }
}
