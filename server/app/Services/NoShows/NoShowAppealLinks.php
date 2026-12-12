<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Support\Refusal;
use App\Support\SignIn\LinkSubject;
use App\Support\System\SystemSettings;

/**
 * The single-purpose link that appeals one no-show (docs/design.md EVT-22, SEC-32): it reads that one
 * registration and its no-show, and appeals it once. It goes to the person registered, never to whoever
 * registered them, and works while the no-show counts, no appeal of it is on file and appeals of it are
 * open, so the appeal spends it in the appeal's own transaction. It opens a page of the frontend with the
 * secret in its query, never its path (LOG-3), and opening it changes nothing. A link is made only in the
 * worker that sends the notice it is in, and never while the migration of the appeals is pending.
 */
final readonly class NoShowAppealLinks
{
    /** The path of the frontend's page the link opens. */
    public const string PATH = '/noShowAppeals/open';

    /**
     * @param  SinglePurposeLinkRepository  $links  Issues the link.
     * @param  NoShowLadder  $ladder  Whether the no-show counts.
     * @param  NoShowAppealStatusService  $standings  When appeals of it close, and the appeal on file.
     * @param  RegistrationBlockTerms  $terms  The moment now.
     * @param  SettingsReader  $settings  The frontend's address.
     * @param  NoShowAppealsTable  $table  Whether the appeals' records are there yet.
     */
    public function __construct(
        private SinglePurposeLinkRepository $links,
        private NoShowLadder $ladder,
        private NoShowAppealStatusService $standings,
        private RegistrationBlockTerms $terms,
        private SettingsReader $settings,
        private NoShowAppealsTable $table,
    ) {}

    /**
     * The address of the link of a no-show, made now; null where no frontend's address is set, the
     * migration of the appeals is pending, or the no-show cannot be appealed.
     *
     * @param  Registration  $registration  The registration, a no-show.
     */
    public function link(Registration $registration): ?string
    {
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');
        if ($frontend === '' || ! $this->table->isThere()) {
            return null;
        }
        $secret = $this->links->issue(SinglePurposeLinkType::NoShowAppeal, $registration->public_id);

        return $secret instanceof Refusal ? null : $frontend.self::PATH.'?secret='.rawurlencode($secret);
    }

    /**
     * A no-show a link is issued for, with the person registered, whom it goes to.
     *
     * @param  string  $registrationId  The registration's public id.
     */
    public function subject(string $registrationId): ?LinkSubject
    {
        $registration = Registration::query()->where('public_id', $registrationId)->first();
        $person = $registration === null ? null : Person::query()->whereKey($registration->person_id)->first();

        return $registration === null || $person === null ? null : new LinkSubject($registration, $person);
    }

    /**
     * Whether the link of a no-show still works: it counts, no appeal of it is on file, and appeals of it
     * are open.
     *
     * @param  string  $registrationId  The registration's public id.
     */
    public function stands(string $registrationId): bool
    {
        if (! $this->table->isThere()) {
            return false;
        }
        $registration = Registration::query()->where('public_id', $registrationId)->first();
        $person = $registration === null ? null : Person::query()->whereKey($registration->person_id)->first();
        if ($registration === null || $person === null) {
            return false;
        }
        $counts = false;
        foreach ($this->ladder->getByPerson([$person])[$person->id] as $noShow) {
            $counts = $counts || ($noShow->registration->id === $registration->id && $noShow->counts);
        }
        $standing = $this->standings->of([$registration->id => $registration], [$registration->id => $counts])[$registration->id];

        return $counts && $standing->appeal === null && $standing->closesAt !== null && $standing->closesAt > $this->terms->now();
    }
}
