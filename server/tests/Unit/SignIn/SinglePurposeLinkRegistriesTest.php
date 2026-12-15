<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInSessionType;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\SettingDeclaration;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\SignIn\SessionTypeRule;
use App\Support\SignIn\SignInSessionTypes;
use App\Support\SignIn\SignInSettings;
use App\Support\SignIn\SinglePurposeLinkSettings;
use PHPUnit\Framework\TestCase;

/**
 * The registries and the settings of single-purpose links (docs/design.md SEC-32, R33, R56): each type of
 * sign-in session has one rule, and a type with none answers none; each type of subject has one finder,
 * and one nobody registered finds nothing; a link goes to a person or an address and never to both or
 * neither; and every type of link has a lifetime and a works-once setting, starting from SEC-32's table.
 */
final class SinglePurposeLinkRegistriesTest extends TestCase
{
    public function test_each_type_of_session_has_one_rule_and_a_type_with_none_answers_none(): void
    {
        $types = new SignInSessionTypes;
        $rule = new SessionTypeRule(CredentialType::Token, static fn (SignInSession $session): array => [TokenScope::Everything], SignInSettings::IDLE_SECONDS, null, true);
        $types->add(SignInSessionType::Browser, $rule);

        $this->assertSame($rule, $types->ruleOf(SignInSessionType::Browser));
        $this->assertNull($types->ruleOf(SignInSessionType::HandOver), 'The hand-over\'s rule is its own part\'s to add.');
        $this->assertNull($rule->subjectOf(new SignInSession), 'A type whose tokens are for no record has no subject.');
        $this->expectException(\LogicException::class);
        $types->add(SignInSessionType::Browser, $rule);
    }

    public function test_each_type_of_subject_has_one_finder_and_one_nobody_added_finds_nothing(): void
    {
        $subjects = new LinkSubjects;
        $person = new Person;
        $subjects->add(SinglePurposeLinkSubject::SessionWaitlistEntry, static fn (string $id): ?LinkSubject => $id === 'found' ? new LinkSubject($person, $person) : null);

        $this->assertTrue($subjects->isAdded(SinglePurposeLinkSubject::SessionWaitlistEntry));
        $this->assertFalse($subjects->isAdded(SinglePurposeLinkSubject::RecoveryCase));
        $this->assertSame($person, $subjects->find(SinglePurposeLinkSubject::SessionWaitlistEntry, 'found')?->record);
        $this->assertNull($subjects->find(SinglePurposeLinkSubject::SessionWaitlistEntry, 'missing'));
        $this->assertNull($subjects->find(SinglePurposeLinkSubject::RecoveryCase, 'found'));
        $this->expectException(\LogicException::class);
        $subjects->add(SinglePurposeLinkSubject::SessionWaitlistEntry, static fn (string $id): ?LinkSubject => null);
    }

    public function test_a_link_goes_to_a_person_or_an_address_and_never_to_both_or_neither(): void
    {
        $record = new Person;
        $this->assertSame('someone@example.org', (new LinkSubject($record, null, 'someone@example.org'))->url);
        foreach ([[$record, 'someone@example.org'], [null, null], [null, '']] as [$person, $address]) {
            try {
                new LinkSubject($record, $person, $address);
                $this->fail('A link to both or neither was taken.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function test_every_type_of_link_has_its_settings_starting_from_the_table(): void
    {
        $declared = [];
        foreach (SinglePurposeLinkSettings::declarations() as $declaration) {
            $this->assertInstanceOf(SettingDeclaration::class, $declaration);
            $declared[$declaration->name] = $declaration->default;
        }
        $this->assertSame([
            'payOverdue' => 3_888_000,
            'confirmSubscription' => 604_800,
            'manageSubscriptions' => 31_536_000,
            'manageRegistration' => 31_536_000,
            'confirmRegistrationAddress' => 31_536_000,
            'waitlistEntry' => 31_536_000,
            'membershipInvitation' => 2_592_000,
            'signatureRequest' => 86_400,
            'noShowAppeal' => 7_776_000,
            'sessionReview' => 7_776_000,
        ], array_combine(
            array_map(static fn (SinglePurposeLinkType $type): string => $type->value, SinglePurposeLinkType::cases()),
            array_map(static fn (SinglePurposeLinkType $type): int|string|bool|array => $declared[SinglePurposeLinkSettings::lifetime($type)], SinglePurposeLinkType::cases()),
        ));
        $this->assertSame([3_600, 1_800], [$declared[SinglePurposeLinkSettings::TOKEN_SECONDS], $declared[SinglePurposeLinkSettings::IDLE_SECONDS]]);
        $this->assertSame([], array_values(array_filter(array_keys($declared), static fn (string $name): bool => str_contains($name, 'WorksOnce'))), 'Once is one act, which the record answers, and no setting.');
        $this->assertCount(2 + count(SinglePurposeLinkType::cases()), $declared);
        $checks = SinglePurposeLinkSettings::checks();
        $this->assertNotNull($checks[SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::PayOverdue)](60));
        $this->assertNull($checks[SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::PayOverdue)](3_600));
        $this->assertNotNull($checks[SinglePurposeLinkSettings::TOKEN_SECONDS](10));
    }
}
