<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Contracts\RandomSource;
use App\Http\Middleware\KeepDeviceId;
use Illuminate\Container\Attributes\Scoped;

/**
 * This browser's device id for one request: a random id of the browser that the badge's enrollment names
 * as the device it is for, so a phone that sets its badge up again replaces its own earlier enrollment
 * (docs/design.md ACC-26).
 *
 * It is kept in the cookie `__Host-mhDevice`, which the server side of the frontend sets, since a browser
 * may forget what a page's script stored and still keeps a cookie: HttpOnly, Secure, SameSite=Lax, for
 * the exact host with no Domain and the path `/`, kept a year and written again with each answer of the
 * portal so it does not lapse, and encrypted with the frontend's key by the web group's cookie step. A
 * sign-out leaves it. A middleware ({@see KeepDeviceId}) reads it before the request and writes it after.
 *
 * An id is 22 letters and digits. Anything else in the cookie is taken for none and replaced. It is no
 * secret: it reaches only the caller's own enrollments, so it may appear in the log of the API's calls at
 * detail level. One instance serves one request.
 */
#[Scoped]
final class DeviceId
{
    /** The browser's cookie that holds the id. */
    public const string COOKIE = '__Host-mhDevice';

    /** How long the browser keeps the cookie, in seconds: a year. */
    public const int COOKIE_SECONDS = 31_536_000;

    /** The letters and digits an id is made of. */
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    /** How many characters an id has. */
    private const int LENGTH = 22;

    /** The shape of an id. */
    private const string SHAPE = '/^[A-Za-z0-9]{22}\z/';

    /** The highest byte that maps onto the alphabet evenly: 62 times 4, less one. */
    private const int LAST_EVEN_BYTE = 247;

    /** The id the browser's cookie held when the request arrived; null for none. */
    private ?string $arrived = null;

    /**
     * @param  RandomSource  $random  Where a new id comes from.
     */
    public function __construct(private readonly RandomSource $random) {}

    /**
     * Note the id the browser's cookie holds as the request arrives.
     *
     * @param  ?string  $id  The cookie's value once decrypted; null when there is none or it could not be
     *                       decrypted.
     */
    public function arrived(?string $id): void
    {
        $this->arrived = $id !== null && preg_match(self::SHAPE, $id) === 1 ? $id : null;
    }

    /**
     * The id the browser arrived with, which an enrollment sends.
     *
     * @return ?string Null where the browser holds none yet: the answer that makes one is the first to
     *                 carry it.
     */
    public function held(): ?string
    {
        return $this->arrived;
    }

    /**
     * The id to write to the browser's cookie after the request: the one it holds, or a new one where it
     * holds none, which is then the one held for the rest of the request.
     */
    public function toWrite(): string
    {
        return $this->arrived ??= $this->make();
    }

    /**
     * A new id: each character drawn evenly from the letters and digits, a byte the alphabet does not
     * divide evenly being drawn again.
     */
    private function make(): string
    {
        $id = '';
        while (strlen($id) < self::LENGTH) {
            foreach (str_split($this->random->bytes(self::LENGTH)) as $byte) {
                $value = ord($byte);
                if ($value <= self::LAST_EVEN_BYTE && strlen($id) < self::LENGTH) {
                    $id .= self::ALPHABET[$value % strlen(self::ALPHABET)];
                }
            }
        }

        return $id;
    }
}
