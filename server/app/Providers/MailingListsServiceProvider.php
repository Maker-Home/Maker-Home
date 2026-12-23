<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Controllers\Api\MailingLists\ReadMailingList;
use App\Http\Resources\MailingLists\MailingListView;
use App\Models\MailingLists\ListSubscription;
use App\Models\MailingLists\ListSubscriptionRequest;
use App\Models\MailingLists\ListUnsubscribe;
use App\Models\MailingLists\MailingList;
use App\Models\MailingLists\MessageAddress;
use App\Services\Audit\AuditRecordNames;
use App\Services\MailingLists\AddressSubscriptionsResource;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListPathResolver;
use App\Services\MailingLists\MailingListRecipients;
use App\Services\MailingLists\MailingListRepository;
use App\Services\MailingLists\MailingListResources;
use App\Services\MailingLists\MessageAddressNames;
use App\Services\MailingLists\SubscriptionChoices;
use App\Services\MailingLists\SubscriptionLinks;
use App\Services\MailingLists\SubscriptionResources;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\MailingLists\MailingListNotices;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Permissions\GrantLimitRecords;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\SinglePurposeLinkTypes;
use Illuminate\Support\ServiceProvider;

/**
 * The mailing lists part (MSG-3, MSG-5, MSG-11, MIG-25, SEC-14): lists, computed and
 * subscribed, the addresses messages go to, sign-ups and their confirming, subscriptions and the
 * unsubscribes kept for ever.
 *
 * An address's subscriptions are answered for the check of a write's `If-Match` as the page of a link
 * gives them. Its two types of single-purpose link, the one that confirms a sign-up and the one that
 * manages subscriptions, each go to their address alone. A holding may be limited to a mailing list.
 */
final class MailingListsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AddressSubscriptionsResource::class);
        $this->app->singleton(ListSubscriptions::class);
        $this->app->singleton(MailingListResources::class);
        $this->app->singleton(MessageAddressNames::class);
        $this->app->singleton(MailingListRepository::class);
        $this->app->singleton(MailingListPathResolver::class);
        $this->app->singleton(MailingListRecipients::class);
        $this->app->singleton(SubscriptionResources::class);
        $this->app->singleton(SubscriptionChoices::class);
        $this->app->singleton(SubscriptionLinks::class);
    }

    /**
     * Join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(ListSubscription::class, ListSubscriptionRequest::class, ListUnsubscribe::class);
        // An address is named by the person whose email address it is, never by the address.
        $recordNames->addNamedBy(MessageAddress::class, function (array $addresses): array {
            /** @var list<MessageAddress> $addresses */
            return $this->app->make(MessageAddressNames::class)->of($addresses);
        });
        $this->app->make(AuditRecordNames::class)->add(MailingList::class);
        $paths = $this->app->make(PathRecords::class);
        $paths->register('mailingListId', fn (): PathRecordResolver => $this->app->make(MailingListPathResolver::class));
        $paths->registerResource('mailingListId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'mailingListId', MailingList::class, ReadMailingList::class, fn (MailingList $list): MailingListView => $this->app->make(MailingListResources::class)->view($list)));
        $paths->registerResource(AddressSubscriptionsResource::NAME, fn (): PathRecordResource => $this->app->make(AddressSubscriptionsResource::class));

        $subjects = $this->app->make(LinkSubjects::class);
        $subjects->add(SinglePurposeLinkSubject::SubscriptionRequest, fn (string $id): ?LinkSubject => $this->app->make(SubscriptionLinks::class)->requestSubject($id));
        $subjects->add(SinglePurposeLinkSubject::MessageAddress, fn (string $id): ?LinkSubject => $this->app->make(SubscriptionLinks::class)->addressSubject($id));
        $types = $this->app->make(SinglePurposeLinkTypes::class);
        $types->own(SinglePurposeLinkType::ConfirmSubscription, fn (string $id): bool => $this->app->make(SubscriptionLinks::class)->requestStands($id));
        $types->own(SinglePurposeLinkType::ManageSubscriptions, fn (string $id): bool => $this->app->make(SubscriptionLinks::class)->addressStands($id));

        $this->app->make(GrantLimitRecords::class)->add(HoldingLimitType::MailingList, fn (string $id): bool => $this->app->make(MailingListRepository::class)->find($id) !== null);

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (MailingListNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
