<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Access\AccessRegistrations;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Enums\Sessions\RegistrationState;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Services\Access\CredentialScan;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\AskedAgreements;
use App\Services\Agreements\PlaceAgreementsReader;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Areas\AreaChain;
use App\Support\Refusal;
use App\Support\Registrations\MadeSignatureRequest;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * A signature request made at a check-in tablet, or at a wall display whose screen is Sign an agreement,
 * read here as a tablet (HW-11, HW-12, HW-14, AGR-6, ACC-30): the person scans a badge or a session pass
 * and is asked to sign, whole and on its own page, the first agreement the tablet's place requires that
 * they are not current in.
 *
 * The place is the area the tablet is located at, or its tool's, with every area above it, after the
 * agreements for entering the building and using tools; a tablet located nowhere asks those and what every
 * area at the top lists, and whether it is pointed at a class does not matter. It takes a badge and a pass
 * that works (EVT-35) and never an access card, whatever its record reads (ACC-24): anything else is a code
 * that belongs to nobody. The text goes to {@see CredentialScan} alone, inside the operation's transaction,
 * which claims a badge's code; every refusal is of a type that fails, so the check-in class's failure limit
 * counts it and the transaction rolls back, and a badge's code is used only where a request is made. The
 * one decider of entry ({@see AccessDecision}) is not asked: this says who signs, never whether they may
 * come in. Nothing is recorded but the request and the signature once given, nothing of the credential but
 * its type; each refused scan writes one warning with its refusal's code and reason, and nothing of the
 * text or the person is kept, logged or put in a refusal.
 */
final readonly class HardwareSignatureRequests
{
    /** The types of credential a tablet takes to make a request, whatever its record reads beside them. */
    private const array TAKEN = [AccessCredentialType::Badge, AccessCredentialType::SessionPass];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the scan and the request are made in. Its default connection is asked at each call.
     * @param  CredentialScan  $scan  Whose the text is, and its use.
     * @param  SessionDays  $days  The moment now.
     * @param  AccessRegistrations  $registrations  The registration a pass is for, as the access check reads it.
     * @param  SessionRepository  $sessions  Whether a pass's class is over.
     * @param  PlaceAgreementsReader  $requirements  The agreements a place requires, as a door there asks them.
     * @param  AgreementSignatures  $signatures  Whether the person is current in each.
     * @param  AskedAgreements  $asked  Which of them are asked of the person.
     * @param  SignatureRequests  $requests  Makes the request.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CredentialScan $scan,
        private SessionDays $days,
        private AccessRegistrations $registrations,
        private SessionRepository $sessions,
        private PlaceAgreementsReader $requirements,
        private AgreementSignatures $signatures,
        private AskedAgreements $asked,
        private SignatureRequests $requests,
        private LoggerInterface $log,
    ) {}

    /**
     * Make a code for the person whose badge or session pass a tablet scanned, to sign the first agreement its
     * place requires that they are not current in now.
     *
     * @param  Hardware  $tablet  The check-in tablet the key stands for, not retired.
     * @param  string  $presented  The text as it was scanned, a secret.
     * @param  ActedBy  $by  The tablet's key.
     * @return MadeSignatureRequest|Refusal A refusal: `credentialNotAccepted` with its reason; `alreadySigned`
     *                                      for a person with nothing left to sign there; `permissionMissing`
     *                                      and `notFound` as {@see SignatureRequests::makeHardwareCode()} gives them.
     */
    public function make(Hardware $tablet, #[\SensitiveParameter] string $presented, ActedBy $by): MadeSignatureRequest|Refusal
    {
        $made = $this->connections->connection()->transaction(function () use ($tablet, $presented, $by): MadeSignatureRequest|Refusal {
            $types = array_values(array_filter($tablet->credentialTypes(), static fn (AccessCredentialType $type): bool => in_array($type, self::TAKEN, true)));
            $scanned = $this->scan->scan($presented, $this->days->now(), false, $types);
            if ($scanned->person === null || $scanned->type === null || ! in_array($scanned->type, $types, true)) {
                return self::notAccepted(CredentialNotAcceptedReason::CredentialUnknown);
            }
            if ($scanned->refusal !== null) {
                return self::notAccepted(CredentialNotAcceptedReason::of($scanned->refusal));
            }
            $person = $scanned->person;
            if ($scanned->type === AccessCredentialType::SessionPass) {
                $person = $this->personOfPass($scanned->credentialKey);
                if ($person === null) {
                    return self::notAccepted(CredentialNotAcceptedReason::CredentialUnknown);
                }
            }
            $agreement = $this->firstLeft($tablet, $person);
            if ($agreement === null) {
                return new Refusal(RefusalCode::AlreadySigned, 'You have nothing to sign here.', 'The person is current in every agreement the tablet\'s place requires.');
            }

            return $this->requests->makeHardwareCode($person, $agreement, $scanned->type, $by);
        });
        if ($made instanceof Refusal) {
            $this->log->warning('Scan refused at a check-in tablet', [
                'hardwareId' => $tablet->public_id,
                'code' => $made->codeText(),
                ...($made->reason === null ? [] : ['reason' => $made->reason->value]),
            ]);
        }

        return $made;
    }

    /**
     * The chain of the place of each tablet some keys stand for, read now in a fixed number of statements
     * however many keys: the area each is located at with every area above it, nearest first; an empty chain
     * for a tablet located nowhere, which asks what every area at the top lists.
     *
     * @param  list<int>  $keyKeys  The keys' row keys.
     * @return array<int, AreaChain> By the keys' row keys; a key that is gone, or names no piece on file, is
     *                               left out.
     */
    public function chainsOfKeys(array $keyKeys): array
    {
        $keys = $keyKeys === [] ? [] : IntegrationKey::query()->whereKey($keyKeys)->whereNotNull('hardware_id')->get(['id', 'hardware_id'])->all();
        $pieces = $keys === [] ? [] : Hardware::query()->whereKey(array_values(array_unique(array_map(static fn (IntegrationKey $key): int => (int) $key->hardware_id, $keys))))->get(['id', 'area_id', 'tool_id'])->keyBy('id')->all();
        $toolKeys = array_values(array_unique(array_filter(array_map(static fn (Hardware $piece): ?int => $piece->tool_id, $pieces))));
        $toolAreas = [];
        foreach ($toolKeys === [] ? [] : Tool::query()->whereKey($toolKeys)->get(['id', 'area_id']) as $tool) {
            $toolAreas[$tool->id] = $tool->area_id;
        }
        $placeOf = static fn (Hardware $piece): ?int => $piece->area_id ?? ($piece->tool_id === null ? null : ($toolAreas[$piece->tool_id] ?? null));
        $areaKeys = array_values(array_unique(array_filter(array_map($placeOf, $pieces))));
        $areas = $areaKeys === [] ? [] : Area::query()->whereKey($areaKeys)->get()->keyBy('id')->all();
        $above = Area::above(array_values($areas));
        $chains = [];
        foreach ($keys as $key) {
            $piece = $pieces[(int) $key->hardware_id] ?? null;
            if ($piece === null) {
                continue;
            }
            $placeKey = $placeOf($piece);
            $area = $placeKey === null ? null : ($areas[$placeKey] ?? null);
            $chains[$key->id] = $area === null ? new AreaChain([]) : AreaChain::of($area, $above);
        }

        return $chains;
    }

    /**
     * The person of the registration a pass is for, while the pass works as EVT-35 has it and the access
     * check reads it ({@see AccessRegistrations::findBySessionPass()}): the registration confirmed and not
     * refunded, its class neither canceled nor over; null otherwise.
     *
     * @param  ?int  $sessionPassKey  The pass's row key, as its resolver answered it.
     *
     * @throws \LogicException When a pass found names no registration on record, which nothing writes.
     */
    private function personOfPass(?int $sessionPassKey): ?Person
    {
        $access = $sessionPassKey === null ? null : $this->registrations->findBySessionPass($sessionPassKey);
        $registration = $access === null ? null : Registration::query()->whereKey($access->registrationKey)->first();
        if ($access === null || $registration === null) {
            throw new \LogicException('A session pass found names a registration on record.');
        }
        if ($access->state !== RegistrationState::Confirmed || $access->sessionCanceled || $access->refunded
            || $this->sessions->isOver(Session::query()->whereKey($registration->session_id)->firstOrFail())) {
            return null;
        }
        $person = Person::query()->whereKey($registration->person_id)->first();

        return $person === null || $person->isMerged() ? null : $person;
    }

    /**
     * The first agreement the tablet's place requires, in the place's order, asked of the person, that they
     * are not current in now, by the agreements part's one rule; null where they are current in all asked of
     * them.
     *
     * @param  Hardware  $tablet  The tablet.
     * @param  Person  $person  The person.
     */
    private function firstLeft(Hardware $tablet, Person $person): ?Document
    {
        $toolArea = $tablet->area_id === null && $tablet->tool_id !== null ? Tool::query()->whereKey($tablet->tool_id)->value('area_id') : null;
        $placeKey = $tablet->area_id ?? (is_numeric($toolArea) ? (int) $toolArea : null);
        $area = $placeKey === null ? null : Area::query()->whereKey($placeKey)->first();
        $now = $this->days->now();
        $agreements = $this->asked->of($person, $this->requirements->agreementsAt($area === null ? new AreaChain([]) : $area->chain()), $now);
        $current = $agreements === [] ? [] : $this->signatures->currentIn($person, $agreements, $now);
        foreach ($agreements as $agreement) {
            if (! ($current[$agreement->id] ?? false)) {
                return $agreement;
            }
        }

        return null;
    }

    /**
     * The refusal of a code not taken, which names nobody, in words to the person at the tablet.
     *
     * @param  CredentialNotAcceptedReason  $reason  Why.
     */
    private static function notAccepted(CredentialNotAcceptedReason $reason): Refusal
    {
        $words = match ($reason) {
            CredentialNotAcceptedReason::CredentialUnknown => 'This code is not known. Show your badge or your pass again.',
            CredentialNotAcceptedReason::BadgeExpired => 'This badge code has run out. Open your badge again and show the new code.',
            CredentialNotAcceptedReason::BadgeReplayed => 'This badge code was used already. Show the new code on your badge.',
            CredentialNotAcceptedReason::EnrollmentRevoked => 'This badge is from a phone that is no longer set up. Set up your badge again, then scan it.',
        };

        return new Refusal(RefusalCode::CredentialNotAccepted, $words, 'The scanned code was not accepted; reason says why.', reason: $reason);
    }
}
