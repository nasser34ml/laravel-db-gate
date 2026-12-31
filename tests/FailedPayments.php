<?php

namespace ThirtyFourML\DbGate\Tests;

use ThirtyFourML\DbGate\Named\NamedContext;
use ThirtyFourML\DbGate\Named\NamedInvestigation;

class FailedPayments implements NamedInvestigation
{
    public function name(): string
    {
        return 'failed_payments';
    }

    public function description(): string
    {
        return 'Failed payments of one day, per reason';
    }

    public function profiles(): array
    {
        return ['engineer'];
    }

    public function rules(): array
    {
        return ['day' => 'required|date_format:Y-m-d'];
    }

    public function run(NamedContext $context, array $input): array
    {
        return $context->query('payments')->where('status', 'failed')
            ->where('created_at', '>=', $input['day'])->whereRaw('created_at < DATE_ADD(?, INTERVAL 1 DAY)', [$input['day']])
            ->groupBy('reason')->selectRaw('reason, COUNT(*) AS total')->orderByDesc('total')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }
}
