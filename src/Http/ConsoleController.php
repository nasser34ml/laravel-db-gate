<?php

namespace ThirtyFourML\DbGate\Http;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\PersonalAccessToken;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\InvestigationRequest;
use ThirtyFourML\DbGate\Investigations;
use ThirtyFourML\DbGate\Models\Call;
use ThirtyFourML\DbGate\Models\Investigation;
use ThirtyFourML\DbGate\Policy\Policy;
use ThirtyFourML\DbGate\Recording\Recorder;

/** Pages for people: agent tokens, investigations and the record of calls. */
class ConsoleController
{
    public function index(Request $request, Policy $policy): View
    {
        Gate::authorize('db-gate.console');
        $person = $request->user();

        return view('db-gate::console', [
            'tokens' => $person->tokens()->latest('id')->get()->filter(Investigations::isAgentToken(...)),
            'investigations' => $this->own($request)->latest()->limit(20)->get(),
            'policy' => $policy,
            'canReview' => Gate::allows('db-gate.review'),
        ]);
    }

    public function createToken(Request $request): RedirectResponse
    {
        Gate::authorize('db-gate.console');
        $data = $request->validate(['name' => 'required|string|max:80', 'days' => 'required|integer|min:1|max:90']);
        $token = $request->user()->createToken($data['name'], [Investigations::ABILITY], now()->addDays((int) $data['days']));

        return to_route('db-gate.console')->with('token', $token->plainTextToken);
    }

    public function deleteToken(Request $request, string $token): RedirectResponse
    {
        Gate::authorize('db-gate.console');
        $found = $request->user()->tokens()->findOrFail($token);
        abort_unless(in_array(Investigations::ABILITY, $found->abilities ?? [], true), 404);

        Investigation::query()->active()->where('token_id', (string) $found->getKey())->update(['revoked_at' => now()]);
        $found->delete();

        return to_route('db-gate.console')->with('status', 'Token deleted. Its investigations are closed.');
    }

    public function open(Request $request, Investigations $investigations): RedirectResponse
    {
        Gate::authorize('db-gate.console');
        $data = $request->validate([
            'token' => 'required|string', 'profile' => 'required|string', 'tenant' => 'nullable|string|max:255',
            'resource' => 'nullable|string|max:64', 'key' => 'nullable|string|max:255', 'purpose' => 'required|string|max:1000',
            'reference' => 'nullable|string|max:255', 'code' => 'nullable|string|max:10',
        ]);
        $token = $request->user()->tokens()->find($data['token']);

        try {
            if (! $token instanceof PersonalAccessToken) {
                throw new GateException('invalid_token', 'Choose one of your own active agent tokens.', 403);
            }
            $investigations->open(
                $request->user(), $token,
                new InvestigationRequest($data['profile'], $data['tenant'] ?? null, $data['resource'] ?? null, $data['key'] ?? null),
                $data['purpose'], $data['code'] ?? null, $data['reference'] ?? null,
            );
        } catch (GateException $e) {
            return back()->withInput($request->except('code'))->withErrors(['open' => $e->getMessage()]);
        }

        return to_route('db-gate.console')->with('status', 'Investigation started. Your agent can work now.');
    }

    public function revoke(Request $request, Investigations $investigations, string $investigation): RedirectResponse
    {
        Gate::authorize('db-gate.console');
        $query = Gate::allows('db-gate.review') ? Investigation::query() : $this->own($request);
        $investigations->revoke($query->findOrFail($investigation));

        return back()->with('status', 'Investigation closed.');
    }

    public function calls(Request $request): View
    {
        Gate::authorize('db-gate.review');
        $filters = $request->validate([
            'investigation_id' => 'nullable|string|max:26', 'tenant' => 'nullable|string|max:255',
            'status' => 'nullable|in:started,ok,refused,failed', 'operation' => 'nullable|string|max:40', 'owner_id' => 'nullable|string|max:255',
        ]);

        return view('db-gate::calls', [
            'calls' => Call::query()->where(array_filter($filters, filled(...)))->latest('id')->simplePaginate(50)->withQueryString(),
            'filters' => $filters,
        ]);
    }

    public function call(Request $request, Recorder $recorder, string $call): View
    {
        Gate::authorize('db-gate.review');
        $found = Call::query()->findOrFail($call);

        // Looking at a stored result is itself recorded, before it is shown.
        $view = $recorder->start([
            'investigation_id' => $found->investigation_id, 'owner_type' => $request->user()->getMorphClass(), 'owner_id' => (string) $request->user()->getKey(),
            'tenant' => $found->tenant, 'transport' => 'person', 'operation' => 'review', 'ip' => $request->ip(), 'user_agent' => $request->userAgent(),
        ], ['call' => $found->id]);
        $recorder->finish($view, 'ok');

        return view('db-gate::call', [
            'call' => $found,
            'investigation' => $found->investigation_id === null ? null : Investigation::query()->find($found->investigation_id),
            'request' => $recorder->reveal($found->request),
            'response' => $recorder->reveal($found->response),
        ]);
    }

    /** @return Builder<Investigation> */
    private function own(Request $request): Builder
    {
        return Investigation::query()
            ->where('owner_type', $request->user()->getMorphClass())
            ->where('owner_id', (string) $request->user()->getKey());
    }
}
