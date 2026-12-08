{{--
    The six fields of a violation type (VIO-1), the one card of its new page (admin.violations.typeCreate) and
    of its own page (admin.violations.typeShow): Name, Description, Points, Counts for, in days, whether the
    person is told, and what usually follows, which a new violation of the type starts with. $form is the
    form's name, whose refusal of a field is drawn under it ($faults), $type the type as read, or null on the
    new page, and $off whether the person may not save it, which draws each field disabled with the kit's
    sentence. A form drawn again after a refusal holds what was typed.
--}}
@php($off ??= false)
<x-field :form="$form" :faults="$faults" field="name" label="Name" width="medium" :value="$type?->name ?? ''" :required="! $off" maxlength="80" hint="Such as Safety violation. Unique among the types offered." autocomplete="off" :no-permission="$off" testid="typeName" />
<x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$type?->description ?? ''" maxlength="500" hint="What the rule is, for the admins." :no-permission="$off" testid="typeDescription" />
<x-field-row>
    <x-field :form="$form" :faults="$faults" field="points" label="Points" type="number" width="short" :value="$type === null ? '1' : (string) $type->points" :required="! $off" min="1" max="100" step="1" :no-permission="$off" testid="typePoints" />
    <x-field :form="$form" :faults="$faults" field="countsForDays" label="Counts for" type="number" width="short" :value="$type === null ? '365' : (string) $type->countsForDays" :required="! $off" min="1" max="3650" step="1" hint="How long a violation of it counts, from the day it happened." :no-permission="$off" testid="typeCountsForDays">
        <x-slot:suffix><span class="input-group-text">days</span></x-slot:suffix>
    </x-field>
</x-field-row>
<x-field :form="$form" :faults="$faults" field="personIsTold" label="Tell the person" type="checkbox" value="1" :checked="$type?->personIsTold ?? true" hint="The person, and a guardian while they are under 18, are sent a notice of a violation of it, without the admins' words." :no-permission="$off" testid="typePersonIsTold" />
<x-field :form="$form" :faults="$faults" field="usualConsequence" label="Usually follows" :value="$type?->usualConsequence ?? ''" maxlength="500" hint="Such as A written warning. A new violation of it starts with this." autocomplete="off" :no-permission="$off" testid="typeUsualConsequence" />
