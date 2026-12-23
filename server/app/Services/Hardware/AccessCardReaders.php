<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Enums\Access\AccessCredentialType;
use App\Models\Hardware\Hardware;

/**
 * Whether any of the organization's hardware reads access cards (MEM-22, ACC-18, ACC-24): worked out at
 * each read from the hardware's own records, in one statement, and kept nowhere (P6). Where the database
 * does not keep what each piece reads, every piece reads the codes a camera reads, so none reads cards.
 */
final readonly class AccessCardReaders
{
    /**
     * @param  CredentialTypesColumn  $credentialTypesColumn  Whether a piece keeps the types of credential it reads yet.
     */
    public function __construct(private CredentialTypesColumn $credentialTypesColumn) {}

    /** Whether at least one piece of hardware that is not retired reads access cards. */
    public function any(): bool
    {
        if (! $this->credentialTypesColumn->isThere()) {
            return false;
        }

        return Hardware::query()
            ->whereNull('retired_at')
            ->whereJsonContains('credential_types', AccessCredentialType::AccessCard->value)
            ->exists();
    }
}
