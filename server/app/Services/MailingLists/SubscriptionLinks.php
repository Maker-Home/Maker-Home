<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\MailingLists\ListSubscriptionRequest;
use App\Models\MailingLists\MessageAddress;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Refusal;
use App\Support\SignIn\LinkSubject;

/**
 * The two single-purpose links of the mailing lists (docs/design.md MSG-5, SEC-14, SEC-32, R56): the link
 * that confirms a sign-up, issued for the request, and the link that manages an address's subscriptions,
 * issued for the address. Each goes to the address alone and names no person, since the address may be
 * anyone's, so its token stands for the address and reaches its record and nothing else.
 *
 * Each opens a page of the frontend, at a fixed path under the frontend's address, with the secret in its
 * query and never its path (LOG-3). Opening it changes nothing: what it does is a press on that page. The
 * link that manages an address's subscriptions is also what a mail application's one-click unsubscribe
 * names, by the same secret, sent to the API's own one-click operation.
 *
 * A link is made only in the worker that sends the message it is in, and its secret goes into that
 * message and nowhere else (R42).
 */
final readonly class SubscriptionLinks
{
    /** The path of the frontend's page a link that confirms a sign-up opens. */
    public const string CONFIRM_PATH = FrontendPaths::LIST_CONFIRM;

    /** The path of the frontend's page a link that manages an address's subscriptions opens. */
    public const string MANAGE_PATH = FrontendPaths::LIST_MANAGE;

    /** The path, under the API's address, of the one-click unsubscribe a mail application sends. */
    public const string ONE_CLICK_PATH = '/api/v1/addressSubscriptions/unsubscribe';

    /**
     * @param  SinglePurposeLinkRepository  $links  Issues the links.
     * @param  ListSubscriptions  $subscriptions  The requests and the addresses.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private SinglePurposeLinkRepository $links,
        private ListSubscriptions $subscriptions,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The address of a link that confirms a sign-up, made now; null where no first-party frontend is registered, so
     * no page can be opened.
     *
     * @param  ListSubscriptionRequest  $request  The request.
     * @return ?string Null also where the request no longer stands.
     */
    public function confirmLink(ListSubscriptionRequest $request): ?string
    {
        $secret = $this->issue(SinglePurposeLinkType::ConfirmSubscription, $request->public_id);

        return $secret === null ? null : $this->pageUrl(self::CONFIRM_PATH, $secret);
    }

    /**
     * A link that manages an address's subscriptions, made now: the secret, which a mail application's
     * one-click unsubscribe sends in the query of {@see ONE_CLICK_PATH}, and the address of the page it
     * opens. A broadcast puts both in each email it sends (MSG-5).
     *
     * @param  string  $address  The address the message goes to.
     * @return ?array{secret: string, page: string} Null where no first-party frontend is registered.
     */
    public function manageLink(string $address): ?array
    {
        if (! $this->frontend()->isSet()) {
            return null;
        }
        $secret = $this->issue(SinglePurposeLinkType::ManageSubscriptions, $this->subscriptions->address($address)->public_id);

        return $secret === null ? null : ['secret' => $secret, 'page' => $this->pageUrl(self::MANAGE_PATH, $secret)];
    }

    /**
     * The record a link that confirms a sign-up is for, as the links part finds it: the request, going to
     * its address alone; null for none.
     *
     * @param  string  $requestId  The request's public id.
     */
    public function requestSubject(string $requestId): ?LinkSubject
    {
        $request = $this->subscriptions->findRequest($requestId);
        if ($request === null) {
            return null;
        }
        $address = MessageAddress::query()->whereKey($request->message_address_id)->first();

        return $address === null ? null : new LinkSubject($request, null, $address->address);
    }

    /**
     * The record a link that manages subscriptions is for, as the links part finds it: the address, going to
     * itself alone; null for none.
     *
     * @param  string  $addressId  The address's public id.
     */
    public function addressSubject(string $addressId): ?LinkSubject
    {
        $address = $this->subscriptions->findAddressById($addressId);

        return $address === null ? null : new LinkSubject($address, null, $address->address);
    }

    /**
     * Whether the request a link that confirms a sign-up is for still waits to be confirmed, which is what
     * uses such a link up.
     *
     * @param  string  $requestId  The request's public id.
     */
    public function requestStands(string $requestId): bool
    {
        $request = $this->subscriptions->findRequest($requestId);

        return $request !== null && $this->subscriptions->stands($request);
    }

    /**
     * Whether the address a link that manages subscriptions is for is on record: it always is once made,
     * since an unsubscribe stays with it for ever.
     *
     * @param  string  $addressId  The address's public id.
     */
    public function addressStands(string $addressId): bool
    {
        return $this->subscriptions->findAddressById($addressId) !== null;
    }

    /**
     * Issue a link, where a first-party frontend is registered.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The record's public id.
     * @return ?string The secret; null where none is set or the record does not stand.
     */
    private function issue(SinglePurposeLinkType $type, string $recordId): ?string
    {
        if (! $this->frontend()->isSet()) {
            return null;
        }
        $secret = $this->links->issue($type, $recordId);

        return $secret instanceof Refusal ? null : $secret;
    }

    /**
     * The address of a page of the frontend with a link's secret in its query.
     *
     * @param  string  $path  The page's path.
     * @param  string  $secret  The secret.
     */
    private function pageUrl(string $path, #[\SensitiveParameter] string $secret): string
    {
        return $this->frontend()->to($path, ['secret' => $secret]);
    }

    /**
     * The links of the frontend.
     */
    private function frontend(): FrontendLinks
    {
        return FrontendLinks::of($this->frontendHome);
    }
}
