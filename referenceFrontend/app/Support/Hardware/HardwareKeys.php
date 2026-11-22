<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\ApiClient\Hardware;
use App\ApiClient\HardwareType;
use Illuminate\Contracts\Session\Session;

/**
 * Where the frontend keeps the key of the hardware that this browser is (docs/design.md HW-13, SEC-18,
 * SEC-19): in the session store, on the frontend's own server and encrypted, under a key of its own and
 * apart from a signed-in person's token, as that token is kept. The browser holds only the cookie that
 * names the entry, and the key reaches no page, script, address, form, log line or error. Beside the key
 * are kept the hardware's name and type as the key's own read answered them on the set-up page, the pace
 * the server last answered for it, and the moment its screen last read what it shows, so that a screen whose read fails is still
 * drawn as its type, keeps its pace, and knows how old what it shows is. Keeping a key gives the browser a new session id and a new forgery secret, so a session named
 * before the set-up is worth nothing after it. A sign-in keeps the entry; signing out ends the whole
 * session, and the entry with it.
 */
final readonly class HardwareKeys
{
    /** The session key the hardware's key is kept under. */
    public const string SESSION = 'hardware.key';

    /**
     * @param  Session  $session  The browser's session.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep a key the server took for a piece of hardware, in place of any kept before, under a new
     * session id.
     *
     * @param  string  $key  The key, as it was pasted or scanned on the set-up page.
     * @param  Hardware  $hardware  The hardware the key's own read named.
     * @param  ?int  $pace  The key's pace in seconds, as that read answered it; null where it has none.
     */
    public function keep(#[\SensitiveParameter] string $key, Hardware $hardware, ?int $pace): void
    {
        $this->session->migrate(true);
        $this->session->regenerateToken();
        $type = $hardware->type;
        $this->session->put(self::SESSION, [
            'key' => $key,
            'name' => $hardware->name,
            'type' => $type instanceof HardwareType ? $type->value : $type,
            'pace' => $pace,
            'readAt' => null,
        ]);
    }

    /**
     * The key kept for this browser.
     *
     * @return ?string Null where this browser is not set up as hardware.
     */
    public function key(): ?string
    {
        $key = $this->kept()['key'] ?? null;

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * The hardware's name, as it was last answered.
     *
     * @return ?string Null where no key is kept.
     */
    public function name(): ?string
    {
        $name = $this->key() !== null ? ($this->kept()['name'] ?? null) : null;

        return is_string($name) ? $name : null;
    }

    /**
     * The hardware's type, a value of the catalogue of hardware types, as it was last answered.
     *
     * @return ?string Null where no key is kept.
     */
    public function type(): ?string
    {
        $type = $this->key() !== null ? ($this->kept()['type'] ?? null) : null;

        return is_string($type) ? $type : null;
    }

    /**
     * The hardware's pace, in seconds, as the server last answered it.
     *
     * @return ?int Null where no key is kept, or the server has not answered one yet.
     */
    public function pace(): ?int
    {
        $pace = $this->key() !== null ? ($this->kept()['pace'] ?? null) : null;

        return is_int($pace) ? $pace : null;
    }

    /**
     * Note what the hardware's own read answered of it: its name, its type and its pace.
     *
     * @param  string  $name  Its name.
     * @param  string  $type  Its type's value.
     * @param  ?int  $pace  Its pace in seconds; null where the server gives none.
     */
    public function note(string $name, string $type, ?int $pace): void
    {
        $kept = $this->kept();
        if ($this->key() === null) {
            return;
        }
        $this->session->put(self::SESSION, [...$kept, 'name' => $name, 'type' => $type, 'pace' => $pace]);
    }

    /**
     * The moment the hardware's screen last read what it shows, as the server answered it.
     *
     * @return ?int Seconds since the Unix epoch; null where no key is kept, or no read was answered yet.
     */
    public function readAt(): ?int
    {
        $at = $this->key() !== null ? ($this->kept()['readAt'] ?? null) : null;

        return is_int($at) ? $at : null;
    }

    /**
     * Note that the hardware's screen read what it shows, and the server answered.
     *
     * @param  int  $at  The moment, in seconds since the Unix epoch.
     */
    public function noteRead(int $at): void
    {
        if ($this->key() === null) {
            return;
        }
        $this->session->put(self::SESSION, [...$this->kept(), 'readAt' => $at]);
    }

    /**
     * Forget the key: the server no longer takes it.
     */
    public function forget(): void
    {
        $this->session->forget(self::SESSION);
    }

    /**
     * What is kept, as the session holds it.
     *
     * @return array<array-key, mixed>
     */
    private function kept(): array
    {
        $kept = $this->session->get(self::SESSION);

        return is_array($kept) ? $kept : [];
    }
}
