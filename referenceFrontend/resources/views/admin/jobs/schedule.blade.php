{{--
    The form that schedules one job or runs it once now, a form's own page: the list of jobs that can be
    scheduled opens it in a modal, and it is a page of its own with script off. It asks first whether the job
    runs on a schedule or once now, then how often, as plain choices, each fixed time shown as the
    organization's own; a date and time for a job that runs once at a time; and a field for each option the job
    takes, a yes or no as plain choices. One Save sends it; the API may ask the person to confirm it is them.
    The form carries $idempotencyKey, so a second press schedules the job once, and $drawnAt, the moment a job
    run now is scheduled at, kept with the key.
--}}
@php
    $fieldError = static fn (string $field): ?string => $refusal?->fields[$field] ?? null;
    $jobName = trim(view('admin.jobs.name', ['jobKey' => $jobKey])->render());
    $schedules = [];
    foreach (['minutely', '10minutely', 'hourly', 'daily', 'midnight', 'morning', 'weekly'] as $scheduleName) {
        $schedules[$scheduleName] = trim(view('admin.jobs.scheduleWords', ['schedule' => $scheduleName, 'runAt' => null, 'zone' => $zone])->render());
    }
    $schedules['once'] = 'Once, at the date and time below';
    $chosen = (string) old('schedule', 'daily');
@endphp
<x-layouts.admin :title="'Schedule '.$jobName" width="reading">
    @if ($job === null)
        <x-page-header :title="'Schedule '.$jobName" :back="route('admin.jobs.schedulable')" back-label="Jobs you can schedule" />
        <x-refusal :refusal="$findRefusal" />
    @else
        <x-modal-page operation="scheduleJob" :title="'Schedule '.$jobName" id="scheduleForm" testid="scheduleForm" save="Schedule it"
                      :back="route('admin.jobs.schedulable')"
                      :action="route('admin.jobs.scheduleJob', ['job' => $jobKey])"
                      :refusal="$refusal">
            <x-slot:line>{{ $job->description }}</x-slot:line>
            <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <input type="hidden" name="{{ \App\Http\Controllers\Admin\Jobs\ScheduleJob::DRAWN_AT }}" value="{{ $drawnAt }}">
            <x-choices name="runNow" id="runNow" label="When" class="mb-3" :choices="['0' => 'On a schedule', '1' => 'Once, now']" :value="old('runNow', '0') === '1' ? '1' : '0'" />
            <x-choices class="mb-3" name="schedule" id="schedule" label="How often, on a schedule" stacked :hide-label="false" :value="$chosen" :choices="$schedules" :error="$fieldError('schedule')" />
            <x-field field="runAt" id="runAt" label="Date and time to run once" type="datetime-local" width="medium" :value="old('runAt', '')" :error="$fieldError('runAt')" hint="Times are local time. A job set to run once is removed from the schedule after it runs." />
            @foreach ($job->parameters as $parameter)
                @php
                    $parameterType = is_string($parameter->type) ? $parameter->type : $parameter->type->value;
                    $parameterError = $fieldError('parameters.'.$parameter->name) ?? $fieldError('parameters');
                    $parameterId = 'parameter-'.$loop->index;
                    $parameterLabel = \App\Support\Admin\Words::of($parameter->name);
                @endphp
                <input type="hidden" name="types[{{ $parameter->name }}]" value="{{ $parameterType }}">
                @if ($parameterType === 'boolean')
                    <x-choices class="mb-3" :name="'parameters['.$parameter->name.']'" :id="$parameterId" :label="$parameterLabel" :choices="['' => 'No choice', 'true' => 'Yes', 'false' => 'No']" :value="(string) old('parameters.'.$parameter->name, '')" :error="$parameterError" />
                @else
                    <x-field :field="'parameters.'.$parameter->name" :name="'parameters['.$parameter->name.']'" :id="$parameterId" :label="$parameterLabel" :type="$parameterType === 'number' ? 'number' : 'text'" :width="$parameterType === 'number' ? 'short' : 'full'" :step="$parameterType === 'number' ? 'any' : null"
                             :value="old('parameters.'.$parameter->name, '')" :required="$parameter->required" autocomplete="off" :error="$parameterError" />
                @endif
            @endforeach
        </x-modal-page>
    @endif
</x-layouts.admin>
