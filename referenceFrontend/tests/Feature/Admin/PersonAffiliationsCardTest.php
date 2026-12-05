<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;

/**
 * A person's affiliations for a lower price on their admin page (docs/design.md MEM-23): the Affiliations card, read
 * with the person, lists each affiliation with its type, the day it runs out and who recorded it, an ended one
 * greyed with its day and reason; Record an affiliation opens its form in a modal, which offers the types not
 * retired and the day it runs out, and sends both with its key; End opens a form that asks the reason and
 * sends it with the affiliation's tag. Record an affiliation is drawn disabled without its permission and on the
 * caller's own record, and End without its permission.
 */
final class PersonAffiliationsCardTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string TAG = '"r2829bdf15c43f83d237ba36e9d60c846"';

    public function test_the_card_lists_each_affiliation_and_record_and_end_open_their_forms(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAffiliationView, PermissionKey::MembersAffiliationCreate, PermissionKey::MembersAffiliationEnd);
        $this->api->answer('GET', self::PERSON, 200, self::withAffiliations([self::affiliation('AffilHoldsHoldsHolds01', '2099-06-14', true), self::affiliation('AffilEndedEndedEnded01', '2099-03-01', false, 'No longer enrolled')]));

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('<h2 class="card-title" id="affiliationsTitle">Affiliations</h2>', $card);
        $this->assertStringContainsString('data-testid="affiliationLine">Student · runs out 14 Jun 2099</span>', $card);
        $this->assertStringContainsString('Recorded by Sample Recorder', $card);
        $this->assertStringContainsString('No longer enrolled', $card);
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'/affiliations/new" data-mh-modal data-mh-target="'.ShowPerson::AFFILIATIONS.'" data-testid="recordAffiliation">Record an affiliation</a>', $card);
        $this->assertSame(1, substr_count($card, 'data-testid="endAffiliation"'), 'End is on the affiliation that holds alone.');
    }

    public function test_without_the_permissions_record_and_end_are_drawn_disabled_and_on_ones_own_record_record_says_why(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAffiliationView);
        $this->api->answer('GET', self::PERSON, 200, self::withAffiliations([self::affiliation('AffilHoldsHoldsHolds01', '2099-06-14', true)]));
        $page = $this->get(self::PAGE)->assertOk();
        self::assertControlDisabled($page, 'recordAffiliation');
        self::assertControlDisabled($page, 'endAffiliation');

        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAffiliationView, PermissionKey::MembersAffiliationCreate);
        $this->api->answer('GET', '/api/v1/people/'.self::ME, 200, self::withAffiliations([], self::ME));
        $this->answerOtherSections(self::ME);
        $card = self::card((string) $this->get('/admin/people/'.self::ME)->assertOk()->getContent());
        $this->assertStringContainsString('You can&#039;t record your own affiliation. Another person records it.', $card);
        $this->assertStringContainsString('disabled', substr($card, (int) strpos($card, 'data-testid="recordAffiliation"') - 200, 200));
    }

    public function test_the_record_form_offers_the_types_and_sends_the_type_and_the_day_with_its_key(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersAffiliationCreate, PermissionKey::MembersAffiliationTypeView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['displayName' => 'Sam Sample']));
        $this->api->answer('GET', '/api/v1/affiliationTypes', 200, self::page([['id' => 'TypeStudentStudentSt01', 'etag' => self::TAG, 'name' => 'Student', 'retiredAt' => null, 'createdAt' => self::at('-9 days'), 'updatedAt' => self::at('-9 days')]]));

        $this->get(self::PAGE.'/affiliations/new')->assertOk()->assertSee('Record an affiliation for Sam Sample')->assertSee('>Student</option>', false)->assertSee('name="runsOutOn"', false);

        $this->api->answer('POST', self::PERSON.'/affiliations', 201, self::affiliation('AffilHoldsHoldsHolds01', '2099-06-14', true));
        $key = str_repeat('a', 32);
        $this->post(self::PAGE.'/affiliations', ['affiliationTypeId' => 'TypeStudentStudentSt01', 'runsOutOn' => '2099-06-14', 'idempotencyKey' => $key])
            ->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'Affiliation recorded.');
        $sent = $this->api->callsTo('POST', self::PERSON.'/affiliations');
        $this->assertSame([['affiliationTypeId' => 'TypeStudentStudentSt01', 'runsOutOn' => '2099-06-14']], array_column($sent, 'body'));
        $this->assertSame($key, $sent[0]['headers']['Idempotency-Key']);
    }

    public function test_the_end_form_sends_the_reason_with_the_affiliations_tag(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersAffiliationView, PermissionKey::MembersAffiliationEnd);
        $this->api->answer('GET', self::PERSON.'/affiliations', 200, self::page([self::affiliation('AffilHoldsHoldsHolds01', '2099-06-14', true)]));

        $this->get(self::PAGE.'/affiliations/AffilHoldsHoldsHolds01/end')->assertOk()->assertSee('End Student')->assertSee('name="reason"', false);

        $this->api->answer('POST', self::PERSON.'/affiliations/AffilHoldsHoldsHolds01/end', 200, self::affiliation('AffilHoldsHoldsHolds01', '2099-06-14', false, 'Left the school'));
        $this->post(self::PAGE.'/affiliations/AffilHoldsHoldsHolds01/end', ['reason' => 'Left the school', 'etag' => self::TAG])
            ->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'Affiliation ended.');
        $sent = $this->api->callsTo('POST', self::PERSON.'/affiliations/AffilHoldsHoldsHolds01/end');
        $this->assertSame([['reason' => 'Left the school']], array_column($sent, 'body'));
        $this->assertSame(self::TAG, $sent[0]['headers']['If-Match']);
    }

    /**
     * The person's read, with their affiliations included.
     *
     * @param  list<array<string, mixed>>  $affiliations  The affiliations, newest first.
     * @param  string  $id  The person's id.
     * @return array<string, mixed>
     */
    private static function withAffiliations(array $affiliations, string $id = self::OTHER): array
    {
        return self::person($id, [
            'included' => ['affiliations' => self::page($affiliations)],
            'includable' => ['affiliations'],
            'includeWaiting' => [],
        ]);
    }

    /**
     * One affiliation as the API answers it to an admin who reads affiliations.
     *
     * @param  string  $id  Its id.
     * @param  string  $runsOutOn  The day it runs out.
     * @param  bool  $holds  Whether it holds.
     * @param  ?string  $endReason  Why it was ended; null for one not ended.
     * @return array<string, mixed>
     */
    private static function affiliation(string $id, string $runsOutOn, bool $holds, ?string $endReason = null): array
    {
        return [
            'id' => $id,
            'etag' => self::TAG,
            'personId' => self::OTHER,
            'affiliationType' => ['id' => 'TypeStudentStudentSt01', 'etag' => self::TAG, 'name' => 'Student'],
            'runsOutOn' => $runsOutOn,
            'holds' => $holds,
            'recordedAt' => self::at('-3 days'),
            'endedAt' => $endReason === null ? null : self::at('-1 day'),
            'recordedBy' => ['id' => 'RecorderRecorderReco01', 'etag' => self::TAG, 'name' => 'Sample Recorder'],
            'recordedByIntegrationKey' => null,
            'endedBy' => $endReason === null ? null : ['id' => 'RecorderRecorderReco01', 'etag' => self::TAG, 'name' => 'Sample Recorder'],
            'endedByIntegrationKey' => null,
            'endReason' => $endReason,
        ];
    }

    /**
     * The Affiliations card, as the page draws it.
     *
     * @param  string  $html  The page.
     */
    private static function card(string $html): string
    {
        $start = strpos($html, '<section class="card" aria-labelledby="affiliationsTitle"');
        self::assertNotFalse($start, 'The page draws the Affiliations card.');

        return substr($html, $start, (int) strpos($html, '</section>', $start) - $start);
    }
}
