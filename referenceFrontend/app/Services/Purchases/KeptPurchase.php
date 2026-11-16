<?php

declare(strict_types=1);

namespace App\Services\Purchases;

/**
 * A purchase this browser's session started, as the frontend keeps it: its id, its secret, which is its
 * credential and which the browser never holds, and whether the buyer was a person signed in when it was
 * started, who then signs its agreements on their own record rather than on the purchase.
 */
final readonly class KeptPurchase
{
    /**
     * @param  string  $id  The purchase's id.
     * @param  string  $secret  Its secret, given once when it was started.
     * @param  bool  $onRecord  Whether the buyer was signed in when it was started.
     */
    public function __construct(
        public string $id,
        #[\SensitiveParameter] public string $secret,
        public bool $onRecord,
    ) {}

    /**
     * It as the session keeps it.
     *
     * @return array{id: string, secret: string, onRecord: bool}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'secret' => $this->secret, 'onRecord' => $this->onRecord];
    }

    /**
     * It from what the session keeps.
     *
     * @param  array<mixed>  $kept  What was kept.
     * @return ?self Null when what was kept is not of its form.
     */
    public static function fromArray(array $kept): ?self
    {
        $id = $kept['id'] ?? null;
        $secret = $kept['secret'] ?? null;
        $onRecord = $kept['onRecord'] ?? null;
        if (! is_string($id) || ! is_string($secret) || ! is_bool($onRecord) || $id === '' || $secret === '') {
            return null;
        }

        return new self($id, $secret, $onRecord);
    }
}
