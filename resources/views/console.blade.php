@extends('db-gate::layout')
@section('content')
@if (session('token'))
    <div class="note"><strong>Copy this token now. It is shown once.</strong><pre>{{ session('token') }}</pre></div>
@endif

<h2>Start an investigation</h2>
@if ($tokens->isEmpty())
    <p>Create an agent token below first.</p>
@else
<form class="fields" method="post" action="{{ route('db-gate.open') }}">
    @csrf
    <label>Agent <select name="token">@foreach ($tokens as $token)<option value="{{ $token->getKey() }}" @selected(old('token') == $token->getKey())>{{ $token->name }}</option>@endforeach</select></label>
    <label>Profile <select name="profile">@foreach ($policy->profiles() as $profile)<option value="{{ $profile }}" @selected(old('profile', request('profile')) === $profile)>{{ $profile }} ({{ $policy->profile($profile)['scope'] === 'record' ? 'one record' : 'whole tenant' }})</option>@endforeach</select></label>
    <label>Tenant <small>if your app has tenants</small> <input name="tenant" value="{{ old('tenant', request('tenant')) }}"></label>
    <label>Record type <small>for one record</small> <input name="resource" value="{{ old('resource', request('resource')) }}" placeholder="orders"></label>
    <label>Record id <input name="key" value="{{ old('key', request('key')) }}"></label>
    <label>Reference <small>optional ticket</small> <input name="reference" value="{{ old('reference') }}"></label>
    <label class="wide">Purpose <input name="purpose" required minlength="10" value="{{ old('purpose') }}" placeholder="Customer says the order was paid but still shows pending"></label>
    <label>2FA code <input name="code" inputmode="numeric" autocomplete="one-time-code"></label>
    <button>Start</button>
</form>
@endif

<h2>Your investigations</h2>
<div class="scroll"><table>
<tr><th>Purpose</th><th>Profile</th><th>Tenant</th><th>Record</th><th>Rows read</th><th>Ends</th><th></th></tr>
@forelse ($investigations as $item)
<tr>
    <td>{{ $item->purpose }}<br><small>{{ $item->id }}</small></td><td>{{ $item->profile }}</td><td>{{ $item->tenant ?? '-' }}</td>
    <td>{{ $item->resource ? "{$item->resource} {$item->resource_key}" : 'All' }}</td><td>{{ $item->rows_used }}</td>
    <td>{{ $item->isActive() ? $item->expires_at->diffForHumans() : 'Closed' }}</td>
    <td>@if ($item->isActive())<form method="post" action="{{ route('db-gate.revoke', $item->id) }}">@csrf @method('delete')<button>Close</button></form>@endif</td>
</tr>
@empty
<tr><td colspan="7">No investigations yet.</td></tr>
@endforelse
</table></div>

<h2>Agent tokens</h2>
<div class="scroll"><table>
@foreach ($tokens as $token)
<tr><td>{{ $token->name }}</td><td>Expires {{ $token->expires_at?->diffForHumans() ?? 'never' }}</td><td>Last used {{ $token->last_used_at?->diffForHumans() ?? 'never' }}</td>
<td><form method="post" action="{{ route('db-gate.tokens.delete', $token->getKey()) }}">@csrf @method('delete')<button>Delete</button></form></td></tr>
@endforeach
</table></div>
<form class="fields" method="post" action="{{ route('db-gate.tokens.create') }}">
    @csrf
    <label>Name <input name="name" required placeholder="Claude Code laptop"></label>
    <label>Days <input name="days" type="number" min="1" max="90" value="30" required></label>
    <button>Create token</button>
</form>
@endsection
