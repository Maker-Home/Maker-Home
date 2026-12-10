<?php

declare(strict_types=1);

namespace Plugins\QuickBooks;

/**
 * The QuickBooks company a call is made to (docs/design.md QBO-1): its realm id, the access token of the
 * moment, and whether it is a sandbox company.
 */
final readonly class QuickBooksCompany
{
    /**
     * @param  string  $realmId  QuickBooks' id of the company.
     * @param  string  $accessToken  The access token, good for an hour.
     * @param  bool  $sandbox  Whether it is a sandbox company.
     */
    public function __construct(
        public string $realmId,
        #[\SensitiveParameter] public string $accessToken,
        public bool $sandbox,
    ) {}

    /**
     * The API's address for it.
     */
    public function base(): string
    {
        return $this->sandbox ? QuickBooksApi::SANDBOX : QuickBooksApi::PRODUCTION;
    }

    /**
     * The address a person opens an object of it at in QuickBooks: its sales receipt, purchase and so on.
     *
     * @param  string  $type  The object's type, as the API names it.
     * @param  string  $id  Its id.
     */
    public function link(string $type, string $id): string
    {
        $host = $this->sandbox ? 'https://app.sandbox.qbo.intuit.com' : 'https://app.qbo.intuit.com';
        $page = match ($type) {
            'SalesReceipt' => 'salesreceipt',
            'RefundReceipt' => 'refundreceipt',
            'JournalEntry' => 'journal',
            'Purchase' => 'expense',
            'Transfer' => 'transfer',
            default => 'search',
        };

        return $host.'/app/'.$page.'?txnId='.rawurlencode($id);
    }
}
