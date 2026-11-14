<?php

declare(strict_types=1);

namespace Providers\AffiniPay;

use App\Contracts\Capabilities\PaymentAdoptableMethod;
use App\Contracts\Capabilities\PaymentMethodPage;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Contracts\Capabilities\ProviderTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The cards already saved in the account, read a page at a time (`GET /v1/cards`, with `page` and
 * `page_size`, which answers `results` and `total_entries`), each with who it belongs to as far as the
 * card says: its `reference`, or its own id where it carries none, and the `name` and `email` it was
 * saved with. It only reads.
 *
 * This is the call adopting the saved cards would make (docs/design.md MIG-12). The provider does not
 * declare that ability, and does not offer this call through the contract, until the saved-card proof and
 * the gateway's written answers say the cards saved by another application can be charged with the
 * account's own key (MIG-10, MIG-11); declaring it is then the manifest's line and the contract's
 * interface on the provider, calling this.
 */
final readonly class SavedCards
{
    /** The most cards the gateway answers in one page. */
    public const int PAGE_SIZE_MAX = 100;

    /**
     * @param  ProviderContext  $context  Its settings.
     * @param  GatewayApi  $api  The gateway's API.
     */
    public function __construct(
        private ProviderContext $context,
        private GatewayApi $api,
    ) {}

    /**
     * One page of the cards saved in the account.
     *
     * @param  PaymentPageRequest  $request  Which page: its cursor is the page's number, as the page before gave it.
     * @return PaymentMethodPage|Refusal A refusal with code `malformed` for a cursor it did not give;
     *                                   `unavailable` when the gateway cannot be asked now.
     *
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderNonsense When a card it lists is not of its shape.
     */
    public function page(PaymentPageRequest $request): PaymentMethodPage|Refusal
    {
        $settings = AffiniPaySettings::read($this->context->settings);
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        if ($request->cursor !== null && (preg_match('/^[1-9]\d{0,5}$/', $request->cursor) !== 1)) {
            return new Refusal(RefusalCode::Malformed, 'That is not a place in the list of saved cards.', 'The cursor is not a page number this provider gave.');
        }
        $page = $request->cursor === null ? 1 : (int) $request->cursor;
        $size = min($request->limit, self::PAGE_SIZE_MAX);
        $answer = $this->api->get('/v1/cards', ['page' => $page, 'page_size' => $size], (string) $settings->secretKey);
        $results = $answer->body['results'] ?? null;
        if (! $answer->succeeded() || ! is_array($results) || ! array_is_list($results)) {
            return new Refusal(RefusalCode::Unavailable, 'The payment gateway could not list its saved cards now.', "The gateway answered with {$answer->describe()}.");
        }
        $methods = [];
        foreach ($results as $card) {
            if (! is_array($card) || array_is_list($card)) {
                throw new ProviderNonsense('The gateway listed a saved card that is not one.');
            }
            /** @var array<string, mixed> $card A JSON object's keys are text. */
            $method = GatewayRecords::savedMethod($card);
            $methods[] = new PaymentAdoptableMethod($method, GatewayRecords::text($card, 'reference') ?? $method->token, GatewayRecords::text($card, 'email'), GatewayRecords::text($card, 'name'));
        }
        $total = $answer->body['total_entries'] ?? null;
        $more = count($results) === $size && (! is_int($total) || $page * $size < $total);

        return new PaymentMethodPage($methods, $more ? (string) ($page + 1) : null);
    }
}
