<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * The reader of a form's input: fields read as sent, a field of another shape as empty, a whole number told from an
 * empty field and from text, a query field read from the query alone, and groups keeping their texts by key.
 */
final class FormInputTest extends TestCase
{
    public function test_fields_are_read_as_sent_and_a_field_of_another_shape_reads_as_empty(): void
    {
        $request = Request::create('/form', 'POST', [
            'name' => ' Helpers ',
            'listed' => ['one', ['nested'], 'two'],
            'named' => ['members' => 'view', 'money' => ['x']],
            'lines' => "first\r\n\r\nsecond\nthird\r",
            'box' => '1',
            'notText' => ['x'],
        ]);

        $this->assertSame(' Helpers ', FormInput::text($request, 'name'));
        $this->assertSame('', FormInput::text($request, 'notText'));
        $this->assertSame('', FormInput::text($request, 'missing'));
        $this->assertSame(['one', 'two'], FormInput::values($request, 'listed'));
        $this->assertSame([], FormInput::values($request, 'name'));
        $this->assertSame(['members' => 'view'], FormInput::named($request, 'named'));
        $this->assertSame(['first', 'second', 'third'], FormInput::lines($request, 'lines'));
        $this->assertTrue(FormInput::ticked($request, 'box'));
        $this->assertFalse(FormInput::ticked($request, 'name'));
    }

    public function test_a_whole_number_is_told_from_an_empty_field_and_from_text(): void
    {
        $request = Request::create('/form', 'POST', ['every' => '300', 'empty' => '', 'words' => 'often', 'negative' => '-5', 'decimal' => '1.5']);

        $this->assertSame(300, FormInput::wholeNumber($request, 'every', 'How often is a number.'));
        $this->assertNull(FormInput::wholeNumber($request, 'empty', 'How often is a number.'));
        foreach (['words', 'negative', 'decimal'] as $field) {
            $refused = FormInput::wholeNumber($request, $field, 'How often is a number.');
            $this->assertInstanceOf(ShownRefusal::class, $refused, $field);
            $this->assertSame('invalidArgument', $refused->code);
            $this->assertSame('How often is a number.', $refused->message);
            $this->assertSame([$field], array_keys($refused->fields), 'The refusal marks the field.');
        }
    }

    public function test_the_query_gives_text_and_yes_or_no(): void
    {
        $request = Request::create('/list?cursor=abc&empty=&quiet=yes&revoked=no&other=maybe&many[]=x');

        $this->assertSame('abc', FormInput::query($request, 'cursor'));
        $this->assertNull(FormInput::query($request, 'empty'));
        $this->assertNull(FormInput::query($request, 'many'));
        $this->assertTrue(FormInput::yesOrNo($request, 'quiet'));
        $this->assertFalse(FormInput::yesOrNo($request, 'revoked'));
        $this->assertNull(FormInput::yesOrNo($request, 'other'));
    }

    public function test_text_sent_is_told_apart_from_text_not_sent(): void
    {
        $request = Request::create('/form', 'POST', ['name' => '  padded  ', 'empty' => '', 'list' => ['a']]);

        $this->assertSame('  padded  ', FormInput::sent($request, 'name'));
        $this->assertSame('', FormInput::sent($request, 'empty'));
        $this->assertNull(FormInput::filled($request, 'empty'));
        $this->assertNull(FormInput::sent($request, 'list'));
        $this->assertNull(FormInput::sent($request, 'missing'));
    }

    public function test_a_query_field_is_read_from_the_query_alone_and_never_the_body(): void
    {
        $request = Request::create('/page?cursor=next&blank=', 'POST', ['cursor' => 'fromTheBody', 'state' => 'fromTheBody']);

        $this->assertSame('next', FormInput::query($request, 'cursor'));
        $this->assertNull(FormInput::query($request, 'blank'));
        $this->assertNull(FormInput::query($request, 'state'));
    }

    public function test_groups_keep_their_texts_by_key_and_leave_out_the_rest(): void
    {
        $request = Request::create('/form', 'POST', ['settings' => ['one' => '1', 'nested' => ['x']], 'hooks' => ['person.created', 'role.ended'], 'box' => '1', 'other' => 'on']);

        $this->assertSame(['one' => '1'], FormInput::named($request, 'settings'));
        $this->assertSame(['person.created', 'role.ended'], FormInput::values($request, 'hooks'));
        $this->assertSame([], FormInput::named($request, 'box'));
        $this->assertTrue(FormInput::ticked($request, 'box'));
        $this->assertFalse(FormInput::ticked($request, 'other'));
        $this->assertFalse(FormInput::ticked($request, 'missing'));
    }
}
