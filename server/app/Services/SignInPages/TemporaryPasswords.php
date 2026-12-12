<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\HookAnnouncer;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\Permissions\RoleGrantReader;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SignInPages\MadeTemporaryPassword;
use App\Support\SignInPages\SignInPagesSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * A temporary password an admin sets for a person (docs/design.md SEC-69, SEC-20, SEC-21, AUD-9, NTF-9): the
 * one place one is made.
 *
 * The server makes it from the system's random source: lowercase letters and digits without the ones that
 * look alike, sixteen of them, or the person's least length where that is longer, so it is easy to read out
 * and type. It is kept as a hash in place of the person's password, with the moment it ends, which the
 * setting `temporaryPasswordDays` gives, and handed back once; nothing keeps it. In the same transaction every
 * sign-in session of the person ends and every unused link of theirs is used up, as a change of password
 * does but the two that a change leaves (R201), and `temporaryPassword.set` is announced, which tells the
 * person on every channel they have. The trail records the password's change, by whom, and never its value,
 * since the hash is of the secret class.
 *
 * Nobody sets their own. It is refused for a person with no sign-in address, who could not sign in with it,
 * and for a system admin, whose way back in is the command line tool (OPS-31). For a person who holds a
 * permission through a role or a certification, only a caller who is a system admin sets one, as for a
 * sign-in address (MEM-21), since signing in with it hands the role to whoever knows it.
 */
final readonly class TemporaryPasswords
{
    /** The characters a temporary password is made of: lowercase letters and digits, none that look alike. */
    private const string ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** The length of a temporary password, where the person's least length asks no more. */
    public const int LENGTH = 16;

    /**
     * @param  ConnectionResolverInterface  $connections  The one transaction. Its default connection is asked at each call.
     * @param  Passwords  $passwords  Keeps it, and the person's least length.
     * @param  SignInSessionRepository  $sessions  Ends the person's sessions.
     * @param  SignInLinks  $links  Uses up the person's links.
     * @param  SignInAddressRepository  $signInAddresses  Whether the person has a sign-in address.
     * @param  RoleGrantReader  $holdings  Whether the person is a system admin or holds a role.
     * @param  ResponsiblePerson  $responsible  Whether the caller names their own record.
     * @param  HookAnnouncer  $hooks  Announces it.
     * @param  RandomSource  $random  Makes it.
     * @param  SettingsReader  $settings  How long it lasts.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Where it is logged, without the value.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Passwords $passwords,
        private SignInSessionRepository $sessions,
        private SignInLinks $links,
        private SignInAddressRepository $signInAddresses,
        private RoleGrantReader $holdings,
        private ResponsiblePerson $responsible,
        private HookAnnouncer $hooks,
        private RandomSource $random,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Set a temporary password for the person, in one transaction joined to the caller's.
     *
     * @param  Person  $person  The person.
     * @param  ActedBy  $by  Who sets it.
     * @param  bool  $bySystemAdmin  Whether the caller holds the global admin permission.
     * @return MadeTemporaryPassword|Refusal The password and when it ends; a refusal with code `ownRecord` for the
     *                                       caller's own record, `noSignInAddress` for a person with none,
     *                                       `systemAdminRecord` for a system admin, or `roleHolder` for a person who
     *                                       holds a role or a certification's permission and a caller who is not a
     *                                       system admin.
     */
    public function set(Person $person, ActedBy $by, bool $bySystemAdmin): MadeTemporaryPassword|Refusal
    {
        $refusal = $this->refusalFor($person, $by, $bySystemAdmin);
        if ($refusal !== null) {
            return $refusal;
        }
        $password = $this->make($person);
        $until = CarbonImmutable::instance($this->clock->now())->utc()->addDays($this->settings->integer(SignInPagesSettings::TEMPORARY_PASSWORD_DAYS));

        return $this->connections->connection()->transaction(function () use ($person, $password, $until): MadeTemporaryPassword {
            $this->passwords->setTemporary($person, $password, $until);
            $ended = $this->sessions->endPersonBrowserSessions($person, SignInSessionEnd::PasswordChanged);
            $this->links->useUpUnusedOf($person, LinkType::UndoSignInAddress, LinkType::MessageAddress);
            $this->hooks->announce(HookName::TemporaryPasswordSet, ['personId' => $person->public_id]);
            $this->log->info('Temporary password set', ['personId' => $person->public_id, 'sessionsEnded' => $ended]);

            return new MadeTemporaryPassword($password, $until);
        });
    }

    /**
     * Why a temporary password may not be set for the person; null where it may.
     *
     * @param  Person  $person  The person.
     * @param  ActedBy  $by  Who sets it.
     * @param  bool  $bySystemAdmin  Whether the caller holds the global admin permission.
     */
    private function refusalFor(Person $person, ActedBy $by, bool $bySystemAdmin): ?Refusal
    {
        if ($this->responsible->is($by, $person->id)) {
            return new Refusal(RefusalCode::OwnRecord, 'You cannot set a temporary password for yourself. Change your password on your own sign-in page.', 'Nobody sets their own temporary password (SEC-69).');
        }
        if ($this->signInAddresses->findForPerson($person) === null) {
            return new Refusal(RefusalCode::NoSignInAddress, 'This person has no sign-in address, so a password would not let them sign in. Give them a sign-in address first.', 'The person has no sign-in address (SEC-69, MEM-20).');
        }
        $holdings = $this->holdings->of($person->id);
        if ($holdings->gives(Permission::SystemGlobalAdmin)) {
            return new Refusal(RefusalCode::SystemAdminRecord, 'This person is a system admin. Their sign-in is restored from the server\'s command line.', 'A system admin is given a one-time link by `mh admin add`, never a temporary password (SEC-69, OPS-31).');
        }
        if (! $bySystemAdmin && $holdings->holdsAnySource()) {
            return new Refusal(RefusalCode::RoleHolder, 'This person has admin permissions, so a system admin sets their temporary password.', 'The person holds a permission through a role or a certification, and a temporary password then needs system.globalAdmin as well (SEC-69).');
        }

        return null;
    }

    /**
     * A new temporary password for the person: random characters of the alphabet, as many as the length, or
     * the person's least length where that is longer.
     *
     * @param  Person  $person  The person.
     */
    private function make(Person $person): string
    {
        $length = max(self::LENGTH, $this->passwords->minPasswordLength($person));
        $last = strlen(self::ALPHABET) - 1;
        $password = '';
        for ($i = 0; $i < $length; $i++) {
            $password .= self::ALPHABET[$this->random->integer(0, $last)];
        }

        return $password;
    }
}
