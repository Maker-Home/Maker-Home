<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The check of an address a provider's setting is given, as it is saved (docs/design.md SEC-65): an https
 * address with a host, no credentials in it, and no host that names this machine, its network or an
 * address kept for private use. The check that counts is made again at every call by the one function
 * that calls out, which also resolves the name then, so a name that later points inside is refused there.
 */
final readonly class SettingAddressCheck
{
    /**
     * Whether an address may be saved.
     *
     * @param  string  $address  The address.
     * @param  string  $key  The setting's key, for the refusal.
     * @return true|Refusal A refusal with code `addressRefused`.
     */
    public function check(string $address, string $key): true|Refusal
    {
        $parts = parse_url($address);
        $host = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''), '[]')) : '';
        $refused = ! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || (filter_var($host, FILTER_VALIDATE_IP) !== false && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false);
        if (! $refused) {
            return true;
        }

        return new Refusal(
            RefusalCode::AddressRefused,
            'That address may not be called: it must be an https address of a host outside this network.',
            'The address is not https, carries credentials, or names a local, private or reserved host.',
            ['settings.'.$key => 'This address may not be called.'],
        );
    }
}
