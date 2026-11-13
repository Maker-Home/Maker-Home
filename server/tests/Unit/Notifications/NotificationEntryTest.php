<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SecurityNotices;
use App\Support\Notifications\SharedPlace;
use App\Support\Notifications\Wording;
use App\Support\PublicIdGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * The catalogue's entries (docs/design.md NTF-1, NTF-3, NTF-9, R42): an entry that contradicts itself is
 * refused when its part declares it, the record keeps the plain parameters alone, the catalogue holds
 * each key once, and the security notices of this phase cannot be switched off.
 */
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
            'a personal notice on a shared place' => [static fn (): NotificationEntry => self::entry(channels: [Channel::Email, Channel::ChatChannel], defaults: [new Wording(Channel::Email, null, 'x'), new Wording(Channel::ChatChannel, null, 'x')])],
            'a post that also goes by email' => [static fn (): NotificationEntry => self::entry(audience: Audience::Channel)],
            'wording missing for a channel' => [static fn (): NotificationEntry => self::entry(defaults: [new Wording(Channel::Email, null, 'x')])],
            'wording naming a value it has not' => [static fn (): NotificationEntry => self::entry(defaults: [new Wording(Channel::Email, null, '{nickname}'), new Wording(Channel::ChatDirectMessage, null, 'x')])],
            'a secret with no made-up value' => [static fn (): NotificationEntry => self::entry(secretParameters: ['code'])],
            'a hook with no receivers' => [static fn (): NotificationEntry => self::entry(receivers: null)],
            'receivers with no hook' => [static fn (): NotificationEntry => self::entry(hook: null)],
            'an email with no subject' => [static fn (): NotificationEntry => self::entry(defaults: [new Wording(Channel::Email, null, 'x'), new Wording(Channel::ChatDirectMessage, null, 'x')])],
            'an email with a blank subject' => [static fn (): NotificationEntry => self::entry(defaults: [new Wording(Channel::Email, ' ', 'x'), new Wording(Channel::ChatDirectMessage, null, 'x')])],
            'a chat message with a subject' => [static fn (): NotificationEntry => self::entry(defaults: [new Wording(Channel::Email, 'S', 'x'), new Wording(Channel::ChatDirectMessage, 'S', 'x')])],
            'a subject naming a secret' => [static fn (): NotificationEntry => self::entry(samples: ['name' => 'N', 'code' => 'C'], secretParameters: ['code'], defaults: [new Wording(Channel::Email, 'Your {code}', 'x'), new Wording(Channel::ChatDirectMessage, null, 'x')])],
            'a typed value that is a secret one' => [static fn (): NotificationEntry => self::entry(samples: ['name' => 'N', 'code' => 'C'], secretParameters: ['code'], typedParameters: ['code' => 'a code'])],
            'a typed value with no neutral text' => [static fn (): NotificationEntry => self::entry(typedParameters: ['name' => ' '])],
            'a typed value that is not a parameter' => [static fn (): NotificationEntry => self::entry(typedParameters: ['nickname' => 'there'])],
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

    public function test_the_record_keeps_every_plain_parameter_and_no_secret_one(): void
    {
        $entry = self::entry(samples: ['name' => 'N', 'link' => 'L'], secretParameters: ['link'], defaults: [new Wording(Channel::Email, 'S', '{name} {link}'), new Wording(Channel::ChatDirectMessage, null, '{name}')]);
        $target = new NotificationTarget(Recipient::place(new SharedPlace(new PublicIdGenerator(new FixedRandomSource)->next(), 'placeholderChannel')), [], ['link' => 'secret']);

        $this->assertSame(['name'], $entry->plainParameters());
        $this->assertSame(['name' => ''], $entry->recordedParameters($target));
        $this->assertSame(['link' => 'secret'], $target->values());
        $this->assertTrue($entry->uses(Channel::Email));
        $this->assertFalse($entry->uses(Channel::ChatChannel));
    }

    public function test_a_typed_value_is_replaced_by_its_neutral_text_and_the_facts_choose_the_hooks(): void
    {
        $entry = self::entry(samples: ['name' => 'N', 'when' => 'W'], typedParameters: ['name' => 'there'], onlyWhen: ['carriesGlobalAdmin' => true]);

        $this->assertSame(['name' => 'there', 'when' => 'at noon'], $entry->neutralized(['name' => '<Typed>', 'when' => 'at noon']));
        $this->assertTrue($entry->isFor(['carriesGlobalAdmin' => true, 'other' => 'x']));
        $this->assertFalse($entry->isFor(['carriesGlobalAdmin' => false]));
        $this->assertFalse($entry->isFor([]));
        $this->assertTrue(self::entry()->isFor([]), 'An entry with no facts named is for every hook of its name.');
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

    public function test_the_security_notices_cannot_be_switched_off_and_two_go_everywhere(): void
    {
        $entries = SecurityNotices::entries();
        $catalogue = new NotificationCatalogue;
        foreach ($entries as $entry) {
            $catalogue->declare($entry);
        }

        $this->assertCount(14, $catalogue->all());
        $this->assertSame([], array_filter($entries, static fn (NotificationEntry $entry): bool => $entry->canBeTurnedOff));
        $this->assertSame(['security.secondFactorReset', 'security.signInAddressChanged'], array_values(array_map(static fn (NotificationEntry $entry): string => $entry->key, array_filter($catalogue->all(), static fn (NotificationEntry $entry): bool => $entry->everywhere))));
        foreach ($entries as $entry) {
            $this->assertSame([], $entry->secretParameters, "{$entry->key} carries no link.");
            $this->assertSame(str_starts_with($entry->key, 'board.') ? Audience::Role : Audience::Person, $entry->audience);
            $this->assertArrayHasKey('name', $entry->typedParameters, "{$entry->key} sends no name to an address nobody confirmed.");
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
     * @param  ?list<Wording>  $defaults  Its wording; null for one on each channel.
     * @param  array<string, string>  $samples  Its made-up values.
     * @param  list<string>  $secretParameters  Its secret parameters.
     * @param  array<string, string>  $typedParameters  Its typed parameters, with their neutral text.
     * @param  array<string, string|int|bool>  $onlyWhen  The facts it is sent for.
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
        array $typedParameters = [],
        array $onlyWhen = [],
    ): NotificationEntry {
        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: $receivers,
            audience: $audience,
            channels: $channels,
            canBeTurnedOff: true,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: $defaults ?? [new Wording(Channel::Email, 'S {name}', 'B {name}'), new Wording(Channel::ChatDirectMessage, null, 'B {name}')],
            samples: $samples,
            secretParameters: $secretParameters,
            typedParameters: $typedParameters,
            onlyWhen: $onlyWhen,
        );
    }
}
