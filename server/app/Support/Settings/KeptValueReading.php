<?php

declare(strict_types=1);

namespace App\Support\Settings;

/**
 * What one kept value looks like to the keys this process holds (docs/design.md SEC-64), for the one-off
 * that removes a value no key decrypts: whether it decrypts and, where it does not, why, which master key
 * it names and whether this process holds that key, with the record and field it belongs to.
 */
final readonly class KeptValueReading
{
    /**
     * @param  ?string  $notRead  Why it does not decrypt, in the keyring's words; null when it decrypts.
     * @param  ?int  $masterVersion  The version of the master key it names; null when it is not in the encrypted form.
     * @param  bool  $masterKeyHeld  Whether this process holds that master key.
     * @param  string  $record  What it belongs to: a record's kind and id, or the operation a kept answer answered.
     * @param  string  $field  The field it is a value of; empty for a kept answer, which is one whole body.
     */
    public function __construct(
        public ?string $notRead,
        public ?int $masterVersion,
        public bool $masterKeyHeld,
        public string $record,
        public string $field = '',
    ) {}

    /**
     * Whether the value is under a master key this process does not hold, so it may still read where that
     * key is put back.
     */
    public function underAKeyNotHeld(): bool
    {
        return $this->masterVersion !== null && ! $this->masterKeyHeld;
    }

    /**
     * Whether a second reading says the same as this one: what the operator was shown is still so.
     *
     * @param  self  $again  The second reading.
     */
    public function sameAs(self $again): bool
    {
        return $this->notRead === $again->notRead && $this->masterVersion === $again->masterVersion
            && $this->masterKeyHeld === $again->masterKeyHeld && $this->record === $again->record && $this->field === $again->field;
    }
}
