<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Contracts\Permissions\RoleRequirements;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\CertificationState;
use App\Http\Resources\Certifications\CertificationRefresher;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Services\Notifications\NoticeValues;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;

/**
 * The holder a moment of a certification's period is told to (docs/design.md CERT-8, NTF-1): who the
 * hook `certification.expiring` or `certification.expired` names, with the certification's name, its
 * last day, the last day it can be renewed, how to renew it: the refresher program and its next session
 * with a link to the class, or that none is scheduled, and the permissions it carries, which stop with it
 * (CERT-8).
 *
 * The notice is sent after the hook, so its reason is checked first, as the holding stands now: nobody is
 * told of a person no longer there, of a holding revoked or renewed since, or of one that no longer stands
 * as the hook said, due for renewal or expired.
 */
final readonly class HolderOfCertificationMoment implements NotificationReceivers
{
    /** The parameter that names the certification. */
    public const string CERTIFICATION = 'certification';

    /** The parameter that gives the period's last day. */
    public const string EXPIRES_ON = 'expiresOn';

    /** The parameter that gives the last day it can be renewed. */
    public const string RENEW_BY = 'renewBy';

    /** The parameter that says, as a sentence, how to renew it. */
    public const string REFRESHER = 'refresher';

    /** The parameter that says which permissions it carries stop with it, a heading and one to a line; empty for one that carries none. */
    public const string CARRIES = 'carries';

    /** The parameter that says, a sentence for each, which roles of the holder that need it stop with it; empty for none. A role that keeps working without it is left out. */
    public const string ROLES = 'roles';

    /** The path of a session's page on the frontend, before its id. */
    private const string CLASS_PAGE_PATH = FrontendPaths::SESSION;

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'l, F j, Y';

    /** How the start of a class is written in the notice. */
    private const string START_WORDS = 'l, F j, Y \a\t g:i A';

    /**
     * @param  PersonRepository  $people  Finds the holder.
     * @param  CertificationHoldings  $holdings  Finds the holding and where it stands.
     * @param  CertificationRefreshers  $refreshers  The refresher program and its next session.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  SettingsReader  $settings  The organization's time zone.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  CertificationSources  $sources  The permissions the certification carries.
     * @param  RoleRequirements  $roles  The roles of the holder that need it.
     */
    public function __construct(
        private PersonRepository $people,
        private CertificationHoldings $holdings,
        private CertificationRefreshers $refreshers,
        private NoticeValues $values,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private CertificationSources $sources,
        private RoleRequirements $roles,
    ) {}

    /**
     * The holder, where the holding still stands as the hook said.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no person, holding or grant.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? throw new \LogicException("The hook {$hook->name->value} names no person, so the notification {$entry->key} has nobody to tell.");
        $holdingId = $hook->ids['certificationHoldingId'] ?? throw new \LogicException("The hook {$hook->name->value} names no holding.");
        $grantId = $hook->ids['certificationGrantId'] ?? throw new \LogicException("The hook {$hook->name->value} names no grant.");
        $person = $this->people->find($personId);
        $holding = $this->holdings->record($holdingId);
        if ($person === null || ! $holding instanceof CertificationHolding || $holding->revoked_at !== null) {
            return [];
        }
        $last = $this->holdings->lastGrants([$holding])[$holding->id] ?? null;
        if ($last === null || $last->public_id !== $grantId) {
            return [];
        }
        $standing = $this->holdings->getStatus($holding, $holding->certification, $last, $this->holdings->today());
        $stands = $hook->name === HookName::CertificationExpired ? CertificationState::Expired : CertificationState::DueForRenewal;
        if ($standing->state !== $stands || $standing->validUntil === null || $standing->renewableUntil === null) {
            return [];
        }
        $refresher = $this->refreshers->of([$holding->certification])[$holding->certification->id] ?? null;

        return [new NotificationTarget(Recipient::person($person), [
            ...$this->values->of($person, $hook),
            self::CERTIFICATION => $holding->certification->name,
            self::EXPIRES_ON => self::day($standing->validUntil),
            self::RENEW_BY => self::day($standing->renewableUntil),
            self::REFRESHER => $this->refresherWords($refresher),
            self::CARRIES => $this->carriesWords($holding->certification, $stands),
            self::ROLES => $this->rolesWords($holding, $stands),
        ])];
    }

    /**
     * What stops with it: a heading on a line of its own, then the permissions it carries in the
     * catalogue's order, one to a line, each by its summary, its short words for a member; the
     * last line ends the text, so what follows starts a line of its own. Empty for a certification that carries none.
     *
     * @param  Certification  $certification  The certification.
     * @param  CertificationState  $stands  Due for renewal, for the notice that it expires soon, or expired.
     */
    private function carriesWords(Certification $certification, CertificationState $stands): string
    {
        $carried = [];
        foreach ($this->sources->listGrantsByCertification([$certification])[$certification->id] ?? [] as $grant) {
            $carried[$grant->permission->value] = $grant->permission;
        }
        $lines = array_values(array_map(static fn (Permission $permission): string => $permission->words(), array_filter(Permission::cases(), static fn (Permission $permission): bool => isset($carried[$permission->value]))));
        if ($lines === []) {
            return '';
        }

        return "\n".($stands === CertificationState::Expired ? 'You have also lost:' : 'When it expires you also lose:')."\n".implode("\n", $lines)."\n";
    }

    /**
     * Which roles stop with it, a sentence for each role of the holder's that needs it (PRM-7, CERT-8), in
     * the order the roles were made; empty for none. A role that carries the global admin permission keeps
     * working, so it is left out.
     *
     * @param  CertificationHolding  $holding  The holding.
     * @param  CertificationState  $stands  Due for renewal, for the notice that it expires soon, or expired.
     */
    private function rolesWords(CertificationHolding $holding, CertificationState $stands): string
    {
        $words = [];
        foreach ($this->roles->listRolesRequiring([$holding->person_id], [$holding->certification_id])[$holding->person_id][$holding->certification_id] ?? [] as $role) {
            if ($this->roles->isStillWorking($role)) {
                continue;
            }
            $words[] = $stands === CertificationState::Expired ? "Your role {$role->name} has stopped working." : "Your role {$role->name} stops working when it expires.";
        }

        return implode(' ', $words);
    }

    /**
     * How to renew it, as a sentence or two.
     *
     * @param  ?CertificationRefresher  $refresher  The refresher program and its next session; null for none.
     */
    private function refresherWords(?CertificationRefresher $refresher): string
    {
        if ($refresher === null) {
            return 'Ask an admin how to renew it.';
        }
        $program = "To renew it, take the refresher program {$refresher->program->name}.";
        $session = $refresher->nextSession;
        if ($session === null) {
            return "{$program} No class of that program is scheduled yet.";
        }
        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);
        $starts = CarbonImmutable::instance($session->startsAt)->setTimezone(in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC')->format(self::START_WORDS);
        $frontend = FrontendLinks::of($this->frontendHome);

        return "{$program} Its next class starts {$starts}".($frontend->isSet() ? ': '.$frontend->to(self::CLASS_PAGE_PATH.$session->id->value) : '.');
    }

    /**
     * A day in words.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    private static function day(string $day): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($date === false) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $date->format(self::DAY_WORDS);
    }
}
