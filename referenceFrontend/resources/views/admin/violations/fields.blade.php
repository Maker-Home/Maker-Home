{{--
    The fields every form of a violation holds (VIO-2, VIO-8): What happened, the admins' words, which the
    person is never given; Words for the person, which the notice carries where the type tells the person;
    What follows; Where, one area or one tool (App\Http\Controllers\Admin\Violations\ViolationPlaces), and the
    links to evidence, up to ten (<x-repeater>, admin.violations.linkRow). $form is the form's name, whose
    refusal of a field is drawn under it ($faults); $values the values drawn (`happened`, `wordsForPerson`,
    `consequence`, `place`), from the violation or, on Record violation, empty; $links the rows of the links;
    $places the select's options; $consequenceHint what What follows says under it; and $off whether the person
    may not change them, which draws each disabled with the kit's sentence. A form drawn again after a refusal
    holds what was typed.
--}}
@use('App\Http\Controllers\Admin\Violations\ViolationInput')
@use('App\Http\Controllers\Admin\Violations\ViolationPlaces')
<x-field :form="$form" :faults="$faults" field="happened" label="What happened" type="textarea" :rows="5" :value="$values['happened']" :required="! $off" maxlength="4000" hint="The admins' words. The person is never shown them." :no-permission="$off" testid="violationHappened" />
<x-field :form="$form" :faults="$faults" field="wordsForPerson" label="Words for the person" type="textarea" :value="$values['wordsForPerson']" maxlength="2000" hint="Sent to the person where the type tells them. Leave it empty for none." :no-permission="$off" testid="violationWordsForPerson" />
<x-field :form="$form" :faults="$faults" field="consequence" label="What follows" :value="$values['consequence']" maxlength="500" :hint="$consequenceHint" autocomplete="off" :no-permission="$off" testid="violationConsequence" />
<x-field :form="$form" :faults="$faults" :field="ViolationPlaces::FIELD" label="Where" type="select" width="long" :value="$values['place']" :options="$places" hint="The area or the tool where it happened. A steward limited to an area reaches the violations there." :no-permission="$off" testid="violationPlace" />
<fieldset class="mb-3" data-testid="violationLinks">
    <legend class="form-label">Links to evidence</legend>
    <x-repeater :name="ViolationInput::LINKS" thing="link" :rows="$links" :blank="['address' => '']" row="admin.violations.linkRow" :with="['faults' => $faults, 'form' => $form, 'off' => $off]"
                :most="ViolationInput::MOST_LINKS" most-words="A violation holds up to ten links." :disabled="$off ? $form.'-linksOff' : null" testid="violationLinkRow" />
    @if ($off)
        <div class="form-hint" id="{{ $form }}-linksOff">{{ \App\Support\Kit\NoPermission::WORDS }}</div>
    @endif
</fieldset>
