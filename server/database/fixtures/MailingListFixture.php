<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Enums\MailingLists\ListSubscriptionWay;
use App\Enums\MailingLists\MailingListType;
use App\Models\MailingLists\ListSubscriptionRequest;
use App\Models\MailingLists\MailingList;
use App\Models\MailingLists\MessageAddress;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListRepository;
use App\Services\MailingLists\SubscriptionLinks;
use App\Support\MailingLists\MailingListWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;

/**
 * Mailing lists, addresses, sign-ups and the links of the mailing lists for tests (docs/codingStandards.md,
 * Tests), built through the mailing lists part's services as an operation would build them, never by
 * writing rows.
 *
 * Every list's name and every address carries a random tail, so what one test makes never meets what
 * another made. The caller sets who is acting, and registers the first-party frontend a link needs.
 */
final readonly class MailingListFixture
{
    /**
     * @param  MailingListRepository  $lists  The lists.
     * @param  ListSubscriptions  $subscriptions  The addresses, sign-ups and subscriptions.
     * @param  SubscriptionLinks  $links  The links.
     * @param  RandomSource  $random  The tail of every name and address.
     */
    public function __construct(
        private MailingListRepository $lists,
        private ListSubscriptions $subscriptions,
        private SubscriptionLinks $links,
        private RandomSource $random,
    ) {}

    /**
     * A subscribed list in this system's charge.
     *
     * @param  bool  $openToPublic  Whether the public may ask to join it.
     *
     * @throws \LogicException When the list is refused, which a list like this never is.
     */
    public function subscribed(bool $openToPublic = true): MailingList
    {
        return $this->made($this->lists->create(new MailingListWriting('Sample list '.$this->tail(), 'A sample list.', MailingListType::Subscribed, null, $openToPublic)));
    }

    /**
     * A computed list in this system's charge.
     *
     * @param  PeopleSetChoice  $set  The set it is.
     *
     * @throws \LogicException When the set names nothing on record.
     */
    public function computed(PeopleSetChoice $set): MailingList
    {
        return $this->made($this->lists->create(new MailingListWriting('Sample members '.$this->tail(), '', MailingListType::Computed, $set, false)));
    }

    /**
     * A subscribed list as the import brings it, in the source's charge.
     *
     * @throws \LogicException When the list is refused, which a list like this never is.
     */
    public function inSourceCharge(): MailingList
    {
        return $this->made($this->lists->createInSourceCharge(new MailingListWriting('Sample imported list '.$this->tail(), '', MailingListType::Subscribed, null, true)));
    }

    /**
     * A new address, recorded, that is no person's.
     */
    public function address(): MessageAddress
    {
        return $this->subscriptions->address($this->newAddress());
    }

    /**
     * A made-up address of the sample domain, not yet recorded.
     */
    public function newAddress(): string
    {
        return 'list-'.$this->tail().'@example.org';
    }

    /**
     * An address subscribed to a list by its owner's choice on a link's page.
     *
     * @param  MailingList  $list  The list.
     * @param  ?MessageAddress  $address  The address; a new one when null.
     */
    public function subscribedTo(MailingList $list, ?MessageAddress $address = null): MessageAddress
    {
        $address ??= $this->address();
        $this->subscriptions->subscribe($list, $address, ListSubscriptionWay::Link);

        return $address;
    }

    /**
     * A sign-up waiting to be confirmed, and the secret of a link that confirms it.
     *
     * @param  MailingList  $list  The list, one that takes sign-ups.
     * @param  ?MessageAddress  $address  The address; a new one when null.
     * @return array{0: ListSubscriptionRequest, 1: string}
     *
     * @throws \LogicException When no link is made, as where no first-party frontend is registered.
     */
    public function signUp(MailingList $list, ?MessageAddress $address = null): array
    {
        $request = $this->subscriptions->request($list, $address ?? $this->address());
        $link = $this->links->confirmLink($request) ?? throw new \LogicException('No link that confirms a sign-up was made: set the frontend\'s address.');

        return [$request, self::secretOf($link)];
    }

    /**
     * The secret of a link that manages an address's subscriptions.
     *
     * @param  MessageAddress  $address  The address.
     *
     * @throws \LogicException When no link is made, as where no first-party frontend is registered.
     */
    public function manageSecret(MessageAddress $address): string
    {
        $link = $this->links->manageLink($address->address) ?? throw new \LogicException('No link that manages subscriptions was made: set the frontend\'s address.');

        return $link['secret'];
    }

    /**
     * The secret in a link's address.
     *
     * @param  string  $link  The link's address.
     *
     * @throws \LogicException When it carries no secret.
     */
    public static function secretOf(string $link): string
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $secret = $query['secret'] ?? null;

        return is_string($secret) ? $secret : throw new \LogicException('The link carries no secret.');
    }

    /**
     * A list as made, or the refusal thrown.
     *
     * @param  MailingList|Refusal  $made  What the book answered.
     *
     * @throws \LogicException When it refused.
     */
    private function made(MailingList|Refusal $made): MailingList
    {
        return $made instanceof Refusal ? throw new \LogicException("The sample list was refused: {$made->devMessage}") : $made;
    }

    /**
     * A random tail.
     */
    private function tail(): string
    {
        return bin2hex($this->random->bytes(5));
    }
}
