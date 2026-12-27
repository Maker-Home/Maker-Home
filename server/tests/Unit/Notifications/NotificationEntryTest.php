<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Notifications\WordingVersion;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SecurityNotices;
use App\Support\Notifications\TransportDestination;
use App\Support\Notifications\Wording;
use App\Support\PublicIdGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/** The catalogue's entries, each refused where it contradicts itself (NTF-1, NTF-3, NTF-9, MSG-8). */
final class NotificationEntryTest extends TestCase
{
    /**
     * Entries that contradict themselves, by what is wrong.
     *
     * @return array<string, array{0: \Closure(): NotificationEntry}>
     */
    public static function contradictions(): array
    {
        return [
            'a key of the wrong shape' => [static fn (): NotificationEntry => self::entry(key: 'Security.Thing')],
            'a key with a digit' => [static fn (): NotificationEntry => self::entry(key: 'security.thing2')],
            'no channel' => [static fn (): NotificationEntry => self::entry(channels: [], defaults: [])],
            'a channel twice' => [static fn (): NotificationEntry => self::entry(channels: [Channel::Email, Channel::Email])],
            'a personal notice on a destination' => [static fn (): NotificationEntry => self::entry(channels: [Channel::Email, Channel::ChatChannel], defaults: [Wording::long('S', 'x'), Wording::short('x')])],
            'a post that also goes by email' => [static fn (): NotificationEntry => self::entry(audience: Audience::Channel)],
            'no short version where a chat message carries it' => [static fn (): NotificationEntry => self::entry(defaults: [Wording::long('S', 'x')])],
            'no long version where email carries it' => [static fn (): NotificationEntry => self::entry(defaults: [Wording::short('x')])],
            'a long version no channel carries' => [static fn (): NotificationEntry => self::entry(channels: [Channel::ChatDirectMessage], defaults: [Wording::long('S', 'x'), Wording::short('x')])],
            'a short version no channel carries' => [static fn (): NotificationEntry => self::entry(channels: [Channel::Email], defaults: [Wording::long('S', 'x'), Wording::short('x')])],
            'a version twice' => [static fn (): NotificationEntry => self::entry(defaults: [Wording::long('S', 'x'), Wording::long('T', 'y'), Wording::short('x')])],
            'wording naming a value it has not' => [static fn (): NotificationEntry => self::entry(defaults: [Wording::long('S', '{nickname}'), Wording::short('x')])],
            'a secret with no made-up value' => [static fn (): NotificationEntry => self::entry(secretParameters: ['code'])],
            'a hook with no receivers' => [static fn (): NotificationEntry => self::entry(receivers: null)],
            'receivers with no hook' => [static fn (): NotificationEntry => self::entry(hook: null)],
            'a long version with no subject' => [static fn (): NotificationEntry => self::entry(defaults: [new Wording(WordingVersion::Long, null, 'x'), Wording::short('x')])],
            'a long version with a blank subject' => [static fn (): NotificationEntry => self::entry(defaults: [Wording::long(' ', 'x'), Wording::short('x')])],
            'a short version with a subject' => [static fn (): NotificationEntry => self::entry(defaults: [Wording::long('S', 'x'), new Wording(WordingVersion::Short, 'S', 'x')])],
            'a subject naming a secret' => [static fn (): NotificationEntry => self::entry(samples: ['name' => 'N', 'code' => 'C'], secretParameters: ['code'], defaults: [Wording::long('Your {code}', 'x'), Wording::short('x')])],
            'a timing nothing carries out' => [static fn (): NotificationEntry => self::entry(timing: Timing::DecentHour)],
            'a value always carried with no made-up value' => [static fn (): NotificationEntry => self::entry(alwaysCarried: ['pass'])],
            'a notice to the person with no group' => [static fn (): NotificationEntry => self::entry(group: null)],
            'a notice to a role with no group' => [static fn (): NotificationEntry => self::entry(audience: Audience::Role, group: null)],
            'a link asked for that is not always enabled' => [static fn (): NotificationEntry => self::entry(askedFor: true)],
            'a notice of a fixed group that can be turned off' => [static fn (): NotificationEntry => self::entry(group: NotificationGroup::Billing, everywhere: true)],
            'a notice of a fixed group that does not go everywhere' => [static fn (): NotificationEntry => self::entry(group: NotificationGroup::Billing, canBeTurnedOff: false)],
        ];
    }

    /**
     * @param  \Closure(): NotificationEntry  $make  Makes the entry.
     */
    #[DataProvider('contradictions')]
    public function test_an_entry_that_contradicts_itself_is_refused(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $make();
    }

    public function test_a_notice_to_a_role_is_in_its_declared_group_and_a_post_in_none(): void
    {
        $toRole = self::entry(audience: Audience::Role, group: NotificationGroup::Security);
        $post = self::entry(audience: Audience::Channel, channels: [Channel::ChatChannel], defaults: [Wording::short('x')], group: NotificationGroup::Security);

        $this->assertSame(NotificationGroup::Security, $toRole->group);
        $this->assertNull($post->group);
    }

    public function test_the_record_keeps_every_plain_parameter_and_no_secret_one(): void
    {
        $entry = self::entry(samples: ['name' => 'N', 'link' => 'L'], secretParameters: ['link'], defaults: [Wording::long('S', '{name} {link}'), Wording::short('{name}')]);
        $target = new NotificationTarget(Recipient::destination(new TransportDestination(new PublicIdGenerator(new FixedRandomSource)->next(), 'placeholderChannel')), [], ['link' => 'secret']);

        $this->assertSame(['name'], $entry->plainParameters());
        $this->assertSame(['name' => ''], $entry->recordedParameters($target));
        $this->assertSame(['link' => 'secret'], $target->values());
        $this->assertTrue($entry->uses(Channel::Email));
        $this->assertFalse($entry->uses(Channel::ChatChannel));
    }

    public function test_a_wording_that_leaves_out_a_value_always_carried_carries_it_at_its_end(): void
    {
        $entry = self::entry(samples: ['name' => 'N', 'pass' => 'P'], secretParameters: ['pass'], defaults: [Wording::long('S', 'Hello {name}. {pass}'), Wording::short('{name} {pass}')], alwaysCarried: ['pass']);
        $saved = Wording::long('Hi {name}', "Hello {name}, see you there.\n");

        $carried = $entry->carrying($saved);

        $this->assertSame('Hello {name}, see you there. {pass}', $carried->body, 'A wording saved without it carries it at its end.');
        $this->assertSame('Hi {name}', $carried->subject, 'The subject is left as it was.');
        $this->assertSame(WordingVersion::Long, $carried->version);
        $naming = Wording::short('{pass} for {name}');
        $this->assertSame($naming, $entry->carrying($naming), 'A wording that names it is left as it is.');
        $this->assertSame($saved, self::entry()->carrying($saved), 'A notice that always carries nothing leaves every wording as it is.');
    }

    public function test_email_carries_the_long_version_and_a_chat_message_and_a_text_the_short_one(): void
    {
        $this->assertSame([Channel::Email], array_values(array_filter(Channel::cases(), static fn (Channel $channel): bool => $channel->carries() === WordingVersion::Long)));
        $this->assertSame([Channel::ChatDirectMessage, Channel::ChatChannel, Channel::Text], array_values(array_filter(Channel::cases(), static fn (Channel $channel): bool => $channel->carries() === WordingVersion::Short)));
        $this->assertTrue(WordingVersion::Long->hasSubject());
        $this->assertFalse(WordingVersion::Short->hasSubject());
    }

    public function test_a_notice_answers_the_versions_its_channels_carry_and_no_other(): void
    {
        $both = self::entry();
        $emailOnly = self::entry(channels: [Channel::Email], defaults: [Wording::long('S {name}', 'B {name}')]);
        $chatOnly = self::entry(channels: [Channel::ChatDirectMessage], defaults: [Wording::short('B {name}')]);

        $this->assertSame([WordingVersion::Long, WordingVersion::Short], $both->versions());
        $this->assertSame([Channel::ChatDirectMessage], $both->channelsCarrying(WordingVersion::Short));
        $this->assertSame('S {name}', $both->defaultWording(WordingVersion::Long)->subject);
        $this->assertSame([WordingVersion::Long], $emailOnly->versions());
        $this->assertFalse($emailOnly->carries(WordingVersion::Short));
        $this->assertSame([WordingVersion::Short], $chatOnly->versions());
        $this->assertSame([], $chatOnly->channelsCarrying(WordingVersion::Long));
        $this->expectException(\LogicException::class);
        $emailOnly->defaultWording(WordingVersion::Short);
    }

    public function test_the_facts_choose_the_hooks(): void
    {
        $entry = self::entry(samples: ['name' => 'N', 'when' => 'W'], onlyWhen: ['carriesGlobalAdmin' => true]);

        $this->assertTrue($entry->isFor(['carriesGlobalAdmin' => true, 'other' => 'x']));
        $this->assertFalse($entry->isFor(['carriesGlobalAdmin' => false]));
        $this->assertFalse($entry->isFor([]));
        $this->assertTrue(self::entry()->isFor([]), 'An entry with no facts named is for every hook of its name.');
    }

    public function test_a_null_named_is_met_only_where_the_hook_carries_no_such_id(): void
    {
        $entry = self::entry(samples: ['name' => 'N', 'when' => 'W'], onlyWhen: ['replacedBadgeEnrollmentId' => null]);

        $this->assertTrue($entry->isFor([], ['personId' => 'h4Tq9ZsL']));
        $this->assertTrue($entry->isFor(['replacedBadgeEnrollmentId' => null]));
        $this->assertFalse($entry->isFor([], ['replacedBadgeEnrollmentId' => 'h4Tq9ZsL']));
        $this->assertFalse($entry->isFor(['replacedBadgeEnrollmentId' => false]));
    }

    public function test_the_catalogue_refuses_a_key_twice_and_lists_in_key_order(): void
    {
        $catalogue = new NotificationCatalogue;
        $catalogue->declare(self::entry(key: 'zeta.notice'));
        $catalogue->declare(self::entry(key: 'alpha.notice', hook: HookName::RoleEnded));

        $this->assertSame(['alpha.notice', 'zeta.notice'], array_map(static fn (NotificationEntry $entry): string => $entry->key, $catalogue->all()));
        $this->assertSame(['alpha.notice'], array_map(static fn (NotificationEntry $entry): string => $entry->key, $catalogue->ofHook(HookName::RoleEnded)));
        $this->assertSame([HookName::PasswordChanged, HookName::RoleEnded], $catalogue->hooks());
        $this->assertNull($catalogue->find('beta.notice'));
        $this->expectException(\LogicException::class);
        $catalogue->declare(self::entry(key: 'zeta.notice'));
    }

    public function test_the_security_notices_cannot_be_switched_off_and_six_go_everywhere(): void
    {
        $entries = SecurityNotices::entries();
        $catalogue = new NotificationCatalogue;
        foreach ($entries as $entry) {
            $catalogue->declare($entry);
        }

        $this->assertCount(23, $catalogue->all());
        $this->assertSame([], array_filter($entries, static fn (NotificationEntry $entry): bool => $entry->canBeTurnedOff));
        $this->assertSame(['security.accessCardAssigned', 'security.accessCardUnassigned', 'security.badgeEnrollmentCreated', 'security.secondFactorReset', 'security.signInAddressChanged', 'security.temporaryPasswordSet'], array_values(array_map(static fn (NotificationEntry $entry): string => $entry->key, array_filter($catalogue->all(), static fn (NotificationEntry $entry): bool => $entry->everywhere))));
        foreach ($entries as $entry) {
            $this->assertSame([], $entry->secretParameters, "{$entry->key} carries no link.");
            $this->assertSame(str_starts_with($entry->key, 'board.') ? Audience::Role : Audience::Person, $entry->audience);
        }
    }

    /**
     * A sound entry, with what a test changes.
     *
     * @param  string  $key  Its key.
     * @param  ?HookName  $hook  Its hook.
     * @param  ?class-string<PersonOfHook>  $receivers  Its receivers.
     * @param  Audience  $audience  Who it tells.
     * @param  list<Channel>  $channels  Its channels.
     * @param  ?list<Wording>  $defaults  Its wording; null for a long and a short version.
     * @param  array<string, string>  $samples  Its made-up values.
     * @param  list<string>  $secretParameters  Its secret parameters.
     * @param  array<string, string|int|bool|null>  $onlyWhen  The facts it is sent for.
     * @param  Timing  $timing  When it goes.
     * @param  list<string>  $alwaysCarried  The values every message of it carries.
     * @param  ?NotificationGroup  $group  The group a person finds it under.
     * @param  bool  $askedFor  Whether it is a link a person asked for.
     * @param  bool  $canBeTurnedOff  Whether a person may switch it off.
     * @param  bool  $everywhere  Whether it goes on every channel the person has.
     */
    private static function entry(
        string $key = 'test.notice',
        ?HookName $hook = HookName::PasswordChanged,
        ?string $receivers = PersonOfHook::class,
        Audience $audience = Audience::Person,
        array $channels = [Channel::Email, Channel::ChatDirectMessage],
        ?array $defaults = null,
        array $samples = ['name' => 'Sample Person'],
        array $secretParameters = [],
        array $onlyWhen = [],
        Timing $timing = Timing::AtOnce,
        array $alwaysCarried = [],
        ?NotificationGroup $group = NotificationGroup::MembershipAndAccount,
        bool $askedFor = false,
        bool $canBeTurnedOff = true,
        bool $everywhere = false,
    ): NotificationEntry {
        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: $receivers,
            audience: $audience,
            group: $group,
            channels: $channels,
            canBeTurnedOff: $canBeTurnedOff,
            everywhere: $everywhere,
            timing: $timing,
            defaults: $defaults ?? [Wording::long('S {name}', 'B {name}'), Wording::short('B {name}')],
            samples: $samples,
            secretParameters: $secretParameters,
            onlyWhen: $onlyWhen,
            alwaysCarried: $alwaysCarried,
            askedFor: $askedFor,
        );
    }
}
