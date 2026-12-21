<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\NotificationRoles;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Imports\ImportRunRecord;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;
use App\Support\System\SystemSettings;
use Psr\Log\LoggerInterface;

/**
 * The notice that tells the Membership role what an import run made from its source (docs/design.md MIG-2,
 * MIG-22, CERT-12, NTF-1): how many plans, how many certifications and how many programs, with a link to the run's page, so an
 * admin tidies them. A run that wrote, and made at least one, tells each holder of the role once, by the part
 * itself and by no hook, under the run's id as the origin, so a run tried again tells nobody twice; a dry run
 * tells nobody. It is about the admin's own work, so it cannot be turned off.
 */
final readonly class ImportRecordsMadeNotices
{
    /** A run made plans, certifications or programs from its source. */
    public const string RECORDS_MADE = 'imports.recordsMade';

    /** The parameter that names the source. */
    public const string SOURCE = 'source';

    /** The parameter that says how many plans the run made. */
    public const string MADE_PLANS = 'madePlans';

    /** The parameter that says how many certifications the run made. */
    public const string MADE_CERTIFICATIONS = 'madeCertifications';

    /** The parameter that says how many programs the run made. */
    public const string MADE_PROGRAMS = 'madePrograms';

    /** The parameter that is the link to the run's page. */
    public const string RUN_PAGE = 'runPage';

    /**
     * @param  Notifier  $notifier  Sends each notice.
     * @param  NotificationRoles  $roles  Who holds the Membership role.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private Notifier $notifier,
        private NotificationRoles $roles,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private LoggerInterface $log,
    ) {}

    /**
     * The notice.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $words = 'Hello {name}. The import from {source} made {madePlans} plans, {madeCertifications} certifications and {madePrograms} programs from what it found there, so that nothing waits on a hand-drawn map. Each is listed on the run\'s page: {runPage}. Check each plan\'s grace, price and who may buy it, each certification\'s area, and each program\'s prices, seats and the certification it grants, and mark any group that is not a certification.';

        return [new NotificationEntry(
            key: self::RECORDS_MADE,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::MembershipAndAccount,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('The import made plans, certifications and programs', $words), Wording::short($words)],
            samples: [
                ...NoticeValues::SAMPLES,
                self::SOURCE => 'Sample source',
                self::MADE_PLANS => '2',
                self::MADE_CERTIFICATIONS => '14',
                self::MADE_PROGRAMS => '9',
                self::RUN_PAGE => 'https://members.example.org/admin/plugins/3vQ8mW2p/runs/7kD2fH9s',
            ],
        )];
    }

    /**
     * Tell each holder of the Membership role what a run made, where it wrote and made any; a person the
     * notifier reaches on no channel is passed over.
     *
     * @param  ImportRunRecord  $run  The run, ended.
     * @param  InstalledPlugin  $source  Its source.
     * @param  array{plans: int, certifications: int, programs: int}  $made  How many of each it made.
     * @return int How many people it was handed to.
     */
    public function tell(ImportRunRecord $run, InstalledPlugin $source, array $made): int
    {
        if ($run->dryRun || $made['plans'] + $made['certifications'] + $made['programs'] === 0) {
            return 0;
        }
        $page = FrontendLinks::of($this->frontendHome)->to(FrontendPaths::with(FrontendPaths::ADMIN_IMPORT_RUN, ['pluginId' => $source->id->value, 'importRunId' => $run->publicId->value]));
        $told = 0;
        foreach ($this->roles->holdersOfRoles([StartingRoles::keyOf(StartingRoles::MEMBERSHIP) ?? throw new \LogicException('The membership role is a starting role with a key.')]) as $person) {
            try {
                $this->notifier->send(self::RECORDS_MADE, new NotificationTarget(Recipient::person($person), [
                    'name' => $person->display_name,
                    'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
                    self::SOURCE => $source->name(),
                    self::MADE_PLANS => (string) $made['plans'],
                    self::MADE_CERTIFICATIONS => (string) $made['certifications'],
                    self::MADE_PROGRAMS => (string) $made['programs'],
                    self::RUN_PAGE => $page,
                ]), self::RECORDS_MADE.'.'.$run->publicId->value);
                $told++;
            } catch (MessageNotYetSent) {
                $this->log->warning('A notice of what an import run made waits for a transport that could not take it now', ['importRunId' => $run->publicId->value, 'personId' => $person->public_id]);
            }
        }

        return $told;
    }
}
