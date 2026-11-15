<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EventGround\RegistrationFacts;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Listeners\Registrations\TellRegistrationsOfMovedEvent;
use App\Models\Payments\Charge;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Registrations\RegistrationFactsReader;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\RegistrationPaidLines;
use App\Services\Registrations\RegistrationPathResolver;
use App\Services\Registrations\RegistrationQuotes;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\Registrations;
use App\Services\Registrations\RegistrationsReferenceHolder;
use App\Support\Api\PathRecords;
use App\Support\EventGround\EventTermsSettings;
use App\Support\Events\SeatsTaken;
use App\Support\Hooks\HookListeners;
use App\Support\Ledger\DueItem;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Payments\ChargeFollowUps;
use App\Support\People\PersonReferenceHolders;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * Registrations for events (docs/design.md EVT-3, EVT-6, EVT-7, AGE-6, MSG-2): who is registered for an
 * event, at what price, paid how, and canceled when.
 *
 * It fulfils the seam by which the calendar asks what events are to a person ({@see RegistrationFacts})
 * with {@see RegistrationFactsReader}. It adds the registrations not canceled to the seats an event has
 * taken; registers an event's seat and its materials as things anyone may ask the price of, and the
 * handler that confirms a registration once its lines are paid, for the kinds `classSeat` and
 * `materialsFee`; and registers what follows a charge of the origin `eventRegistration`: a charge that
 * failed or was dropped cancels the registrations it was for. It resolves the path parameter
 * `eventRegistrationId`, registers its holder of references to people for a merge, and declares the two
 * settings of an event's terms, the setting that names the waiver, and its four notices. It listens to
 * `event.canceled`, to cancel every registration of the event with a full refund, and to `event.changed`,
 * to tell each registration of a move.
 */
final class RegistrationsServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the seam of what events are to a person.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(RegistrationFacts::class, RegistrationFactsReader::class);
    }

    /**
     * Register with the seats, the price quote, the ledger and the charger, and declare the part's path
     * parameter, holder, settings and notices.
     */
    public function boot(): void
    {
        $this->app->make(SeatsTaken::class)->add('registrations', fn (array $eventKeys): array => $this->app->make(RegistrationReader::class)->seatsTaken($eventKeys));
        $things = $this->app->make(QuotableThings::class);
        $things->add(InvoiceLineKind::ClassSeat, fn (QuoteAsk $ask): ?DueItem => $this->app->make(RegistrationQuotes::class)->seat($ask));
        $things->add(InvoiceLineKind::MaterialsFee, fn (QuoteAsk $ask): ?DueItem => $this->app->make(RegistrationQuotes::class)->materials($ask));
        foreach ([InvoiceLineKind::ClassSeat, InvoiceLineKind::MaterialsFee] as $kind) {
            $this->app->make(PaidLineHandlers::class)->register($kind, fn (): PaidLineHandler => $this->app->make(RegistrationPaidLines::class));
        }
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::EventRegistration, function (Charge $charge): void {
            $this->app->make(Registrations::class)->undoFailed($charge);
        });

        $this->app->make(PathRecords::class)->register('eventRegistrationId', fn (): PathRecordResolver => $this->app->make(RegistrationPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(RegistrationsReferenceHolder::class));

        $settings = $this->app->make(SettingDeclarations::class);
        foreach ([...EventTermsSettings::declarations(), ...RegistrationSettings::declarations()] as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(EventTermsSettings::CANCEL_HOURS_BEFORE, SettingChecks::atLeast(0));
        $checks->add(EventTermsSettings::REFUND_AFTER_DEADLINE, SettingChecks::between(0, 100));
        $listeners = $this->app->make(HookListeners::class);
        $listeners->listen(CancelRegistrationsOfCanceledEvent::HOOK, CancelRegistrationsOfCanceledEvent::class);
        $listeners->listen(TellRegistrationsOfMovedEvent::HOOK, TellRegistrationsOfMovedEvent::class);
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (RegistrationNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
