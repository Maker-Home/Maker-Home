<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/MailingLists` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class MailingLists
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'changeAddressSubscriptions',
        'changeMailingList',
        'changePersonSubscription',
        'confirmListSubscription',
        'createMailingList',
        'requestListSubscription',
        'unsubscribeOneClick',
    ];
}
