<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessAgeLines;
use App\Contracts\Access\AccessAgreements;
use App\Contracts\Access\AccessHours;
use App\Contracts\Access\AccessImports;
use App\Contracts\Access\AccessPlans;
use App\Contracts\Access\AccessPresence;
use App\Contracts\Access\AccessRules;
use App\Contracts\Access\AccessUnlocks;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Access\AccessSettings;
use App\Support\People\PeopleSettings;
use App\Support\System\SystemSettings;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\StaticSettings;

/**
 * What the decider reads for the agreements and age, and of plans and areas' hours, for a unit test of it:
 * everyone current in every agreement, every band alone, no band and no guardian, nobody from the import, the
 * settings at their defaults, the organization's days in UTC, a plan of every area at every hour with no
 * area's hours, no plugin's rule, and no span a door is kept unlocked for, each as a test changes it.
 */
final readonly class ScriptedStepsFiveAndSix
{
    public ScriptedAccessAgreements $agreements;

    public ScriptedAccessAgeLines $ageLines;

    public ScriptedPersonAges $ages;

    public ScriptedGuardianshipRepository $guardians;

    public ScriptedAccessPresence $presence;

    public StaticSettings $settings;

    public ScriptedAccessImports $imports;

    public MembershipDays $days;

    public ScriptedAccessPlans $plans;

    public ScriptedAccessHours $hours;

    public ScriptedAccessRules $rules;

    public ScriptedAccessUnlocks $unlocks;

    /**
     * Everything passing.
     */
    public function __construct()
    {
        $this->agreements = new ScriptedAccessAgreements;
        $this->ageLines = new ScriptedAccessAgeLines;
        $this->ages = new ScriptedPersonAges;
        $this->guardians = new ScriptedGuardianshipRepository;
        $this->presence = new ScriptedAccessPresence;
        $this->settings = new StaticSettings([
            AccessSettings::GUARDIAN_PRESENCE_SECONDS => AccessSettings::DEFAULT_GUARDIAN_PRESENCE_SECONDS,
            AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM => '',
            AccessSettings::DOOR_UNLOCK_MAX_SECONDS => AccessSettings::DEFAULT_DOOR_UNLOCK_MAX_SECONDS,
            PeopleSettings::TIME_ZONE => SystemSettings::DEFAULT_ORGANIZATION_TIME_ZONE,
        ]);
        $this->imports = new ScriptedAccessImports;
        $this->days = new MembershipDays(new StoppedClock(new \DateTimeImmutable('@0')), $this->settings);
        $this->plans = new ScriptedAccessPlans;
        $this->hours = new ScriptedAccessHours;
        $this->rules = new ScriptedAccessRules;
        $this->unlocks = new ScriptedAccessUnlocks;
    }

    /**
     * The decider's last arguments, in its order.
     *
     * @return array{0: AccessAgreements, 1: AccessAgeLines, 2: PersonAges, 3: GuardianshipRepository, 4: AccessPresence, 5: SettingsReader, 6: AccessImports, 7: MembershipDays, 8: AccessPlans, 9: AccessHours, 10: AccessRules, 11: AccessUnlocks}
     */
    public function parts(): array
    {
        return [$this->agreements, $this->ageLines, $this->ages, $this->guardians, $this->presence, $this->settings, $this->imports, $this->days, $this->plans, $this->hours, $this->rules, $this->unlocks];
    }
}
