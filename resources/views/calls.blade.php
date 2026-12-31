@extends('db-gate::layout')
@section('content')
<form class="fields" method="get">
    <label>Status <select name="status"><option value="">Any</option>@foreach (['ok', 'refused', 'failed', 'started'] as $status)<option @selected(($filters['status'] ?? '') === $status)>{{ $status }}</option>@endforeach</select></label>
    <label>Tenant <input name="tenant" value="{{ $filters['tenant'] ?? '' }}"></label>
    <label>Person id <input name="owner_id" value="{{ $filters['owner_id'] ?? '' }}"></label>
    <label>Investigation <input name="investigation_id" value="{{ $filters['investigation_id'] ?? '' }}"></label>
    <button>Filter</button>
</form>
<div class="scroll"><table>
<tr><th>Time</th><th>Person</th><th>Tenant</th><th>Call</th><th>Status</th><th>Rows</th><th>Query without values</th></tr>
@forelse ($calls as $call)
<tr>
    <td><a href="{{ route('db-gate.call', $call->id) }}">{{ $call->created_at }}</a></td><td>{{ $call->owner_id }}</td><td>{{ $call->tenant ?? '-' }}</td>
    <td>{{ $call->operation }} <small>{{ $call->transport }}</small></td><td>{{ $call->status }}<br><small>{{ $call->reason }}</small></td>
    <td>{{ $call->row_count }}</td><td><small>{{ Str::limit($call->shape, 160) }}</small></td>
</tr>
@empty
<tr><td colspan="7">Nothing recorded for this filter.</td></tr>
@endforelse
</table></div>
{{ $calls->links() }}
@endsection
