<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\NamedLock;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Support\Imports\ImportedPerson;
use App\Support\Imports\ImportTally;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Records the subscription a source's record of a person names, which a payment company runs itself for the
 * person's membership, through the legacy subscriptions part, once every person and membership of the run is
 * placed, each record in a transaction of its own (MIG-36, PAY-53, MIG-3).
 *
 * The subscription is the payment company's: it is recorded under the one payment plugin in use that declares
 * it reports subscriptions, and with none or two the record's subscription is listed as not placed, since
 * nothing here guesses which company runs it (P3). A record that gives no id records nothing; an id that two
 * records of the run give is recorded for neither, each listed, so one wrong id at the source moves nobody's
 * payments to another person; one recorded here for another person, by an import, a match by email or an
 * admin, is listed and left; a person whose record is not placed is listed already; a person with no
 * membership in force has the subscription listed, since it would pay for nothing. A subscription made is
 * linked by the import, names the membership in force that covers the person, and keeps the payer's email
 * address the source holds, which the matching of payments reads (PAY-55), one that is not an address not
 * kept and listed beside the record; one found by its id for the same person is brought up to date as the
 * legacy subscriptions part says, so a run brought again writes nothing. Nothing is announced (MIG-22).
 */
final readonly class ImportedLegacySubscriptions
{
    /** How long a record waits for the person's lock, held while a payment's notice is matched to them, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  Each record's transaction. Its default connection is asked at each call.
     * @param  PluginRegistry  $registry  The payment plugins in use.
     * @param  ImportLinks  $links  The person a record is linked to.
     * @param  LegacySubscriptions  $subscriptions  Finds, makes and brings up to date the subscriptions.
     * @param  NamedLock  $locks  Each person's lock while a subscription is linked to them.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PluginRegistry $registry,
        private ImportLinks $links,
        private LegacySubscriptions $subscriptions,
        private NamedLock $locks,
    ) {}

    /**
     * Record the subscriptions the records of people of a run name.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, where an address is corrected.
     * @param  list<ImportedRecord>  $records  The records of people read.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function placeAll(int $pluginId, string $sourceName, array $records, ImportTally $tally): void
    {
        $carried = [];
        foreach ($records as $record) {
            $imported = ImportedPerson::from($record);
            if (! is_string($imported) && $imported->subscriptionReference !== null) {
                $carried[] = $imported;
            }
        }
        if ($carried === []) {
            return;
        }
        $held = array_count_values(array_map(static fn (ImportedPerson $imported): string => (string) $imported->subscriptionReference, $carried));
        $reporting = $this->reportingPlugins();
        foreach ($carried as $imported) {
            $this->place($pluginId, $sourceName, $imported, $reporting, ($held[(string) $imported->subscriptionReference] ?? 0) > 1, $tally);
        }
    }

    /**
     * Record the subscription one record names.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  ImportedPerson  $imported  The record, which names one.
     * @param  list<InstalledPlugin>  $reporting  The payment plugins in use that report subscriptions.
     * @param  bool  $heldTwice  Whether another record of the run gives the same id.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function place(int $pluginId, string $sourceName, ImportedPerson $imported, array $reporting, bool $heldTwice, ImportTally $tally): void
    {
        $link = $this->links->find($pluginId, ImportLinkType::Person, $imported->externalId);
        $person = $link === null ? null : Person::query()->whereKey($link->localId())->first();
        if ($person === null) {
            // The person's own record is listed as not placed already.
            $tally->legacySubscription(false);

            return;
        }
        $pluginKey = count($reporting) === 1 ? $reporting[0]->recordId : null;
        $why = match (true) {
            $reporting === [] => 'Its legacy subscription is not recorded: no payment plugin in use reports subscriptions.',
            $pluginKey === null => 'Its legacy subscription is not recorded: more than one payment plugin in use reports subscriptions, and none is chosen for it.',
            $heldTwice => 'Its legacy subscription is not recorded: another record of the source gives the same subscription id, so it is recorded for neither.',
            default => null,
        };
        if ($why !== null) {
            $this->notPlaced($imported, $person, $why, $tally);

            return;
        }
        $payerEmail = $imported->subscriptionPayerEmail;
        if ($payerEmail !== null && filter_var($payerEmail, FILTER_VALIDATE_EMAIL) === false) {
            $payerEmail = null;
            $tally->difference(ImportTally::LEGACY_SUBSCRIPTION_TYPE, $imported->externalId, 'Its legacy subscription\'s payer email address is not an email address, so it is not kept.', $person->id, PeopleImport::personLine("Correct it at {$sourceName}", ImportStepPlace::Source));
        }
        $reference = (string) $imported->subscriptionReference;
        try {
            $outcome = $this->connections->connection()->transaction(function () use ($pluginKey, $person, $reference, $payerEmail): ImportOutcome|string {
                if (! $this->locks->acquireForTransaction(LegacySubscriptions::personLock($person->id), self::LOCK_WAIT_SECONDS)) {
                    return 'Its legacy subscription is not recorded: a payment for the same person was being matched past the wait. The next run records it.';
                }
                $found = $this->subscriptions->byReference($pluginKey, $reference);
                if ($found !== null && $found->person_id !== $person->id) {
                    return 'Its legacy subscription is recorded here for another person, so it is not recorded for this one.';
                }
                if ($found !== null) {
                    return $this->subscriptions->followImport($found, $payerEmail) ? ImportOutcome::Changed : ImportOutcome::Unchanged;
                }
                $membership = $this->subscriptions->membershipCovering($person);
                if ($membership === null) {
                    return 'Its legacy subscription is not recorded: the person holds no membership in force here.';
                }
                $this->subscriptions->recordFromImport($pluginKey, $person, $membership, $reference, $payerEmail);

                return ImportOutcome::Made;
            });
        } catch (UniqueConstraintViolationException) {
            // A payment's notice recorded the same id for someone at the same moment.
            $outcome = 'Its legacy subscription is recorded here for another person, so it is not recorded for this one.';
        }
        if (is_string($outcome)) {
            $this->notPlaced($imported, $person, $outcome, $tally);

            return;
        }
        $tally->legacySubscription(true);
        $tally->count($outcome);
    }

    /**
     * List a record's subscription as not placed, by the person it is about.
     *
     * @param  ImportedPerson  $imported  The record.
     * @param  Person  $person  The person it is about.
     * @param  string  $why  Why, for an admin; it names nobody.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function notPlaced(ImportedPerson $imported, Person $person, string $why, ImportTally $tally): void
    {
        $tally->legacySubscription(false);
        $tally->unplaced(ImportTally::LEGACY_SUBSCRIPTION_TYPE, $imported->externalId, $why, false, $person->id, PeopleImport::personLine("Look at the subscription on the person's page", ImportStepPlace::Here));
    }

    /**
     * The payment plugins in use that declare they report the subscriptions their company runs itself.
     *
     * @return list<InstalledPlugin>
     */
    private function reportingPlugins(): array
    {
        return array_values(array_filter(
            $this->registry->ofCapability(Capability::PaymentInterface),
            static fn (InstalledPlugin $plugin): bool => $plugin->can(PaymentAbility::ReportsSubscriptions),
        ));
    }
}
