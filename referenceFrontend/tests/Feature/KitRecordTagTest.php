<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Admin\AdminFeedback;
use App\Support\Admin\RecordTags;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Tests\TestCase;

/**
 * The version a form was drawn from (docs/design.md API-26, App\Support\Admin\RecordTags): the tag a form
 * carries is the record's as the view read it, or, after a refusal of the same form that put back what was
 * sent with its tag, the tag that was sent; an empty one for a record given with none. The controller reads it back as
 * sent, null only where the form has no such field. The kit draws it beside the forgery token, in a form's
 * own page, in a box that asks first and in a form a view writes itself.
 */
final class KitRecordTagTest extends TestCase
{
    /** The record's tag as the view read it. */
    private const string TAG = '"r0123456789abcdef0123456789abcdef"';

    /** The tag a form sent before. */
    private const string SENT = '"rfedcba9876543210fedcba9876543210"';

    public function test_a_form_carries_the_records_tag_as_read_and_an_empty_one_for_a_record_given_with_none(): void
    {
        $this->assertSame(self::TAG, RecordTags::forForm($this->page(), 'sample', self::TAG));
        $this->assertSame('', RecordTags::forForm($this->page(), 'sample', null));
    }

    public function test_after_any_refusal_of_the_form_the_tag_sent_is_put_back_and_after_another_forms_or_with_none_put_back_the_records(): void
    {
        $this->assertSame(self::SENT, RecordTags::forForm($this->page('unavailable', 'sample'), 'sample', self::TAG), 'Pressing again repeats that sending.');
        $this->assertSame(self::SENT, RecordTags::forForm($this->page('idempotencyKeyInFlight', 'sample'), 'sample', self::TAG));
        $this->assertSame(self::TAG, RecordTags::forForm($this->page('unavailable', 'other'), 'sample', self::TAG), 'Another form\'s refusal leaves this one\'s tag as read.');
        $this->assertSame(self::SENT, RecordTags::forForm($this->page('changedSinceRead', 'sample'), 'sample', self::TAG), 'After a change made since, the tag sent, so a press again is refused again.');
        $this->assertSame(self::SENT, RecordTags::forForm($this->page('ifMatchNeeded', 'sample'), 'sample', self::TAG));
        $this->assertSame(self::SENT, RecordTags::forForm($this->page('fileRefused', 'sample'), 'sample', self::TAG), 'After any other refusal with what was sent put back, the tag sent, so a press again over a change made meanwhile is refused.');
        $this->assertSame(self::SENT, RecordTags::forForm($this->page('invalidArgument', 'sample'), 'sample', self::TAG), 'A refusal the frontend made itself, before sending, the same.');
        $this->assertTrue(RecordTags::keptFromSending($this->page('invalidArgument', 'sample'), 'sample'), 'The values the form carries as drawn come back from what was sent too.');
        $this->assertFalse(RecordTags::keptFromSending($this->page('invalidArgument', 'other'), 'sample'));
        $this->assertSame(self::TAG, RecordTags::forForm($this->page('fileRefused', 'sample', false), 'sample', self::TAG), 'Where an earlier call saved and the tag was not put back, the record as it now stands.');
    }

    public function test_after_the_key_was_used_already_with_other_details_the_tag_sent_is_put_back_with_the_key(): void
    {
        $this->assertSame(self::SENT, RecordTags::forForm($this->page('idempotencyKeyReused', 'sample'), 'sample', self::TAG), 'A repeat carries what the first sending carried.');
    }

    public function test_the_controller_reads_the_tag_as_sent_and_null_only_for_a_form_without_the_field(): void
    {
        $this->assertSame(self::TAG, RecordTags::sent(Request::create('/form', 'POST', ['etag' => self::TAG])));
        $this->assertSame('', RecordTags::sent(Request::create('/form', 'POST', ['etag' => ''])), 'A record drawn with no tag sends the empty one, and the save is made.');
        $this->assertNull(RecordTags::sent(Request::create('/form', 'POST', ['title' => 'Rules'])));
        $this->assertNull(RecordTags::sent(Request::create('/form', 'POST', ['etag' => ['a']])));
    }

    public function test_the_kit_draws_the_tag_beside_the_forgery_token_in_a_forms_page_a_box_and_a_form_of_its_own(): void
    {
        $field = '<input type="hidden" name="etag" value="'.e(self::TAG).'">';

        $page = (string) $this->blade('<x-modal-page title="Edit" back="/back" action="/save" save="Save" :etag="$etag"><p>Fields</p></x-modal-page>', ['etag' => self::TAG]);
        $box = (string) $this->blade('<x-confirm-action id="box" label="Delete" title="Delete it?" action="/delete" confirm="Delete it" :etag="$etag" />', ['etag' => self::TAG]);
        $own = (string) $this->blade('<x-record-tag :etag="$etag" />', ['etag' => self::TAG]);
        $none = (string) $this->blade('<x-record-tag :etag="$etag" />', ['etag' => null]);
        $untagged = (string) $this->blade('<x-modal-page title="Create" back="/back" action="/save" save="Save"><p>Fields</p></x-modal-page>');

        $this->assertMatchesRegularExpression('#name="_token" value="[^"]*" autocomplete="off">\s*'.preg_quote($field, '#').'#', $page);
        $this->assertMatchesRegularExpression('#name="_token" value="[^"]*" autocomplete="off">\s*'.preg_quote($field, '#').'#', $box);
        $this->assertSame($field, trim($own));
        $this->assertSame('<input type="hidden" name="etag" value="">', trim($none), 'A record given with no tag draws the field empty.');
        $this->assertStringNotContainsString('name="etag"', $untagged, 'A form that changes no record carries none.');
    }

    /**
     * The request for a page, with what the last sending of a form left.
     *
     * @param  ?string  $code  The code of the refusal that sending was answered with; null for none.
     * @param  ?string  $form  The form it answered.
     * @param  bool  $tagPutBack  Whether the sending put back the tag it was sent with, as every refusal with nothing saved does.
     */
    private function page(?string $code = null, ?string $form = null, bool $tagPutBack = true): Request
    {
        $session = new Store('sample', new ArraySessionHandler(10));
        if ($code !== null) {
            $session->put(AdminFeedback::REFUSAL, ['form' => $form, 'code' => $code, 'message' => 'Refused.', 'fields' => []]);
            $session->put('_old_input', $tagPutBack ? ['etag' => self::SENT] : ['name' => 'Typed']);
        }
        $request = Request::create('/page');
        $request->setLaravelSession($session);

        return $request;
    }
}
