<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\PostBudget\Support\ContractPool;
use PHPUnit\Framework\TestCase;

/**
 * Yarn / Woven Fabric issued by contract (user, 2026-12-07): an issue spread
 * over the jobs' lines — by balance first, past the balance by budget, the
 * rounding kept, nothing lost.
 */
class ContractPoolTest extends TestCase
{
    public function test_an_issue_is_spread_by_balance_then_by_budget(): void
    {
        // Balances 100 and 300: 200 goes 50 / 150.
        $this->assertEquals(['a' => 50.0, 'b' => 150.0], ContractPool::spread(['a' => 500, 'b' => 300], ['a' => 400], 200));
        // A line with nothing left gets nothing while another has a balance.
        $this->assertEquals(['b' => 100.0], ContractPool::spread(['a' => 500, 'b' => 300], ['a' => 500], 100));
        // Past the whole balance (400): the 100 over goes by budget (500 : 300).
        $this->assertEquals(['a' => 162.5, 'b' => 337.5], ContractPool::spread(['a' => 500, 'b' => 300], ['a' => 400], 500));
        // Thirds: the rounding left over is kept, the sum is exact.
        $out = ContractPool::spread(['a' => 1, 'b' => 1, 'c' => 1], [], 100);
        $this->assertEqualsWithDelta(100, array_sum($out), 0.00001);
        $this->assertCount(3, $out);
        // Every budget 0: evenly.
        $this->assertEquals(['a' => 5.0, 'b' => 5.0], ContractPool::spread(['a' => 0, 'b' => 0], [], 10));
    }
}
