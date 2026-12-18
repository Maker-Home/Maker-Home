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
 * The mailing lists part (docs/design.md MSG-3, MSG-5, MSG-11, MIG-25, SEC-14): lists, computed and
 * subscribed, the addresses messages go to, sign-ups and their confirming, subscriptions and the
 * unsubscribes kept for ever.
 *
 * It resolves the path parameter `mailingListId`, and answers a list as its read gives it, and an
 * address's subscriptions as the page of a link gives them, for the check of a write's `If-Match`; finds the records of its two types of single-purpose
 * link, the request a link that confirms a sign-up is for and the address a link that manages
 * subscriptions is for, each going to its address alone, and answers whether each still stands; answers
 * which records a holding may be limited to as a mailing list; and declares its notice, the email that
 * asks for a sign-up to be confirmed. Its operations are in `routes/api/mailingLists.php`; the recipients a
 * broadcast goes to are answered by `MailingListRecipients`.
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
     * Declare the path parameter, the records' answers, the links' records, the limit's records and the notice.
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
