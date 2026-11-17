{{--
    What a saved view keeps, for the forms that save and update one ({@see App\Http\Controllers\Admin\Reports\ReportChoices}):
    the group and each parameter given, as hidden fields named as the run form names them, and listed in
    the report's words so the person sees what they save. $report is the report; $choices what is kept;
    $list, where it is set, the address of the admin list the view is saved from.
--}}
@use('App\Support\Admin\Words')
@php
    $groupTitle = null;
    foreach ($report->columns as $column) {
        if ($column->key === $choices->groupBy) {
            $groupTitle = $column->title;
        }
    }
    $given = $choices->given();
@endphp
<input type="hidden" name="groupBy" value="{{ $choices->groupBy }}">
@foreach ($given as $name => $value)
    <input type="hidden" name="parameters[{{ $name }}]" value="{{ $value }}">
@endforeach
<div class="mb-3" data-testid="viewKeeps">
    <p class="form-label mb-1">It keeps</p>
    @if ($given === [] && $choices->groupBy === '')
        <p class="text-secondary mb-0">No filters and no group: the report as it comes.</p>
    @else
        <dl class="row mb-0">
            @foreach ($given as $name => $value)
                <dt class="col-6">{{ Words::of($name) }}</dt>
                <dd class="col-6">{{ Words::of($value) }}</dd>
            @endforeach
            @if ($choices->groupBy !== '')
                <dt class="col-6">Group by</dt>
                <dd class="col-6">{{ $groupTitle ?? Words::of($choices->groupBy) }}</dd>
            @endif
        </dl>
    @endif
    @if (($list ?? null) !== null)
        <div class="form-hint">A view keeps the list's filters. Change them on the list and save again.</div>
    @else
        <div class="form-hint">A view keeps the filters and the group, not the day. Change them on the report's page, run it, and save again.</div>
    @endif
</div>
