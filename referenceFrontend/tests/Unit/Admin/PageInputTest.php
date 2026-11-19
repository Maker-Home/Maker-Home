<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\ChangeDocumentRequest;
use App\ApiClient\ChangeDocumentRequestAudienceSet;
use App\ApiClient\CreateDocumentRequest;
use App\ApiClient\Document;
use App\ApiClient\DocumentAudience;
use App\ApiClient\Omitted;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PublishDocumentVersionRequest;
use App\ApiClient\StoredFileType;
use App\Http\Controllers\Admin\Pages\AddPageFile;
use App\Http\Controllers\Admin\Pages\PageInput;
use App\Http\Controllers\Admin\Pages\PageWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers;

/**
 * What the page forms send (docs/design.md CNT-1, CNT-3): the audience chosen as a set and the record it
 * names, a choice of one plan or role with none named refused here, a change that sends only what
 * differs from the page as it stands, the name a file is put at, and the words the screens say a page's
 * facts in.
 */
final class PageInputTest extends TestCase
{
    /** A plan's id. */
    private const string PLAN = 'PlanPlanPlanPlanPlan01';

    /**
     * A page as it stands.
     *
     * @param  ?array{set: string, recordId: ?string}  $audience  Its audience; null for everyone.
     */
    private static function page(?array $audience): Document
    {
        return Document::fromArray(['id' => 'PagePagePagePagePage01', 'title' => 'Rules', 'body' => "Line one.\nLine two.\n", 'audience' => $audience, 'inMenu' => true,
            'version' => 4, 'changedAt' => ContractAnswers::MOMENT, 'retiredAt' => null, 'yours' => ['mayChange' => true], 'files' => []]);
    }

    /**
     * The form as a browser sends it.
     *
     * @param  array<string, string>  $fields  The fields.
     */
    private static function sent(array $fields): PageInput
    {
        return PageInput::fromRequest(Request::create('/admin/pages', 'POST', $fields));
    }

    public function test_a_new_page_sends_its_audience_as_a_set_and_the_record_it_names(): void
    {
        $page = self::sent(['title' => 'Rules', 'body' => "One\r\nTwo", 'audience' => 'onPlan', 'planId' => self::PLAN, 'roleId' => 'ignored'])->toCreate();

        $this->assertInstanceOf(CreateDocumentRequest::class, $page);
        $this->assertSame("One\nTwo", $page->body);
        $this->assertSame(ChangeDocumentRequestAudienceSet::OnPlan, $page->audience?->set);
        $this->assertSame(self::PLAN, $page->audience->recordId);

        $open = self::sent(['title' => 'Hours', 'body' => '', 'audience' => 'everyone'])->toCreate();
        $this->assertInstanceOf(CreateDocumentRequest::class, $open);
        $this->assertNull($open->audience);

        $members = self::sent(['title' => 'Hours', 'body' => '', 'audience' => 'goodStanding', 'planId' => self::PLAN])->toCreate();
        $this->assertInstanceOf(CreateDocumentRequest::class, $members);
        $this->assertSame(Omitted::Field, $members->audience?->recordId, 'A set that names no record sends none.');
    }

    public function test_a_plan_or_role_chosen_with_none_named_or_no_audience_is_refused_on_its_field(): void
    {
        $plan = self::sent(['title' => 'Rules', 'audience' => 'onPlan'])->toCreate();
        $role = self::sent(['title' => 'Rules', 'audience' => 'roleHolders'])->toCreate();
        $none = self::sent(['title' => 'Rules'])->toCreate();

        $this->assertInstanceOf(ShownRefusal::class, $plan);
        $this->assertSame(['audience.recordId' => 'Choose a plan.'], $plan->fields);
        $this->assertInstanceOf(ShownRefusal::class, $role);
        $this->assertSame(['audience.recordId' => 'Choose a role.'], $role->fields);
        $this->assertInstanceOf(ShownRefusal::class, $none);
        $this->assertSame('malformed', $none->code);
    }

    public function test_a_change_sends_a_new_text_whole_as_a_version_and_a_new_audience_apart(): void
    {
        $page = self::page(['set' => 'roleHolders', 'recordId' => 'RoleRoleRoleRoleRole01']);
        $same = self::sent(['title' => 'Rules', 'body' => "Line one.\r\nLine two.", 'audience' => 'roleHolders', 'roleId' => 'RoleRoleRoleRoleRole01']);
        $title = self::sent(['title' => 'New rules', 'body' => "Line one.\nLine two.", 'audience' => 'roleHolders', 'roleId' => 'RoleRoleRoleRoleRole01']);
        $audience = self::sent(['title' => 'Rules', 'body' => "Line one.\nLine two.", 'audience' => 'everyone']);

        $this->assertNull($same->toVersion($page, 4), 'Nothing differs, so no version is sent.');
        $this->assertNull($same->toChange($page));
        $version = $title->toVersion($page, 3);
        $this->assertInstanceOf(PublishDocumentVersionRequest::class, $version);
        $this->assertSame(['New rules', "Line one.\nLine two.", 3], [$version->title, $version->body, $version->fromVersion], 'A version is sent whole.');
        $this->assertNull($title->toChange($page), 'An audience left as it was is not sent again.');
        $this->assertNull($audience->toVersion($page, 4));
        $change = $audience->toChange($page);
        $this->assertInstanceOf(ChangeDocumentRequest::class, $change);
        $this->assertNull($change->audience, 'Everyone is sent as no audience.');
    }

    public function test_the_form_starts_from_the_page_as_it_stands(): void
    {
        $input = PageInput::fromPage(self::page(['set' => 'onPlan', 'recordId' => self::PLAN]));

        $this->assertSame(['Rules', 'onPlan', self::PLAN, ''], [$input->title, $input->audience, $input->planId, $input->roleId]);
        $this->assertSame('everyone', PageInput::fromPage(self::page(null))->audience);
        $this->assertSame('goodStanding', PageInput::blank()->audience);
    }

    public function test_a_file_is_put_at_the_name_given_or_its_own_made_fit(): void
    {
        $this->assertSame('rules.pdf', AddPageFile::nameOf(' rules.pdf ', 'other.pdf'));
        $this->assertSame('Shop-rules-final.pdf', AddPageFile::nameOf('', 'Shop rules (final).pdf'));
        $this->assertSame('map.png', AddPageFile::nameOf('', '..map.png'));
        $this->assertNull(AddPageFile::nameOf('../rules', 'rules.pdf'));
        $this->assertNull(AddPageFile::nameOf('', '((()))'));
    }

    public function test_a_pages_facts_are_said_in_words(): void
    {
        $this->assertSame('Everyone', PageWords::audience(null));
        $this->assertSame('Members on the plan Sample basic', PageWords::audience(new DocumentAudience(PeopleSetKey::OnPlan, self::PLAN), [self::PLAN => 'Sample basic']));
        $this->assertSame('People who hold a role', PageWords::audience(new DocumentAudience(PeopleSetKey::RoleHolders, 'Unknown')));
        $this->assertSame(['Holders of a certification', 'People registered for an event', 'Instructors'], [
            PageWords::audience(new DocumentAudience(PeopleSetKey::CertificationHolders, self::PLAN)),
            PageWords::audience(new DocumentAudience(PeopleSetKey::EventRegistrants, self::PLAN)),
            PageWords::audience(new DocumentAudience(PeopleSetKey::Instructors, null)),
        ]);
        $this->assertSame('Members nearby', PageWords::audience(new DocumentAudience('membersNearby', null)), 'A set a newer server sends reads as its own words.');
        $this->assertSame(['999 bytes', '1 byte', '1.5 KB', '2.5 MB'], [PageWords::size(999), PageWords::size(1), PageWords::size(1500), PageWords::size(2500000)]);
        $this->assertSame('PDF document', PageWords::type(StoredFileType::Pdf));
        $this->assertSame('![map.png](file:FileFileFileFileFile01)', PageWords::mark('FileFileFileFileFile01', 'map.png', StoredFileType::Png));
        $this->assertSame('[rules.pdf](file:FileFileFileFileFile01)', PageWords::mark('FileFileFileFileFile01', 'rules.pdf', StoredFileType::Pdf));
    }
}
