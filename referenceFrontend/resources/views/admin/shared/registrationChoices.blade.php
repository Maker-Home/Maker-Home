{{--
    How a person comes to every session of a program (docs/design.md EVT-28), on a program's form and on a new
    program's fields of New session: two radio buttons, Required: people register here, and Not needed: just
    show up, with the line "It is free." on the second (App\Support\Admin\Sessions\SessionWords::registration()).
    $form and $faults are the form's; $value is the choice drawn, `here` or `none`; $disabled draws it
    disabled with the kit's sentence, for a person who may not manage programs.
--}}
@use('App\ApiClient\SessionRegistration')
@use('App\Support\Admin\Sessions\SessionWords')
@php
    $disabled ??= false;
@endphp
<x-choices class="mb-3" data-testid="registrationChoices" name="registration" :id="$form.'-registration'" label="Registration" stacked :hide-label="false" :value="$value"
           :choices="[SessionRegistration::Here->value => SessionWords::registration(SessionRegistration::Here), SessionRegistration::None->value => SessionWords::registration(SessionRegistration::None)]"
           :hints="[SessionRegistration::None->value => 'It is free.']" :disabled="$disabled" :hint="$disabled ? \App\Support\Kit\NoPermission::WORDS : null"
           :form="$form" :faults="$faults" field="registration" />
