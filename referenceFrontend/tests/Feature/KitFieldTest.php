<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\FieldType;
use App\Enums\FieldWidth;
use App\Enums\PictureField;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Tests\TestCase;

/**
 * The kit's field (`<x-field>`): the label tied to its input, the hint and the server's words for a refused field under
 * it named by aria-describedby, what was typed kept when its form is drawn again, and drawn disabled, never left out,
 * where the person may not change it (`docs/reference/frontend.md`, Controls a person may not use).
 */
final class KitFieldTest extends TestCase
{
    /**
     * A form drawn again after the API refused it, naming one field.
     *
     * @param  string  $field  The field the refusal names.
     * @param  string  $words  What it says is wrong.
     */
    private function refused(string $field, string $words): FormFaults
    {
        return new FormFaults('details', new ShownRefusal('invalid', 'Check the form.', [$field => $words]));
    }

    /**
     * What the form sent, as the session keeps it for the page drawn after a refusal.
     *
     * @param  array<string, string>  $input  The fields sent, by name.
     */
    private function typed(array $input): void
    {
        $this->session(['_old_input' => $input]);
        $this->app['request']->setLaravelSession($this->app['session.store']);
    }

    public function test_a_line_is_drawn_with_its_label_hint_and_what_the_record_holds(): void
    {
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="postalAddress.city" label="City" value="Springfield" hint="Where you live." required autocomplete="address-level2" testid="city" />', ['faults' => new FormFaults]);

        $this->assertStringContainsString('<label class="form-label required" for="details-postalAddress-city">City</label>', $html);
        $this->assertMatchesRegularExpression('#<input type="text" class="form-control" id="details-postalAddress-city" name="postalAddress\[city\]"\s+value="Springfield" autocomplete="address-level2" data-testid="city" required aria-describedby="details-postalAddress-city-hint">#', $html);
        $this->assertStringContainsString('<div class="form-hint" id="details-postalAddress-city-hint">Where you live.</div>', $html);
        $this->assertStringNotContainsString('aria-invalid', $html);
    }

    public function test_each_typed_line_takes_its_browser_type(): void
    {
        foreach ([FieldType::Email, FieldType::Number, FieldType::Date, FieldType::DateTime, FieldType::Time, FieldType::Tel, FieldType::Url, FieldType::Search] as $type) {
            $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="one" label="One" :type="$type" value="7" />', ['faults' => new FormFaults, 'type' => $type]);

            $this->assertStringContainsString('<input type="'.$type->value.'" class="form-control" id="details-one" name="one"', $html, $type->value);
        }
    }

    public function test_a_refused_field_shows_the_servers_words_tied_to_its_input_and_keeps_what_was_typed(): void
    {
        $this->typed(['email' => 'not an address']);
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="email" label="Email" type="email" value="kept@example.org" hint="We write to it." />', ['faults' => $this->refused('email', 'Enter an email address.')]);

        $this->assertMatchesRegularExpression('#class="form-control is-invalid"[^>]*value="not an address"[^>]*aria-invalid="true" aria-describedby="details-email-hint details-email-error"#', $html);
        $this->assertStringContainsString('<div class="invalid-feedback" id="details-email-error">Enter an email address.</div>', $html);
    }

    public function test_a_field_of_another_form_shows_no_error_and_what_the_record_holds(): void
    {
        $this->typed(['email' => 'typed in the other form']);
        $html = (string) $this->blade('<x-field form="contact" :faults="$faults" field="email" label="Email" value="kept@example.org" />', ['faults' => $this->refused('email', 'Enter an email address.')]);

        $this->assertStringContainsString('value="kept@example.org"', $html);
        $this->assertStringNotContainsString('invalid', $html);
    }

    public function test_the_operations_field_names_the_error_where_another_is_typed(): void
    {
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="graceDays" api-field="graceSeconds" label="Grace" type="number" />', ['faults' => $this->refused('graceSeconds', 'Too long.')]);

        $this->assertStringContainsString('id="details-graceDays-error">Too long.</div>', $html);
    }

    public function test_the_faults_are_read_from_the_session_where_none_are_given(): void
    {
        $this->session([AdminFeedback::REFUSAL => ['form' => 'details', 'code' => 'invalid', 'message' => 'Check the form.', 'fields' => ['name' => 'Enter a name.']]]);
        $html = (string) $this->blade('<x-field form="details" field="name" label="Name" />');

        $this->assertStringContainsString('id="details-name-error">Enter a name.</div>', $html);
    }

    public function test_a_password_is_never_drawn_back(): void
    {
        $this->typed(['password' => 'typed secret']);
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="password" label="Password" type="password" value="held secret" autocomplete="current-password" />', ['faults' => $this->refused('password', 'Wrong password.')]);

        $this->assertStringContainsString('<input type="password" class="form-control is-invalid" id="details-password" name="password"', $html);
        $this->assertStringContainsString('value=""', $html);
        $this->assertStringNotContainsString('secret"', $html);
    }

    public function test_a_textarea_holds_its_text_in_its_rows(): void
    {
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="note" label="Note" type="textarea" rows="6" value="Bring glasses." maxlength="200" />', ['faults' => new FormFaults]);

        $this->assertStringContainsString('<textarea class="form-control" id="details-note" name="note" rows="6" maxlength="200">Bring glasses.</textarea>', $html);
    }

    public function test_a_select_draws_its_options_with_the_one_held_chosen(): void
    {
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="plan" label="Plan" type="select" value="b" :options="$options" />', ['faults' => new FormFaults, 'options' => ['' => 'None', 'a' => 'Basic', 'Others' => ['b' => 'Full']]]);

        $this->assertStringContainsString('<select class="form-select" id="details-plan" name="plan"', $html);
        $this->assertMatchesRegularExpression('#<option value=""\s*>None</option>\s*<option value="a"\s*>Basic</option>\s*<optgroup label="Others">\s*<option value="b" selected>Full</option>#', $html);
    }

    public function test_a_select_drawn_again_chooses_what_was_sent(): void
    {
        $this->typed(['plan' => 'a']);
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="plan" label="Plan" type="select" value="b" :options="$options" />', ['faults' => $this->refused('plan', 'Choose a plan.'), 'options' => ['a' => 'Basic', 'b' => 'Full']]);

        $this->assertStringContainsString('<option value="a" selected>Basic</option>', $html);
        $this->assertMatchesRegularExpression('#<option value="b"\s*>Full</option>#', $html);
    }

    public function test_a_select_without_options_draws_its_slot(): void
    {
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="plan" label="Plan" type="select"><option value="x">Own</option></x-field>', ['faults' => new FormFaults]);

        $this->assertMatchesRegularExpression('#<select [^>]*>\s*<option value="x">Own</option>\s*</select>#', $html);
    }

    public function test_a_checkbox_sends_its_value_where_ticked_and_is_kept_as_it_was_ticked(): void
    {
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="listed" label="Listed" type="checkbox" checked />', ['faults' => new FormFaults]);

        $this->assertMatchesRegularExpression('#<label class="form-check" for="details-listed">\s*<input type="checkbox" class="form-check-input" id="details-listed" name="listed" value="1" checked\s*>\s*<span class="form-check-label">Listed</span>#', $html);

        $this->typed([]);
        $again = (string) $this->blade('<x-field form="details" :faults="$faults" field="listed" label="Listed" type="checkbox" checked />', ['faults' => $this->refused('listed', 'Not now.')]);

        $this->assertStringNotContainsString(' checked', $again, 'A box left empty when the form was sent stays empty.');
        $this->assertStringContainsString('<div class="invalid-feedback d-block" id="details-listed-error">Not now.</div>', $again);
    }

    public function test_a_switch_is_a_checkbox_drawn_as_a_switch(): void
    {
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="on" label="On" type="switch" value="yes" />', ['faults' => new FormFaults]);

        $this->assertStringContainsString('<label class="form-check form-switch" for="details-on">', $html);
        $this->assertStringContainsString('name="on" value="yes"', $html);
    }

    public function test_a_picture_field_takes_a_picture_the_script_makes_smaller(): void
    {
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="picture" label="Picture" type="file" :picture="$picture" required />', ['faults' => new FormFaults, 'picture' => PictureField::ItemPicture]);

        $this->assertMatchesRegularExpression('#<input type="file" class="form-control" id="details-picture" name="picture"\s+accept="image/png,image/jpeg,image/gif,image/webp" data-mh-picture data-mh-picture-bytes="'.PictureField::ItemPicture->mostBytes().'"#', $html);
        $this->assertStringContainsString(' required', $html);
        $this->assertStringNotContainsString('value=', $html);
    }

    public function test_a_disabled_field_is_drawn_not_sent_and_a_hidden_label_is_still_read(): void
    {
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="name" label="Name" value="Sample Person" disabled hide-label />', ['faults' => new FormFaults]);

        $this->assertStringContainsString('<label class="form-label visually-hidden" for="details-name">Name</label>', $html);
        $this->assertMatchesRegularExpression('#value="Sample Person"\s+disabled>#', $html);
    }

    public function test_a_field_the_person_may_not_change_says_so_in_its_hint(): void
    {
        $html = (string) $this->blade('<x-field form="details" :faults="$faults" field="plan" label="Plan" type="select" :options="[\'a\' => \'Basic\']" hint="Pick one." no-permission />', ['faults' => new FormFaults]);

        $this->assertMatchesRegularExpression('#<select [^>]*\sdisabled aria-describedby="details-plan-hint">#', $html);
        $this->assertStringContainsString('<div class="form-hint" id="details-plan-hint">'.NoPermission::WORDS.'</div>', $html);
        $this->assertStringNotContainsString('Pick one.', $html);
    }

    public function test_a_width_is_written_as_the_fields_class_and_full_writes_none(): void
    {
        $short = (string) $this->blade('<x-field form="details" :faults="$faults" field="dateOfBirth" label="Date of birth" type="date" width="short" />', ['faults' => new FormFaults]);
        $long = (string) $this->blade('<x-field form="details" :faults="$faults" field="email" label="Email" :width="$width" />', ['faults' => new FormFaults, 'width' => FieldWidth::Long]);
        $full = (string) $this->blade('<x-field form="details" :faults="$faults" field="note" label="Note" />', ['faults' => new FormFaults]);

        $this->assertStringContainsString('<div class="mb-3 mh-field--short">', $short);
        $this->assertStringContainsString('<div class="mb-3 mh-field--long">', $long);
        $this->assertStringContainsString('<div class="mb-3">', $full);
        $this->assertStringNotContainsString('mh-field--', $full);
    }

    public function test_a_row_of_fields_writes_its_wrapper_around_them(): void
    {
        $html = (string) $this->blade('<x-field-row testid="cityRow"><x-field form="details" :faults="$faults" field="postalAddress.city" label="City" width="medium" /><x-field form="details" :faults="$faults" field="postalAddress.region" label="State or region" width="short" /></x-field-row>', ['faults' => new FormFaults]);

        $this->assertMatchesRegularExpression('#<div class="mh-field-row" data-testid="cityRow">\s*<div class="mb-3 mh-field--medium">.*<div class="mb-3 mh-field--short">.*</div>\s*</div>#s', $html);
    }
}
