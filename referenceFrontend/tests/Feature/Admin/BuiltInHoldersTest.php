<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\PersonSections;
use App\Support\Kit\NoPermission;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\InPlace;

/**
 * A control of an operation built in for a relationship to the record (docs/design.md PRM-15) is drawn
 * enabled for whoever the page's read shows stands in it, as the server would answer them, and disabled
 * for anyone else without the permission: on a person's page, Save of their details for the person
 * themselves and for their guardian; the Billing section, and the links to the household's people, for an
 * adult of the household, a person with no date of birth on record among them, and not for one under 18,
 * whom the server refuses.
 */
final class BuiltInHoldersTest extends AdminTestCase
{
    /** The household the viewer and the other person share. */
    private const string HOUSEHOLD = 'HouseHouseHouseHouse01';

    public function test_save_is_offered_on_the_viewers_own_record_and_their_childs_and_disabled_on_anothers(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->answerOtherSections(self::ME);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', '/api/v1/people/'.self::ME, 200, self::person(self::ME));
        $this->api->respond('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $own = InPlace::part((string) $this->get('/admin/people/'.self::ME)->assertOk()->getContent(), 'personHead');
        $other = InPlace::part((string) $this->get('/admin/people/'.self::OTHER)->assertOk()->getContent(), 'personHead');

        $this->assertStringContainsString('data-mh-record-save="" data-testid="save">Save</button>', $own, 'The person themselves saves their own details.');
        $this->assertMatchesRegularExpression('/<button type="button"[^>]*disabled[^>]*data-testid="save"/', $other);

        $guardian = ['id' => self::ME, 'etag' => '"r1"', 'name' => 'Sample Guardian', 'email' => null, 'phone' => null];
        $this->api->respond('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['guardians' => [$guardian]]));
        $child = InPlace::part((string) $this->get('/admin/people/'.self::OTHER)->assertOk()->getContent(), 'personHead');

        $this->assertStringContainsString('data-mh-record-save="" data-testid="save">Save</button>', $child, 'A guardian saves their child\'s details.');
    }

    /**
     * The ages of a person of a household whom the server counts as an adult of it.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function adults(): array
    {
        return [
            'a date of birth 18 or more years ago' => [['dateOfBirth' => self::on('-34 years'), 'under18' => false]],
            'no date of birth on record' => [['dateOfBirth' => null, 'under18' => null]],
        ];
    }

    /** @param array<string, mixed> $age */
    #[DataProvider('adults')]
    public function test_a_household_adult_is_offered_the_billing_section_and_the_households_people(array $age): void
    {
        $page = $this->householdPage($age);

        $this->assertStringContainsString('data-testid="billedThings"', PersonPageAnswers::section($page, PersonSections::BILLING), 'An adult of the household reads its people\'s billing.');
        $this->assertStringContainsString('<a href="http://localhost/admin/people/'.self::THIRD.'">The Payer</a>', $page, 'An adult of the household opens its payer\'s page.');
    }

    /**
     * The ages of a person of a household whom the server counts as under 18.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function under18(): array
    {
        return [
            'a date of birth under 18 years ago' => [['dateOfBirth' => self::on('-15 years'), 'under18' => true]],
            'an age saved as under 18' => [['dateOfBirth' => null, 'statedAge' => 'under18', 'under18' => true]],
        ];
    }

    /** @param array<string, mixed> $age */
    #[DataProvider('under18')]
    public function test_a_person_of_the_household_under_18_is_not_offered_what_the_server_refuses_them(array $age): void
    {
        $page = $this->householdPage($age);

        $billing = PersonPageAnswers::section($page, PersonSections::BILLING);
        $this->assertStringContainsString(NoPermission::WORDS, $billing, 'The server refuses them the billing of the household\'s people.');
        $this->assertStringNotContainsString('data-testid="billedThings"', $billing);
        $this->assertStringNotContainsString('data-testid="owed"', $page, 'The Summary leaves out the money lines.');
        $this->assertStringNotContainsString('href="http://localhost/admin/people/'.self::THIRD.'"', $page, 'Nor does it open the payer\'s page to them.');
        $this->assertStringContainsString('The Payer', $page, 'The payer is still named.');
    }

    /**
     * The page of another person of the viewer's household, drawn for a viewer of the given age who holds
     * no permission that reads people.
     *
     * @param  array<string, mixed>  $age  The viewer's age fields, as their own record answers them.
     */
    private function householdPage(array $age): string
    {
        $this->holding(PermissionKey::SystemTaskListView);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['householdId' => self::HOUSEHOLD, 'household' => self::household()]));
        $this->api->respond('GET', '/api/v1/people/'.self::ME, 200, self::person(self::ME, ['householdId' => self::HOUSEHOLD, 'household' => self::household(), ...$age]));

        return (string) $this->get('/admin/people/'.self::OTHER)->assertOk()->getContent();
    }

    /**
     * The household the viewer and the other person share, paid for by a third.
     *
     * @return array<string, mixed>
     */
    private static function household(): array
    {
        $summary = static fn (string $id, string $name): array => ['id' => $id, 'etag' => '"rf79ca34e1874e6846b02670dff991fb9"', 'name' => $name];

        return ['id' => self::HOUSEHOLD, 'etag' => '"ref1ddca45c4cbfc8918b88d485b568e2"', 'payer' => $summary(self::THIRD, 'The Payer'), 'people' => [$summary(self::OTHER, 'Sample Person'), $summary(self::ME, 'Sample Viewer'), $summary(self::THIRD, 'The Payer')], 'plan' => null];
    }
}
