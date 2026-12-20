<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Contracts\Notifications\NotificationReason;
use App\Contracts\Notifications\NotificationReceivers;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageSource;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Notifications\WordingVersion;

/**
 * One notification in the catalogue (docs/design.md NTF-1, NTF-3, NTF-9, MSG-2), as the part it belongs
 * to declares it from its own service provider.
 *
 * Its key; the hook that causes it, with the class that says who a hook of that name tells and with what
 * values; who it tells; the channels it may use, in the order they are tried; whether a person may
 * switch it off, which a notice about their own money, registrations, agreements, certifications, security
 * or a closure over a class they teach may not (NTF-3); whether it goes on every channel the person
 * has, whatever they chose, as some security notices and four notices about a person's own payments do
 * (NTF-9); whether it is a security notice, which, where it goes everywhere, still goes to an address on the do-not-send list for a
 * complaint, as a notice about payments does not (MSG-6); when it goes; its default wording in each version its channels
 * carry (D201: email carries the long version, a chat message the short one, so a notice by email alone
 * has no short version and one by chat alone no long one); a made-up value for each parameter, which a preview and a test send are filled with; which parameters
 * are secret (a link that carries a secret, a code), so are put in the message and kept nowhere else
 * (R42, LOG-3); for a notification sent
 * later than what caused it, the check that its reason still holds (NTF-4); whether it is a link a
 * person asked for on the sign-in pages, which goes to an address on the do-not-send list as well
 * (MSG-6, R79), and of those whether its link works for days, so is tried again when it cannot be
 * handed over now (R249); whether its sender hands the same cause over again on a schedule; for a
 * notification to a role, the names of the starting roles it tells, as a queue
 * names its roles (NTF-5), and the id of its hook that names the record it is about, which it names so
 * that two such notices are two messages and say which record each is about; the facts of its hook it
 * is sent for, where it is not sent for every hook of its name; the source its messages are of (MSG-8); and
 * whether it is a message a person wrote, which is sent each time it is written and never dropped as a
 * repeat (NTF-7); and, for a notice to people, the group a person finds it under where they choose how
 * they are told (NTF-3, POR-9), which a notice to a role does not declare, since it is in the group of a
 * role's notices whatever it says; and whether it is always enabled: sent whatever the organization's
 * switches say, with no switch of its own (NTF-1, MIG-42), as a notice a person asks for in the moment and an
 * admin's own message are, where every other notification is on or off for the whole organization.
 *
 * The long version has a subject that is not blank and the short one has none, and no subject names a
 * secret parameter, since a subject is shown in places a body is not ({@see subjectProblem()}).
 */
final readonly class NotificationEntry
{
    /** The shape a key keeps, a regular expression without its delimiters, as a checked key is made from it (App\Support\RecordKey). */
    public const string KEY_SHAPE = '^[a-z][A-Za-z]*(\.[a-z][A-Za-z]*)*$';

    /** The pattern a key keeps, as the contract's `notificationKey` has it. */
    public const string KEY_PATTERN = '/'.self::KEY_SHAPE.'/';

    /** The most characters a key has. */
    public const int KEY_MAX_LENGTH = 80;

    /** The group a person finds it under; null for a post to a destination, which nobody chooses for. */
    public ?NotificationGroup $group;

    /**
     * @param  string  $key  Its key in the catalogue.
     * @param  ?HookName  $hook  The hook that causes it; null for one a part sends by itself.
     * @param  ?class-string<NotificationReceivers>  $receivers  Who a hook of that name tells; null without a hook.
     * @param  Audience  $audience  Who it tells.
     * @param  list<Channel>  $channels  The channels it may use, in the order they are tried.
     * @param  bool  $canBeTurnedOff  Whether a person may switch it off entirely.
     * @param  bool  $everywhere  Whether it goes on every channel the person has (NTF-9).
     * @param  Timing  $timing  When it goes.
     * @param  list<Wording>  $defaults  Its default wording, one for each version its channels carry.
     * @param  array<string, string>  $samples  A made-up value for each parameter, plain and secret.
     * @param  list<string>  $secretParameters  The names of the parameters that are secret.
     * @param  ?class-string<NotificationReason>  $reason  The check that its reason still holds; null when it always does.
     * @param  list<string>  $startingRoleKeys  The starting keys of the roles told, for a notification to a
     *                                          role (NTF-5, R108): a role is found by its key, which a
     *                                          rename does not change.
     * @param  bool  $askedFor  Whether it is a link a person asked for on the sign-in pages (R79).
     * @param  array<string, string|int|bool|null>  $onlyWhen  The facts its hook must carry for it to be
     *                                                         sent, a null for a fact or an id the hook
     *                                                         must carry none of; empty for every hook of
     *                                                         its name.
     * @param  ?string  $namesRecord  For a notification to a role, the name of its hook's id of the record it
     *                                is about, which fills the parameter `record`; null for none.
     * @param  bool  $lastingLink  For a link a person asked for, whether it works for days (an undo, the
     *                             confirming of an address for messages): such a link is worth sending
     *                             late, so it is tried again like any other notice when its transport
     *                             cannot take it now (R249).
     * @param  bool  $handedAgainOnSchedule  Whether its sender hands the same cause over again on a schedule,
     *                                       as a queue's posts are: a message that cannot be handed over now
     *                                       then waits for the next run however long that takes, and is
     *                                       never given up by its age.
     * @param  list<string>  $alwaysCarried  The parameters every message of it carries, whatever its wording:
     *                                       a wording that does not name one, such as one an admin saved
     *                                       before the parameter was added, carries it at its end
     *                                       ({@see carrying()}).
     * @param  bool  $security  Whether it is a security notice about the person's own account: one that goes
     *                          everywhere is sent to an address on the do-not-send list for a complaint as
     *                          well, since it is not what the complaint was about (MSG-6).
     * @param  bool  $takesReplies  Whether a reply to it is taken into the thread it is a notice of
     *                              (EVT-46): through a transport that receives replies, its message
     *                              carries a reply token.
     * @param  MessageSource  $source  The source its messages are of (MSG-8): the system's, unless the part
     *                                 that owns it says a person wrote it.
     * @param  bool  $sentEachTime  Whether it carries a message a person wrote, an admin's to a person or one
     *                              of a registration's thread, which is sent each time it is written, the same
     *                              words twice in a day included (NTF-7, ADM-2, EVT-46).
     * @param  ?NotificationGroup  $group  For a notice to the person concerned or the payer, the group a
     *                                     person finds it under (NTF-3, POR-9); a notice to a role is in the
     *                                     group of a role's notices, and one to a destination in none.
     * @param  bool  $alwaysEnabled  Whether it is sent whatever the organization's switches say, and has no
     *                               switch (NTF-1, MIG-42): a notice a person asks for in the moment (a
     *                               sign-in link, a confirmation code, an undo) and an admin's own message.
     *
     * @throws \InvalidArgumentException When the entry contradicts itself: a key of the wrong shape, no
     *                                   channel, a version its channels carry with no default or a
     *                                   default of a version none of them carries, a version worded
     *                                   twice, wording naming a parameter it has no value for or with a
     *                                   subject its version does not take, a
     *                                   personal notice on a destination, a hook with no receivers, a
     *                                   timing nothing carries out, which is a decent hour, or a notice to
     *                                   the person concerned or the payer with no group or in the group of
     *                                   a role's notices, or a link a person asked for that is not
     *                                   always enabled.
     */
    public function __construct(
        public string $key,
        public ?HookName $hook,
        public ?string $receivers,
        public Audience $audience,
        public array $channels,
        public bool $canBeTurnedOff,
        public bool $everywhere,
        public Timing $timing,
        public array $defaults,
        public array $samples,
        public array $secretParameters = [],
        public ?string $reason = null,
        public array $startingRoleKeys = [],
        public bool $askedFor = false,
        public array $onlyWhen = [],
        public ?string $namesRecord = null,
        public bool $lastingLink = false,
        public bool $handedAgainOnSchedule = false,
        public array $alwaysCarried = [],
        public bool $security = false,
        public bool $takesReplies = false,
        public MessageSource $source = MessageSource::System,
        public bool $sentEachTime = false,
        ?NotificationGroup $group = null,
        public bool $alwaysEnabled = false,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1 || strlen($key) > self::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException("The notification key {$key} is not of the catalogue's shape.");
        }
        if ($channels === [] || count(array_unique(array_map(static fn (Channel $channel): string => $channel->value, $channels))) !== count($channels)) {
            throw new \InvalidArgumentException("The notification {$key} names each of its channels once, and at least one.");
        }
        foreach ($channels as $channel) {
            if ($channel->isShared() === $audience->isPersonal()) {
                throw new \InvalidArgumentException("The notification {$key}: a notice to people is never posted to a destination, and one to a destination goes nowhere else (SLK-9).");
            }
        }
        $worded = array_map(static fn (Wording $wording): string => $wording->version->value, $defaults);
        if (count(array_unique($worded)) !== count($worded)) {
            throw new \InvalidArgumentException("The notification {$key} declares each version of its wording once.");
        }
        foreach (WordingVersion::cases() as $version) {
            $carried = $this->carries($version);
            if ($carried && ! in_array($version->value, $worded, true)) {
                throw new \InvalidArgumentException("The notification {$key} has a channel that carries the {$version->value} version, and no default {$version->value} version.");
            }
            if (! $carried && in_array($version->value, $worded, true)) {
                throw new \InvalidArgumentException("The notification {$key} declares a {$version->value} version that none of its channels carries.");
            }
        }
        foreach ($defaults as $wording) {
            $unknown = $this->unknownParameters($wording);
            if ($unknown !== []) {
                throw new \InvalidArgumentException("The notification {$key}'s wording names a parameter it has no value for: ".implode(', ', $unknown).'.');
            }
            $subjectProblem = $this->subjectProblem($wording);
            if ($subjectProblem !== null) {
                throw new \InvalidArgumentException("The notification {$key}: {$subjectProblem}");
            }
        }
        if (array_diff($alwaysCarried, array_keys($samples)) !== []) {
            throw new \InvalidArgumentException("The notification {$key} has a made-up value for each parameter it always carries.");
        }
        if (array_diff($secretParameters, array_keys($samples)) !== []) {
            throw new \InvalidArgumentException("The notification {$key} has a made-up value for each secret parameter.");
        }
        if (($hook === null) !== ($receivers === null)) {
            throw new \InvalidArgumentException("The notification {$key} names who it tells when, and only when, a hook causes it.");
        }
        if ($lastingLink && ! $askedFor) {
            throw new \InvalidArgumentException("The notification {$key}: only a link a person asked for is a lasting link.");
        }
        if ($askedFor && ! $alwaysEnabled) {
            throw new \InvalidArgumentException("The notification {$key} is a link a person asks for in the moment, so it is always enabled.");
        }
        if ($timing === Timing::DecentHour) {
            // Nothing holds a notice for the decent hours yet, so it would go at once at any hour (NTF-7).
            throw new \InvalidArgumentException("The notification {$key} goes at a decent hour, which nothing carries out yet: it goes at once, or in a summary its own job sends.");
        }
        $toPeople = $audience === Audience::Person || $audience === Audience::Payer;
        if ($toPeople && ($group === null || $group === NotificationGroup::Roles)) {
            throw new \InvalidArgumentException("The notification {$key} tells the person concerned or the payer, so it declares the group a person finds it under, which is not the group of a role's notices.");
        }
        $this->group = match ($audience) {
            Audience::Role => NotificationGroup::Roles,
            Audience::Channel => null,
            default => $group,
        };
    }

    /**
     * Whether it may use a channel.
     *
     * @param  Channel  $channel  The channel.
     */
    public function uses(Channel $channel): bool
    {
        return in_array($channel, $this->channels, true);
    }

    /**
     * Whether one of its channels carries a version of the wording.
     *
     * @param  WordingVersion  $version  The version.
     */
    public function carries(WordingVersion $version): bool
    {
        return $this->channelsCarrying($version) !== [];
    }

    /**
     * Its channels that carry a version of the wording, in its order.
     *
     * @param  WordingVersion  $version  The version.
     * @return list<Channel>
     */
    public function channelsCarrying(WordingVersion $version): array
    {
        return array_values(array_filter($this->channels, static fn (Channel $channel): bool => $channel->carries() === $version));
    }

    /**
     * The versions of the wording its channels carry, the long first.
     *
     * @return list<WordingVersion>
     */
    public function versions(): array
    {
        return array_values(array_filter(WordingVersion::cases(), $this->carries(...)));
    }

    /**
     * Its default wording in a version its channels carry.
     *
     * @param  WordingVersion  $version  The version.
     *
     * @throws \LogicException When none of its channels carries the version.
     */
    public function defaultWording(WordingVersion $version): Wording
    {
        foreach ($this->defaults as $wording) {
            if ($wording->version === $version) {
                return $wording;
            }
        }
        throw new \LogicException("The notification {$this->key} has no {$version->value} version: none of its channels carries it.");
    }

    /**
     * A wording as a message of it is filled in: each parameter it always carries that the wording does not
     * name is put at the end of the body, after a space, so it reaches the person whatever the wording says.
     *
     * @param  Wording  $wording  The wording, the admin's or the default.
     */
    public function carrying(Wording $wording): Wording
    {
        $left = array_values(array_diff($this->alwaysCarried, Wording::parametersIn($wording->body)));
        if ($left === []) {
            return $wording;
        }

        return new Wording($wording->version, $wording->subject, rtrim($wording->body).' '.implode(' ', array_map(static fn (string $name): string => '{'.$name.'}', $left)));
    }

    /**
     * The names of its plain parameters, which a message's record keeps.
     *
     * @return list<string>
     */
    public function plainParameters(): array
    {
        return array_values(array_diff(array_keys($this->samples), $this->secretParameters));
    }

    /**
     * What is wrong with a wording's subject for its version; null when nothing is. The long version's
     * subject is there and not blank, the short version has none, and no subject names a secret
     * parameter.
     *
     * @param  Wording  $wording  The wording.
     */
    public function subjectProblem(Wording $wording): ?string
    {
        $subject = $wording->subject;
        if ($wording->version->hasSubject() && ($subject === null || trim($subject) === '')) {
            return 'The long version has a subject.';
        }
        if (! $wording->version->hasSubject() && $subject !== null) {
            return 'The short version has no subject.';
        }
        preg_match_all(Wording::PARAMETER_PATTERN, (string) $subject, $named);
        $secret = array_values(array_intersect($named[1], $this->secretParameters));

        return $secret === [] ? null : 'A subject never names a secret value: '.implode(', ', $secret).'.';
    }

    /**
     * The values the record of a message keeps its content from: each secret parameter (a link that carries a
     * secret, a code) written as its name in brackets in the value's place, `[link]`, so the wording filled in
     * from them holds no secret (MSG-8, LOG-3, SEC-32). A secret parameter left empty, as a link not given,
     * stays empty, since the message carried nothing there. Every other value is as given.
     *
     * @param  array<string, string>  $values  The values the message is filled with.
     * @return array<string, string>
     */
    public function forRecord(#[\SensitiveParameter] array $values): array
    {
        foreach ($this->secretParameters as $name) {
            $values[$name] = ($values[$name] ?? '') === '' ? '' : '['.$name.']';
        }

        return $values;
    }

    /**
     * Whether a hook carries the facts it is sent for. A null it names is met where the hook carries no
     * such fact or id, or carries it as null.
     *
     * @param  array<string, string|int|bool|null>  $details  The hook's facts.
     * @param  array<string, string>  $ids  The hook's ids of the records it is about.
     */
    public function isFor(array $details, array $ids = []): bool
    {
        foreach ($this->onlyWhen as $name => $value) {
            $carried = $details[$name] ?? $ids[$name] ?? null;
            if ($carried !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * The parameters a wording names that this notification has no value for.
     *
     * @param  Wording  $wording  The wording.
     * @return list<string>
     */
    public function unknownParameters(Wording $wording): array
    {
        return array_values(array_diff($wording->parameters(), array_keys($this->samples)));
    }

    /**
     * The plain values of a target, the secret ones taken out and every declared plain one present, which
     * is what a message's record keeps (R42).
     *
     * @param  NotificationTarget  $target  The target.
     * @return array<string, string>
     */
    public function recordedParameters(NotificationTarget $target): array
    {
        $recorded = [];
        foreach ($this->plainParameters() as $name) {
            $recorded[$name] = $target->parameters[$name] ?? '';
        }

        return $recorded;
    }
}
