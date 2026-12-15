<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

/**
 * What a test that looks for a secret searches, read as it really is (docs/design.md LOG-3, SEC-19,
 * section 7 of the plan): every browser session the store holds, decrypted as the store would read it,
 * since the store encrypts each payload and a search of the ciphertext finds nothing; and the arguments of
 * every call in an exception's trace, in full, as a report that keeps arguments would show them. A test
 * that uses it runs the failing call with arguments kept ({@see withArgumentsInTraces()}), since the
 * development settings leave them out.
 */
trait SecretSearches
{
    /**
     * What one browser's session at the server holds, decrypted as the session store reads it, so that a
     * search reads what was kept and never its ciphertext.
     *
     * @param  string  $handle  The browser's handle.
     */
    protected function sessionHeld(string $handle): string
    {
        $payload = DB::table('laravel_sessions')->where('id', $handle)->value('payload');
        $this->assertIsString($payload, 'The browser\'s session is stored.');

        return $this->decryptedSession($payload);
    }

    /**
     * What every browser's session in the store holds, each decrypted as the session store reads it. At
     * least one is there, so a search of them cannot pass for want of anything to read.
     *
     * @return list<string>
     */
    protected function sessionsHeld(): array
    {
        $held = array_map($this->decryptedSession(...), array_map(strval(...), DB::table('laravel_sessions')->pluck('payload')->all()));
        $this->assertNotSame([], $held, 'The browsers\' sessions are in the store, to be searched.');

        return array_values($held);
    }

    /**
     * A stored session payload, decrypted.
     *
     * @param  string  $payload  The payload as the database session store keeps it: the encrypted entry, in base64.
     */
    private function decryptedSession(string $payload): string
    {
        $decoded = base64_decode($payload, true);
        $this->assertIsString($decoded, 'A session payload is base64.');

        return (string) $this->app->make(Encrypter::class)->decrypt($decoded, false);
    }

    /**
     * Run something with the arguments of each call kept in an exception's trace, as a server whose
     * settings keep them would report them, and the setting put back after.
     *
     * @template T
     *
     * @param  \Closure(): T  $act  What to run.
     * @return T What it gave.
     */
    protected function withArgumentsInTraces(\Closure $act): mixed
    {
        $ignored = ini_set('zend.exception_ignore_args', '0');
        try {
            return $act();
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }
    }

    /**
     * The text of every argument of every call in an exception's trace, and in the traces of the
     * exceptions before it, in full: a value as text, a list or a map as JSON, a hidden value as
     * `SensitiveParameterValue`, and any other object by its type. The calls of the tests themselves and of
     * the test tools that sent the request, which hold its body, are left out: they are not the server's.
     * The doubles under `Tests\Support`, which stand in for the server's collaborators, are searched.
     *
     * @param  \Throwable  $exception  The exception.
     */
    protected static function traceArgumentText(\Throwable $exception): string
    {
        $text = '';
        for ($thrown = $exception; $thrown !== null; $thrown = $thrown->getPrevious()) {
            foreach ($thrown->getTrace() as $frame) {
                $class = $frame['class'] ?? '';
                if ((str_starts_with($class, 'Tests\\') && ! str_starts_with($class, 'Tests\\Support\\')) || str_starts_with($class, 'PHPUnit\\') || str_starts_with($class, 'Illuminate\\Foundation\\Testing\\')) {
                    continue;
                }
                foreach ($frame['args'] ?? [] as $argument) {
                    $text .= ' '.match (true) {
                        $argument instanceof \SensitiveParameterValue => 'SensitiveParameterValue',
                        is_scalar($argument) => (string) $argument,
                        is_array($argument) => (string) json_encode($argument, JSON_PARTIAL_OUTPUT_ON_ERROR),
                        default => get_debug_type($argument),
                    };
                }
            }
        }

        return $text;
    }
}
