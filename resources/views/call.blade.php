@extends('db-gate::layout')
@section('content')
<p><strong>{{ $call->operation }}</strong> by person {{ $call->owner_id }} at {{ $call->created_at }}, {{ $call->status }} {{ $call->reason }}, {{ $call->row_count }} rows, {{ $call->duration_ms ?? 0 }} ms, from {{ $call->ip }}</p>
@if ($investigation)
    <p>Purpose: {{ $investigation->purpose }} <a href="{{ route('db-gate.calls', ['investigation_id' => $investigation->id]) }}">All calls of this investigation</a></p>
    @if ($investigation->isActive())<form method="post" action="{{ route('db-gate.revoke', $investigation->id) }}">@csrf @method('delete')<button style="width:auto">Close this investigation</button></form>@endif
@endif
<h2>What the agent sent</h2>
<pre>{{ $request === null ? 'Removed after the retention period.' : json_encode($request, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
<h2>What the agent received</h2>
<pre>{{ $response === null ? 'Nothing, or removed after the retention period.' : json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
@endsection
