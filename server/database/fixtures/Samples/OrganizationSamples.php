<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\System\SystemSettings;
use Database\Fixtures\SampleAdminFixture;

/**
 * The first chapter of the sample set: the organization itself. Its name, its time zone and its
 * currency, the two lines of the public pages where the server declares their settings, and which of its
 * agreements is the waiver an event asks, so a person can register on a development site, each set
 * only where no value is stored, so an admin's own choice stands. The small set a test run loads leaves
 * them as they are, since every test of the run shares them. It finds the sample admin too, who acts
 * in the chapters after it, making them where they are not there yet ({@see SampleAdminFixture}).
 */
final readonly class OrganizationSamples implements SampleChapter
{
    /** The key of the set's agreement that is the waiver an event asks, one of {@see SampleSetWords::AGREEMENTS}. */
    public const string WAIVER = 'liabilityWaiver';

    /**
     * @param  SettingsStore  $settings  Writes the settings.
     * @param  StoredSettings  $stored  The snapshot of the settings, read afresh once they are set.
     * @param  SampleAdminFixture  $sampleAdmin  The sample admin.
     */
    public function __construct(
        private SettingsStore $settings,
        private StoredSettings $stored,
        private SampleAdminFixture $sampleAdmin,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'organization';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'settings of the organization';
    }

    /**
     * Set each setting that holds no value, for the whole set, and find the time zone and the sample
     * admin.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $set = $context->size->setsOrganization ? $this->settings() : 0;
        $this->stored->refresh();
        $context->zone = new \DateTimeZone($this->stored->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        $context->admin = $this->sampleAdmin->sampleAdmin();

        return $set;
    }

    /**
     * Set each of the organization's settings that holds no value, where the server declares it.
     *
     * @return int How many were set.
     *
     * @throws \LogicException When a setting refuses its sample value.
     */
    public function settings(): int
    {
        $values = [
            SystemSettings::ORGANIZATION_NAME => SampleSetWords::ORGANIZATION['name'],
            SystemSettings::ORGANIZATION_TIME_ZONE => SampleSetWords::ORGANIZATION['timeZone'],
            SystemSettings::ORGANIZATION_CURRENCY => SampleSetWords::ORGANIZATION['currency'],
            ...SampleSetWords::PUBLIC_LINES,
            SystemSettings::ORGANIZATION_POSTAL_ADDRESS => SampleSetWords::POSTAL_ADDRESS,
            SystemSettings::ORGANIZATION_REASONS_TO_JOIN => SampleSetWords::REASONS_TO_JOIN,
            SystemSettings::ORGANIZATION_ABOUT_TEACHING => SampleSetWords::ABOUT_TEACHING,
            RegistrationSettings::WAIVER_AGREEMENT => self::WAIVER,
        ];
        $set = 0;
        foreach ($values as $name => $value) {
            $declaration = $this->settings->declared($name);
            if ($declaration === null || $this->settings->view($declaration)->isSet) {
                continue;
            }
            if ($this->settings->set($declaration, $value) instanceof Refusal) {
                throw new \LogicException("The setting {$name} refused its sample value.");
            }
            $set++;
        }

        return $set;
    }

    /**
     * The chapter does nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * The chapter adds nothing later.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }
}
