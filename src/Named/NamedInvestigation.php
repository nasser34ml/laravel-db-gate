<?php

namespace ThirtyFourML\DbGate\Named;

/** A reviewed question with a fixed query, such as "why did signing fail yesterday?". */
interface NamedInvestigation
{
    /** a-z, 0-9 and _ */
    public function name(): string;

    public function description(): string;

    /** @return list<string> */
    public function profiles(): array;

    /** @return array<string, array<int, mixed>|string> Laravel validation rules for the input */
    public function rules(): array;

    /**
     * @param  array<string, mixed>  $input  validated
     * @return list<array<string, mixed>>
     */
    public function run(NamedContext $context, array $input): array;
}
