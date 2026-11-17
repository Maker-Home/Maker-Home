{{--
    The form that schedules one task or runs it once now (App\Http\Controllers\Admin\Jobs\ShowScheduleForm),
    a form's own page (<x-modal-page>): the list of tasks that can be scheduled opens it in a modal, and
    it is a page of its own with script off. It asks first whether the task runs on a schedule or once
    now, then how often, as plain choices, each fixed time shown as the organization's own; a date and
    time for a task that runs once at a time; and a field for each option the task takes, a yes or no as
    plain choices. One Save sends it; the API may ask the person to confirm it is them.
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
        <x-page-header :title="'Schedule '.$jobName" :back="route('admin.jobs.schedulable')" back-label="Tasks you can schedule" />
        <x-refusal :refusal="$findRefusal" />
    @else
        <x-modal-page :title="'Schedule '.$jobName" id="scheduleForm" testid="scheduleForm" save="Schedule it"
                      :back="route('admin.jobs.schedulable')"
                      :action="route('admin.jobs.scheduleJob', ['job' => $jobKey])"
                      :refusal="$refusal">
            <x-slot:line>{{ $job->description }}</x-slot:line>
            <x-choices name="runNow" id="runNow" label="When" class="mb-3" :choices="['0' => 'On a schedule', '1' => 'Once, now']" :value="old('runNow', '0') === '1' ? '1' : '0'" />
            <fieldset class="mb-3" @if ($fieldError('schedule') !== null) aria-describedby="scheduleError" @endif>
                <legend class="form-label">How often, on a schedule</legend>
                @foreach ($schedules as $scheduleName => $scheduleLabel)
                    <label class="form-check">
                        <input @class(['form-check-input', 'is-invalid' => $fieldError('schedule') !== null]) type="radio" name="schedule" value="{{ $scheduleName }}" @checked($chosen === $scheduleName)>
                        <span class="form-check-label">{{ $scheduleLabel }}</span>
                    </label>
                @endforeach
                @if ($fieldError('schedule') !== null)
                    <div class="invalid-feedback d-block" id="scheduleError">{{ $fieldError('schedule') }}</div>
                @endif
            </fieldset>
            <div class="mb-3">
                <label class="form-label" for="runAt">Date and time to run once</label>
                <input type="datetime-local" @class(['form-control', 'is-invalid' => $fieldError('runAt') !== null]) id="runAt" name="runAt" value="{{ old('runAt', '') }}" aria-describedby="runAtHelp{{ $fieldError('runAt') !== null ? ' runAtError' : '' }}" @if ($fieldError('runAt') !== null) aria-invalid="true" @endif>
                <div class="form-hint" id="runAtHelp">Times are local time. A task set to run once is removed from the schedule after it runs.</div>
                @if ($fieldError('runAt') !== null)
                    <div class="invalid-feedback" id="runAtError">{{ $fieldError('runAt') }}</div>
                @endif
            </div>
            @foreach ($job->parameters as $parameter)
                @php
                    $parameterType = is_string($parameter->type) ? $parameter->type : $parameter->type->value;
                    $parameterError = $fieldError('parameters.'.$parameter->name) ?? $fieldError('parameters');
                    $parameterId = 'parameter-'.$loop->index;
                    $parameterLabel = \App\Support\Admin\Words::of($parameter->name);
                @endphp
                <div class="mb-3">
                    <input type="hidden" name="types[{{ $parameter->name }}]" value="{{ $parameterType }}">
                    @if ($parameterType === 'boolean')
                        <x-choices :name="'parameters['.$parameter->name.']'" :id="$parameterId" :label="$parameterLabel" :choices="['' => 'No choice', 'true' => 'Yes', 'false' => 'No']" :value="(string) old('parameters.'.$parameter->name, '')" />
                    @else
                        <label @class(['form-label', 'required' => $parameter->required]) for="{{ $parameterId }}">{{ $parameterLabel }}</label>
                        <input type="{{ $parameterType === 'number' ? 'number' : 'text' }}" @if ($parameterType === 'number') step="any" @endif
                               @class(['form-control', 'is-invalid' => $parameterError !== null]) id="{{ $parameterId }}" name="parameters[{{ $parameter->name }}]"
                               value="{{ old('parameters.'.$parameter->name, '') }}" autocomplete="off" @if ($parameterError !== null) aria-describedby="{{ $parameterId }}-error" aria-invalid="true" @endif>
                    @endif
                    @if ($parameterError !== null)
                        <div class="invalid-feedback d-block" id="{{ $parameterId }}-error">{{ $parameterError }}</div>
                    @endif
                </div>
            @endforeach
        </x-modal-page>
    @endif
</x-layouts.admin>
