<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Enums\Catalogue\RefusalCode;
use App\Models\SignIn\Client;
use App\Support\Refusal;
use App\Support\SignIn\FrontendReturnAddresses;

/**
 * The check of the two addresses a checkout gives to bring a payer sent away back to (docs/design.md
 * API-14, R62; decision 23 of the plan): each must be one that a registered client, not revoked, holds
 * exactly, never one that only begins as one does. A frontend registers its checkout's two fixed paths
 * with its sign-in's ({@see FrontendReturnAddresses}). The checkout is found on the way back by its
 * state, never by the address. They are checked whatever way the plugin presents: a plugin that shows its
 * fields on the page is given them as well, since its company's script may send the whole page away.
 */
final readonly class CheckoutReturnAddresses
{
    /**
     * The refusal of a redirect's addresses that no registered client holds exactly; none for addresses
     * that each one does.
     *
     * @param  string  $returnAddress  Where the payer comes back after going through with it.
     * @param  string  $cancelAddress  Where the payer comes back after turning back.
     */
    public function refusalOf(string $returnAddress, string $cancelAddress): ?Refusal
    {
        $registered = [];
        foreach (Client::query()->where('revoked', false)->get() as $client) {
            foreach ($client->redirect_uris as $address) {
                $registered[$address] = true;
            }
        }
        $fields = [];
        if (! isset($registered[$returnAddress])) {
            $fields['returnAddress'] = 'This is not an address a registered client holds.';
        }
        if (! isset($registered[$cancelAddress])) {
            $fields['cancelAddress'] = 'This is not an address a registered client holds.';
        }

        return $fields === [] ? null : new Refusal(
            RefusalCode::ReturnAddressRefused,
            'That address to come back to is not one this app registered.',
            'A checkout\'s return and cancel addresses are each exactly one of the addresses a registered client holds.',
            $fields,
        );
    }
}
