<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use App\Models\Loan;
use App\Models\Member;
use App\Models\Expense;
use App\Models\Transaction;
use App\Models\LoanRepayment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        date_default_timezone_set(get_option('timezone', 'Asia/Dhaka'));
    }

    /**
     * Show the application dashboard.
     *
     * @return \Illuminate\Contracts\Support\Renderable
     */
    public function index()
    {
        $user      = auth()->user();
        $user_type = $user->user_type === 'superadmin' ? 'admin' : $user->user_type;
        $date      = date('Y-m-d');
        $data      = [];

        if ($user_type == 'customer') {
            $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
                ->limit('10')
                ->orderBy('trans_date', 'desc')
                ->get();
            $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
        } else {
            $data = self::adminSummary();
        }

        return view("backend.dashboard-$user_type", $data);
    }

    /**
     * Figures for the admin dashboard; also served to the mobile admin app.
     * Every loan counts, main and emergency, whichever portal it's viewed on.
     */
    public static function adminSummary(): array
    {
        return Loan::withLoanDomain('all', fn () => self::summaryFigures());
    }

    private static function summaryFigures(): array
    {
        $date = date('Y-m-d');
        $data = [];

        $data['recent_transactions'] = Transaction::limit('10')
            ->orderBy('trans_date', 'desc')
            ->get();

        $data['due_repayments'] = LoanRepayment::selectRaw('loan_id, MAX(repayment_date) as repayment_date, COUNT(id) as total_due_repayment, SUM(' . LoanRepayment::amountDueSql() . ') as total_due')
            ->with('loan')
            ->forCurrentLoanDomain()
            ->whereRaw("repayment_date < '$date'")
            ->where('status', 0)
            ->notWrittenOff()
            ->groupBy('loan_id')
            ->get();

        $data['loan_balances'] = Loan::where('status', 1)
            ->selectRaw('currency_id, SUM(applied_amount) as total_amount, SUM(total_paid) as total_paid')
            ->with('currency')
            ->groupBy('currency_id')
            ->get();

        $data['total_customer'] = Member::count();

        // ---- Loan / repayment / recovery summary cards ----
        $baseCurrencyId = base_currency_id();
        $monthStart     = Carbon::now()->startOfMonth()->toDateString();
        $monthEnd       = Carbon::now()->endOfMonth()->toDateString();

        $data['active_loans_count']  = Loan::where('status', 1)->count();
        $data['pending_loans_count'] = Loan::where('status', 0)->count();

        $data['overall_disbursed'] = Loan::where('currency_id', $baseCurrencyId)
            ->whereIn('status', [1, 2, Loan::WRITTEN_OFF])
            ->sum('applied_amount');

        $data['monthly_disbursed'] = Loan::where('currency_id', $baseCurrencyId)
            ->whereIn('status', [1, 2, Loan::WRITTEN_OFF])
            ->whereBetween('release_date', [$monthStart, $monthEnd])
            ->sum('applied_amount');

        $data['overall_recovered'] = LoanRepayment::whereHas('loan', function (Builder $q) use ($baseCurrencyId) {
            $q->where('currency_id', $baseCurrencyId);
        })
            ->sum(DB::raw('interest_paid + principal_paid'));

        $data['monthly_recovered'] = LoanRepayment::whereHas('loan', function (Builder $q) use ($baseCurrencyId) {
            $q->where('currency_id', $baseCurrencyId);
        })
            ->whereBetween('repayment_date', [$monthStart, $monthEnd])
            ->sum(DB::raw('interest_paid + principal_paid'));

        $data['total_overdue'] = LoanRepayment::whereHas('loan', function (Builder $q) use ($baseCurrencyId) {
            $q->where('currency_id', $baseCurrencyId);
        })
            ->where('status', 0)
            ->notWrittenOff()
            ->where('repayment_date', '<', $date)
            ->sum(DB::raw(LoanRepayment::amountDueSql()));

        $data['monthly_overdue'] = LoanRepayment::whereHas('loan', function (Builder $q) use ($baseCurrencyId) {
            $q->where('currency_id', $baseCurrencyId);
        })
            ->where('status', 0)
            ->notWrittenOff()
            ->where('repayment_date', '>=', $monthStart)
            ->where('repayment_date', '<', $date)
            ->sum(DB::raw(LoanRepayment::amountDueSql()));

        $data['total_not_due'] = LoanRepayment::whereHas('loan', function (Builder $q) use ($baseCurrencyId) {
            $q->where('currency_id', $baseCurrencyId);
        })
            ->where('status', 0)
            ->notWrittenOff()
            ->where('repayment_date', '>=', $date)
            ->sum(DB::raw(LoanRepayment::amountDueSql()));

        $data['overall_recovery_rate'] = LoanRepayment::collectionRate($baseCurrencyId);
        $data['monthly_recovery_rate'] = LoanRepayment::collectionRate($baseCurrencyId, $monthStart);

        $data['outstanding_portfolio'] = (float) Loan::where('currency_id', $baseCurrencyId)
            ->where('status', 1)
            ->selectRaw('COALESCE(SUM(applied_amount - COALESCE(total_paid, 0)), 0) as total')
            ->value('total');

        $data['portfolio_at_risk'] = Loan::portfolioAtRisk($baseCurrencyId);

        return $data;
    }

    public function total_customer_widget()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function deposit_requests_widget()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function withdraw_requests_widget()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function loan_requests_widget()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function recovery_pattern_widget()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function recent_transaction_widget()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function due_loan_list()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function active_loan_balances()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function outstanding_portfolio_widget()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function portfolio_at_risk_widget()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function monthly_disbursed_widget()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function pending_loans_widget()
    {
        // Use for Permission Only
        return redirect()->route('dashboard.index');
    }

    public function json_recovery_pattern($currency_id = null)
    {
        echo json_encode(Loan::withLoanDomain('all', fn () => self::recoveryPattern($currency_id ?: base_currency_id())));
    }

    /** This year's recovery chart, all loans. */
    private static function recoveryPattern($currency_id): array
    {
        $today       = Carbon::now()->toDateString();
        $year        = Carbon::now()->year;

        $labels    = [];
        $recovered = [];
        $missed    = [];
        $pending   = [];
        $released  = [];

        for ($m = 1; $m <= 12; $m++) {
            $start = Carbon::createFromDate($year, $m, 1)->startOfMonth();
            $end   = Carbon::createFromDate($year, $m, 1)->endOfMonth();

            $row = LoanRepayment::whereHas('loan', function (Builder $q) use ($currency_id) {
                $q->where('currency_id', $currency_id);
            })
                ->whereBetween('repayment_date', [$start->toDateString(), $end->toDateString()])
                ->selectRaw(
                    "COALESCE(SUM(interest_paid + principal_paid), 0) as recovered,
                     COALESCE(SUM(CASE WHEN status = 0 AND repayment_date < ? THEN " . LoanRepayment::amountDueSql() . " ELSE 0 END), 0) as missed,
                     COALESCE(SUM(CASE WHEN status = 0 AND repayment_date >= ? THEN " . LoanRepayment::amountDueSql() . " ELSE 0 END), 0) as pending",
                    [$today, $today]
                )
                ->first();

            $releasedAmt = Loan::where('currency_id', $currency_id)
                ->whereIn('status', [1, 2, Loan::WRITTEN_OFF])
                ->whereBetween('release_date', [$start->toDateString(), $end->toDateString()])
                ->sum('applied_amount');

            $labels[]    = $start->format('M');
            $recovered[] = round((float) $row->recovered, 2);
            $missed[]    = round((float) $row->missed, 2);
            $pending[]   = round((float) $row->pending, 2);
            $released[]  = round((float) $releasedAmt, 2);
        }

        return [
            'year'      => $year,
            'labels'    => $labels,
            'recovered' => $recovered,
            'missed'    => $missed,
            'pending'   => $pending,
            'released'  => $released,
            // Same definition as the Recovery Rate cards, for this year's installments
            'rate'      => LoanRepayment::collectionRate($currency_id, "$year-01-01"),
        ];
    }
}