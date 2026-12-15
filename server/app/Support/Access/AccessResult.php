<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;

/**
 * The one decider's answer (docs/design.md ACC-1, ACC-2, ACC-3): allowed or not, every reason it found
 * in the order of ACC-2's steps, and what an allowed answer also tells the person. An answer that allows
 * holds no reason; one that refuses holds at least one, and no notice. A session pass refused for its time
 * also says when its next window opens, or that none is left, and one refused for its registration says
 * whether it was the class that was canceled, or the seat that was refunded whole, so a reader can say
 * which (EVT-34, EVT-35). A member refused for the hours also says when the place next opens for them
 * within 7 days, or that it does not (ACC-16). One refused for
 * certifications says what lacks of each, so a reader and the portal can say what to do (CERT-2, P11). One
 * refused for agreements names each the place requires that the person is not current in; one refused for
 * age, whether the date of birth is missing or from what age the place lets people in; one refused for a
 * guardian, whether none is on record (ACC-2 steps 5 and 6). One refused by a plugin's rule says, for each
 * rule that denied or failed, its plugin's name, its own code and its words for the log (ACC-2 step 8). Any
 * answer says whether the agreements were not asked (MIG-24).
 */
final readonly class AccessResult
{
    /**
     * @param  bool  $allowed  Whether the person may come in.
     * @param  list<AccessReason>  $reasons  Why not, in the order of ACC-2's steps; empty when allowed.
     * @param  ?AccessNotice  $notice  What an allowed answer also tells; null for nothing, and always for
     *                                 a refusal.
     * @param  ?\DateTimeImmutable  $opensAt  For a first reason `passNotValidNow`, when the next window of
     *                                        the class opens, and for a first reason `outsideHours`, the earliest
     *                                        moment within 7 days at which the place opens for the person; null
     *                                        where none is, and for every other answer.
     * @param  bool  $sessionCanceled  For a first reason `registrationCanceled`, whether it is the class that
     *                                 was canceled; false for every other answer.
     * @param  list<CertificationShortfall>  $shortfalls  What it found lacking of the certifications the place
     *                                                    asks for, one for each certification reason, in the
     *                                                    order of the reasons; empty when allowed.
     * @param  list<AgreementNotCurrent>  $missingAgreements  With the reason `agreementMissing`, each agreement the
     *                                                        place requires that the person is not current in, in
     *                                                        the place's order; empty for every other answer.
     * @param  bool  $birthDateMissing  With the reason `ageLimit`, whether it is because the person's date of
     *                                  birth is not on record; false for every other answer.
     * @param  ?int  $oldEnoughFrom  With the reason `ageLimit` for a line that lets the person's band in not at
     *                               all, the age the youngest older band starts at whose line lets it in; null
     *                               where none does, and for every other answer.
     * @param  bool  $noGuardianOnRecord  With the reason `guardianRequired`, whether it is because the person
     *                                    has no guardian on record; false for every other answer.
     * @param  bool  $noReaderToScan  With the reason `guardianRequired`, whether no area up the tool's chain
     *                                has a reader, so the guardian has nowhere to scan in; false for every other answer.
     * @param  bool  $agreementsNotAsked  Whether the agreements were not asked, of a member who came from the
     *                                    import, in good standing, before the day such members are asked for
     *                                    them (MIG-24).
     * @param  bool  $registrationRefunded  For a first reason `registrationCanceled`, whether it is because
     *                                      everything paid for the registration went back, the registration
     *                                      and its class standing; false for every other answer.
     * @param  list<RuleVerdict>  $ruleRefusals  Each plugin's rule that denied or failed, one for each `ruleDenied` and
     *                                           `ruleFailed`, in the order of the reasons; empty when allowed.
     *
     * @throws \InvalidArgumentException When the facts do not fit together.
     */
    public function __construct(
        public bool $allowed,
        public array $reasons,
        public ?AccessNotice $notice,
        public ?\DateTimeImmutable $opensAt = null,
        public bool $sessionCanceled = false,
        public array $shortfalls = [],
        public array $missingAgreements = [],
        public bool $birthDateMissing = false,
        public ?int $oldEnoughFrom = null,
        public bool $noGuardianOnRecord = false,
        public bool $agreementsNotAsked = false,
        public bool $noReaderToScan = false,
        public bool $registrationRefunded = false,
        public array $ruleRefusals = [],
    ) {
        if ($allowed !== ($reasons === []) || in_array(AccessReason::None, $reasons, true)) {
            throw new \InvalidArgumentException('An answer that allows holds no reason, and one that refuses holds a reason that is not empty.');
        }
        if (! $allowed && $notice !== null) {
            throw new \InvalidArgumentException('A refusal carries no notice.');
        }
        if ($opensAt !== null && ! in_array($this->reason(), [AccessReason::PassNotValidNow, AccessReason::OutsideHours], true)) {
            throw new \InvalidArgumentException('Only a pass refused for its time, or a member refused for the hours, says when the place opens.');
        }
        if ($sessionCanceled && $this->reason() !== AccessReason::RegistrationCanceled) {
            throw new \InvalidArgumentException('Only a pass refused for its registration says the class was canceled.');
        }
        if ($registrationRefunded && ($sessionCanceled || $this->reason() !== AccessReason::RegistrationCanceled)) {
            throw new \InvalidArgumentException('Only a pass refused for its registration, of a class not canceled, says it was refunded.');
        }
        if (($missingAgreements !== []) !== in_array(AccessReason::AgreementMissing, $reasons, true)) {
            throw new \InvalidArgumentException('A refusal for agreements, and only one, names the agreements not current in.');
        }
        if (($birthDateMissing || $oldEnoughFrom !== null) && ! in_array(AccessReason::AgeLimit, $reasons, true)) {
            throw new \InvalidArgumentException('Only a refusal for age says what of the age refused.');
        }
        if ($birthDateMissing && $oldEnoughFrom !== null) {
            throw new \InvalidArgumentException('A refusal for age with no date of birth names no age that would do.');
        }
        if ($oldEnoughFrom !== null && $oldEnoughFrom < 1) {
            throw new \InvalidArgumentException('The age that would do is that of an older band, so 1 or more.');
        }
        if (($noGuardianOnRecord || $noReaderToScan) && ! in_array(AccessReason::GuardianRequired, $reasons, true)) {
            throw new \InvalidArgumentException('Only a refusal for a guardian says none is on record.');
        }
        if ($agreementsNotAsked && in_array(AccessReason::AgreementMissing, $reasons, true)) {
            throw new \InvalidArgumentException('Agreements not asked refuse nothing for agreements.');
        }
        $ofCertifications = array_values(array_filter($reasons, static fn (AccessReason $reason): bool => in_array($reason, [AccessReason::CertificationMissing, AccessReason::CertificationExpired], true)));
        if ($ofCertifications !== array_map(static fn (CertificationShortfall $shortfall): AccessReason => $shortfall->reason, $shortfalls)) {
            throw new \InvalidArgumentException('Each certification reason has what lacks, in its order.');
        }
        $ofRules = array_values(array_filter($reasons, static fn (AccessReason $reason): bool => in_array($reason, [AccessReason::RuleDenied, AccessReason::RuleFailed], true)));
        if ($ofRules !== array_map(static fn (RuleVerdict $refusal): ?AccessReason => $refusal->reason(), $ruleRefusals)) {
            throw new \InvalidArgumentException('Each reason of a plugin\'s rule has the rule that denied or failed, in its order.');
        }
    }

    /**
     * An answer that allows.
     *
     * @param  ?AccessNotice  $notice  What it also tells; null for nothing.
     */
    public static function allowed(?AccessNotice $notice = null): self
    {
        return new self(true, [], $notice);
    }

    /**
     * An answer that refuses.
     *
     * @param  AccessReason  $first  The first reason, by ACC-2's order.
     * @param  AccessReason  ...$more  Any further reasons, in that order.
     */
    public static function refused(AccessReason $first, AccessReason ...$more): self
    {
        return new self(false, [$first, ...array_values($more)], null);
    }

    /**
     * A session pass refused because the moment is in no window of its class.
     *
     * @param  ?\DateTimeImmutable  $opensAt  When the next window opens; null where the last has closed.
     */
    public static function passNotValidNow(?\DateTimeImmutable $opensAt): self
    {
        return new self(false, [AccessReason::PassNotValidNow], null, $opensAt);
    }

    /**
     * A member refused because the moment is outside their plan's hours or an area's hours, at a place a
     * plan of theirs includes (ACC-16, ACC-2 step 4).
     *
     * @param  ?\DateTimeImmutable  $opensAt  The earliest moment within 7 days at which the place opens for them; null where none is.
     */
    public static function outsideHours(?\DateTimeImmutable $opensAt): self
    {
        return new self(false, [AccessReason::OutsideHours], null, $opensAt);
    }

    /**
     * A session pass refused because its registration is not confirmed or is canceled, or its session is canceled.
     *
     * @param  bool  $sessionCanceled  Whether it is the class that was canceled.
     */
    public static function registrationCanceled(bool $sessionCanceled): self
    {
        return new self(false, [AccessReason::RegistrationCanceled], null, null, $sessionCanceled);
    }

    /**
     * A session pass refused because everything paid for its registration went back, the registration still
     * confirmed and its class not canceled (EVT-35).
     */
    public static function registrationRefunded(): self
    {
        return new self(false, [AccessReason::RegistrationCanceled], null, registrationRefunded: true);
    }

    /**
     * A refusal at step 5, the agreements the place requires (ACC-30, AGR-4).
     *
     * @param  non-empty-list<AgreementNotCurrent>  $missing  Each the person is not current in, in the place's order.
     */
    public static function agreementsMissing(array $missing): self
    {
        return new self(false, [AccessReason::AgreementMissing], null, missingAgreements: $missing);
    }

    /**
     * A refusal at step 6 for age (AGE-1, AGE-4).
     *
     * @param  bool  $birthDateMissing  Whether the person's date of birth is not on record.
     * @param  ?int  $oldEnoughFrom  The age the youngest older band starts at whose line lets it in; null where none does, and with no date of birth.
     */
    public static function ageLimit(bool $birthDateMissing, ?int $oldEnoughFrom): self
    {
        return new self(false, [AccessReason::AgeLimit], null, birthDateMissing: $birthDateMissing, oldEnoughFrom: $oldEnoughFrom);
    }

    /**
     * A refusal at step 6 for a guardian not present (AGE-5).
     *
     * @param  bool  $noneOnRecord  Whether the person has no guardian on record.
     * @param  bool  $noReader  Whether no area up the tool's chain has a reader for the guardian to scan in at.
     */
    public static function guardianRequired(bool $noneOnRecord, bool $noReader = false): self
    {
        return new self(false, [AccessReason::GuardianRequired], null, noGuardianOnRecord: $noneOnRecord, noReaderToScan: $noReader);
    }

    /**
     * The same answer, saying the agreements were not asked.
     */
    public function withAgreementsNotAsked(): self
    {
        return new self($this->allowed, $this->reasons, $this->notice, $this->opensAt, $this->sessionCanceled, $this->shortfalls, $this->missingAgreements, $this->birthDateMissing, $this->oldEnoughFrom, $this->noGuardianOnRecord, true, $this->noReaderToScan, $this->registrationRefunded, $this->ruleRefusals);
    }

    /**
     * The same answer after step 8 (ACC-2, INT-10): each rule that denied or failed adds its reason, in the
     * rules' order, after every reason found before, so an answer that allowed is refused by one of them, and
     * one that refused stays refused, whatever the rules said. A rule that allowed or had no opinion
     * changes nothing.
     *
     * @param  list<RuleVerdict>  $verdicts  Each rule's answer, in the rules' order.
     */
    public function afterRules(array $verdicts): self
    {
        $refusals = array_values(array_filter($verdicts, static fn (RuleVerdict $verdict): bool => $verdict->reason() !== null));
        if ($refusals === []) {
            return $this;
        }
        $reasons = [...$this->reasons, ...array_map(static fn (RuleVerdict $refusal): AccessReason => $refusal->reason() ?? AccessReason::RuleFailed, $refusals)];
        if ($this->allowed) {
            return new self(false, $reasons, null, ruleRefusals: $refusals);
        }

        return new self(false, $reasons, null, $this->opensAt, $this->sessionCanceled, $this->shortfalls, $this->missingAgreements, $this->birthDateMissing, $this->oldEnoughFrom, $this->noGuardianOnRecord, false, $this->noReaderToScan, $this->registrationRefunded, [...$this->ruleRefusals, ...$refusals]);
    }

    /**
     * The first plugin's rule that refused; null where none did.
     */
    public function firstRuleRefusal(): ?RuleVerdict
    {
        return $this->ruleRefusals[0] ?? null;
    }

    /**
     * The reason a reader shows: the first found, or the empty one when allowed (ACC-3).
     */
    public function reason(): AccessReason
    {
        return $this->reasons[0] ?? AccessReason::None;
    }
}
