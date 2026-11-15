<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Http\Middleware\KeepBrowserHandle;
use Illuminate\Container\Attributes\Scoped;

/**
 * The browser's handle for one request: the value that names this browser's session at the server's
 * sign-in part, opened through the frontend's key (docs/design.md API-16, SEC-18, D199).
 *
 * It is kept apart from the transport, which reads it and is told the one an answer gives, so that a
 * middleware ({@see KeepBrowserHandle}) can read it from the browser's cookie before the request and
 * write it back after, and a test transport can give one as a real answer would. One instance serves
 * one request.
 *
 * A handle is the server's session id, forty letters and digits. Anything else, from the cookie or from
 * an answer, is taken for none, so the cookie and the header never carry what the server did not give.
 * The handle is a secret of the browser's (LOG-3): nothing here logs it.
 */
#[Scoped]
final class BrowserHandle
{
    /** The browser's cookie that holds the handle, encrypted with the frontend's key. */
    public const string COOKIE = '__Host-mhBrowser';

    /** How long the browser keeps the cookie, in seconds: a year. */
    public const int COOKIE_SECONDS = 31_536_000;

    /** The shape of a handle the server gives. */
    private const string SHAPE = '/^[A-Za-z0-9]{40}\z/';

    /** The handle the browser's cookie held when the request arrived; null for none. */
    private ?string $arrived = null;

    /** The handle an answer gave in this request; null for none. */
    private ?string $given = null;

    /** Whether the handle is to be forgotten: the browser's cookie is then taken away. */
    private bool $forgotten = false;

    /**
     * Note the handle the browser's cookie holds as the request arrives.
     *
     * @param  ?string  $handle  The cookie's value once decrypted; null when there is none or it could
     *                           not be decrypted.
     */
    public function arrived(#[\SensitiveParameter] ?string $handle): void
    {
        $this->arrived = $handle !== null && self::isWellFormed($handle) ? $handle : null;
    }

    /**
     * The handle to send on a call that is first-party only: the one an answer of this request gave,
     * else the one the browser arrived with.
     *
     * @return ?string Null when the browser has none, or it was forgotten in this request.
     */
    public function current(): ?string
    {
        if ($this->given !== null) {
            return $this->given;
        }

        return $this->forgotten ? null : $this->arrived;
    }

    /**
     * Keep the handle an answer of the server gave, in place of the one the browser had.
     *
     * @param  string  $handle  The value of the answer's header.
     * @return bool False when it is not a handle the server gives, which is then not kept.
     */
    public function replace(#[\SensitiveParameter] string $handle): bool
    {
        if (! self::isWellFormed($handle)) {
            return false;
        }
        $this->given = $handle;
        $this->forgotten = false;

        return true;
    }

    /**
     * Forget the handle: no later call of the request sends it, and the browser's cookie is taken away,
     * so no sign-in follows from it.
     */
    public function forget(): void
    {
        $this->given = null;
        $this->forgotten = true;
    }

    /**
     * The handle to write to the browser's cookie after the request.
     *
     * @return ?string Null when nothing is to be written: no answer gave one, or it is the one the
     *                 browser already holds.
     */
    public function toWrite(): ?string
    {
        return $this->given !== null && $this->given !== $this->arrived ? $this->given : null;
    }

    /**
     * Whether the browser's cookie is to be taken away after the request: the handle was forgotten,
     * no answer gave another since, and the browser arrived with one.
     */
    public function toForget(): bool
    {
        return $this->forgotten && $this->given === null && $this->arrived !== null;
    }

    /**
     * Whether a value has the shape of a handle the server gives.
     *
     * @param  string  $handle  The value.
     */
    public static function isWellFormed(#[\SensitiveParameter] string $handle): bool
    {
        return preg_match(self::SHAPE, $handle) === 1;
    }
}
