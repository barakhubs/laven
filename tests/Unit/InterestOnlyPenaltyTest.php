<?php
namespace Tests\Unit;

use App\Utilities\LoanCalculator;
use PHPUnit\Framework\TestCase;

class InterestOnlyPenaltyTest extends TestCase
{
    public function test_final_installment_penalty_is_on_the_principal_like_other_products(): void
    {
        // AGRIC20261009: 3,000,000 over 6 months at 2.8%, penalty 2.8% a day.
        $rows = (new LoanCalculator(3000000, '2026-08-16', 2.8, 6, '+1 month', 2.8))->get_interest_only();

        // Interest-only months: rate on the 84,000 interest.
        foreach (array_slice($rows, 0, 5) as $row) {
            $this->assertEqualsWithDelta(2352, $row['penalty'], 0.01);
        }
        // Final month carries the 3,000,000 principal: rate on that, as a fixed-rate loan would.
        $this->assertEqualsWithDelta(84000, $rows[5]['penalty'], 0.01);

        $fixed = (new LoanCalculator(3000000, '2026-08-16', 2.8, 1, '+1 month', 2.8))->get_fixed_rate();
        $this->assertEqualsWithDelta($fixed[0]['penalty'], $rows[5]['penalty'], 0.01);
    }
}
