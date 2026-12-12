<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Violations;

use App\ApiClient\PermissionKey;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\ViolationAnswers as V;

/**
 * Record violation (docs/design.md VIO-2, D317), a page that is its form, with the client faked: the types not
 * retired offered, What follows starting as the type's usual consequence where the address names the type,
 * Record drawn disabled for an admin who may not record violations, and Record, which sends the violation, then
 * its file, and leads to the person's Violations tab.
 */
final class RecordViolationScreenTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER.'/violations/new';

    public function test_the_page_offers_the_types_not_retired_and_starts_what_follows_from_the_type_named(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersViolationCreate, PermissionKey::MembersViolationTypeView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', '/api/v1/violationTypes', 200, A::list([
            V::type('safety', 'Safety violation', ['points' => 2, 'usualConsequence' => 'Retake the safety class']),
            V::type('old', 'Old rule', ['retiredAt' => self::at('-3 days')]),
        ]));

        $html = (string) $this->get(self::PAGE.'?violationTypeId='.A::id('safety'))->assertOk()->getContent();

        $this->assertStringContainsString('<option value="'.A::id('safety').'" selected>Safety violation, 2 points</option>', $html);
        $this->assertStringNotContainsString('Old rule', $html, 'A retired type is offered on no form.');
        $this->assertMatchesRegularExpression('#name="consequence"[^>]*value="Retake the safety class"#', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertMatchesRegularExpression('#<button[^>]*form="recordViolationForm"[^>]*>\s*Record#', $html);
    }

    public function test_an_admin_who_may_not_record_violations_finds_record_and_every_field_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersViolationView, PermissionKey::MembersViolationTypeView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', '/api/v1/violationTypes', 200, A::list([V::type('safety', 'Safety violation')]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<textarea[^>]*name="happened"[^>]*disabled#', $html);
        $this->assertMatchesRegularExpression('#<button[^>]*disabled[^>]*title="[^"]+"[^>]*>\s*Record#', $html);
    }

    public function test_record_sends_the_violation_then_its_file_and_leads_to_the_persons_violations(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersViolationCreate, PermissionKey::MembersViolationEdit, PermissionKey::MembersViolationTypeView);
        $this->api->respond('POST', self::PERSON.'/violations', 201, V::violation('newest', self::OTHER));
        $this->api->respond('POST', '/api/v1/violations/'.A::id('newest').'/files', 201, ['id' => A::id('file'), 'type' => 'png', 'sizeBytes' => 8, 'createdAt' => self::at('-1 minute')]);

        $this->post('/admin/people/'.self::OTHER.'/violations', [
            'violationTypeId' => A::id('safety'), 'occurredAt' => '2030-01-10T10:00', 'happened' => "Ran the saw\r\nwith the guard off. ", 'wordsForPerson' => '', 'consequence' => '',
            'place' => 'area:'.A::id('woodshop'), 'links' => [['address' => ' https://example.org/photo '], ['address' => '']], 'idempotencyKey' => str_repeat('r', 32),
            'file' => UploadedFile::fake()->createWithContent('saw.png', 'PNGBYTES'),
        ])->assertRedirect('http://localhost/admin/people/'.self::OTHER.'#violations')->assertSessionHas('admin.done', 'Violation recorded');

        $sent = $this->api->callsTo('POST', self::PERSON.'/violations');
        $this->assertSame([[
            'violationTypeId' => A::id('safety'), 'occurredAt' => '2030-01-10T15:00:00Z', 'happened' => "Ran the saw\nwith the guard off.",
            'areaId' => A::id('woodshop'), 'links' => ['https://example.org/photo'],
        ]], array_column($sent, 'body'), 'Words for the person and what follows left empty are left out, so the type\'s usual consequence follows.');
        $this->assertSame(str_repeat('r', 32), $sent[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(['PNGBYTES'], array_column($this->api->callsTo('POST', '/api/v1/violations/'.A::id('newest').'/files'), 'body'));
    }
}
