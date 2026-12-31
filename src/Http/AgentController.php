<?php

namespace ThirtyFourML\DbGate\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Gateway;

/** Laravel may keep a controller between requests, so nothing about the request is stored on it. */
class AgentController
{
    public function schema(Request $request): JsonResponse
    {
        return $this->call($request, 'schema', []);
    }

    public function describe(Request $request, string $resource): JsonResponse
    {
        return $this->call($request, 'describe', ['resource' => $resource]);
    }

    public function query(Request $request): JsonResponse
    {
        return $this->call($request, 'query', $request->json()->all());
    }

    public function sql(Request $request): JsonResponse
    {
        return $this->call($request, 'sql', $request->json()->all());
    }

    public function validate(Request $request): JsonResponse
    {
        return $this->call($request, 'validate', $request->json()->all());
    }

    public function investigations(Request $request): JsonResponse
    {
        return $this->call($request, 'investigations', []);
    }

    public function run(Request $request, string $name): JsonResponse
    {
        return $this->call($request, 'run', ['name' => $name, 'input' => $request->json()->all()]);
    }

    /** @param  array<string, mixed>  $input */
    private function call(Request $request, string $operation, array $input): JsonResponse
    {
        try {
            return response()->json(app(Gateway::class)->handle($operation, $input, $request->attributes->get('db-gate.identity'), 'rest'));
        } catch (GateException $e) {
            return response()->json(['error' => $e->reason, 'hint' => $e->getMessage()], $e->status);
        }
    }
}
