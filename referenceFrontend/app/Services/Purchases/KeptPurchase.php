<?php

declare(strict_types=1);

namespace App\Services\Purchases;

/**
 * A purchase this browser's session started, as the frontend keeps it.
 *
 * Its secret is its credential, and the browser never holds it. A buyer who was signed in when it was
 * started signs its agreements on their own record rather than on the purchase. The email address a buyer
 * not signed in typed is kept so its pages can show the address back and name where the email went, since
 * the purchase itself carries no field of a person. The plan it joins is kept so that starting again on that
 * plan replaces it, and when its page first said it was done so that it is forgotten a while after.
 */
final readonly class KeptPurchase
{
    /**
     * @param  string  $secret  Its secret, given once when it was started.
     * @param  bool  $onRecord  Whether the buyer was signed in when it was started.
     * @param  ?string  $email  The email address the buyer typed; null for a buyer signed in.
     * @param  ?string  $planId  The plan it joins; null for a purchase kept without one.
     * @param  ?int  $doneSince  When its page first said it was paid or could not be given, in seconds since
     *                           the Unix epoch; null while it has not.
     */
    public function __construct(
        public string $id,
        #[\SensitiveParameter] public string $secret,
        public bool $onRecord,
        public ?string $email = null,
        public ?string $planId = null,
        public ?int $doneSince = null,
    ) {}

    /**
     * It, noted as first said to be done at that moment.
     *
     * @param  int  $at  In seconds since the Unix epoch.
     */
    public function doneAt(int $at): self
    {
        return new self($this->id, $this->secret, $this->onRecord, $this->email, $this->planId, $at);
    }

    /**
     * It as the session keeps it.
     *
     * @return array{id: string, secret: string, onRecord: bool, email: ?string, planId: ?string, doneSince: ?int}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'secret' => $this->secret, 'onRecord' => $this->onRecord, 'email' => $this->email, 'planId' => $this->planId, 'doneSince' => $this->doneSince];
    }

    /**
     * It from what the session keeps.
     *
     * @param  array<mixed>  $kept
     * @return ?self Null when what was kept is not of its form.
     */
    public static function fromArray(array $kept): ?self
    {
        $id = $kept['id'] ?? null;
        $secret = $kept['secret'] ?? null;
        $onRecord = $kept['onRecord'] ?? null;
        $email = $kept['email'] ?? null;
        $planId = $kept['planId'] ?? null;
        $doneSince = $kept['doneSince'] ?? null;
        if (! is_string($id) || ! is_string($secret) || ! is_bool($onRecord) || $id === '' || $secret === '' || ($email !== null && ! is_string($email))
            || ($planId !== null && ! is_string($planId)) || ($doneSince !== null && ! is_int($doneSince))) {
            return null;
        }

        return new self($id, $secret, $onRecord, $email === '' ? null : $email, $planId === '' ? null : $planId, $doneSince);
    }
}
