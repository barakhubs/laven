<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\LoanWriteOff;
use App\Services\LoanWriteOffService;
use App\Utilities\CreditScoreCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Writing loans off, reversing a write-off, and the written-off loans
 * report. Super Admins only (routes are in the superadmin group).
 */
class LoanWriteOffController extends Controller
{
    public function __construct()
    {
        date_default_timezone_set(get_option('timezone', 'Asia/Dhaka'));
    }

    /** The write-off page: what the loan owes, what the reserve pays, what is written off. */
    public function create($id)
    {
        $loan = Loan::findOrFail($id);
        if ($loan->status != 1) {
            return redirect()->route('loans.show', $loan->id)->with('error', _lang('Only active loans can be written off.'));
        }

        $plan  = null;
        $error = null;
        try {
            $plan = LoanWriteOffService::preview($loan);
        } catch (\InvalidArgumentException $e) {
            $error = $e->getMessage();
        }
        $alert_col = 'col-lg-10 offset-lg-1';

        return view('backend.loan.write_off', compact('loan', 'plan', 'error', 'alert_col'));
    }

    public function store(Request $request, $id)
    {
        $request->validate([
            'reason'  => 'required|string|max:1000',
            'confirm' => 'accepted',
        ], [
            'confirm.accepted' => _lang('Tick the box to confirm the write-off.'),
        ]);

        DB::beginTransaction();
        $loan = Loan::lockForUpdate()->findOrFail($id);

        try {
            $writeOff = LoanWriteOffService::apply($loan, $request->reason);
        } catch (\InvalidArgumentException $e) {
            DB::rollBack();
            return back()->withInput()->with('error', $e->getMessage());
        }

        AuditLog::log('updated', 'Loan', $loan->id, $loan->loan_id . ' (' . $loan->borrower->name . ')',
            ['status' => 'Approved', 'owed' => round($writeOff->owed_principal + $writeOff->owed_interest + $writeOff->owed_penalty, 2)],
            ['status' => 'Written Off', 'reserve_applied' => (float) $writeOff->reserve_applied, 'written_off' => (float) $writeOff->amount,
             'principal' => (float) $writeOff->principal, 'interest' => (float) $writeOff->interest, 'penalty' => (float) $writeOff->penalty],
            'Wrote off loan: ' . $writeOff->reason);

        DB::commit();

        CreditScoreCalculator::recalculate($loan);

        $currency = currency($loan->currency->name);
        $message  = _lang('Loan written off') . ': ' . decimalPlace($writeOff->amount, $currency) . '.';
        if ($writeOff->reserve_applied > 0) {
            $message .= ' ' . decimalPlace($writeOff->reserve_applied, $currency) . ' ' . _lang('was first taken from the 30% reserve.');
        }

        return redirect()->route('loans.show', $loan->id)->with('success', $message);
    }

    /** Undo a write-off made by mistake (only while nothing has been recovered). */
    public function reverse(Request $request, $id)
    {
        $request->validate(['reversal_reason' => 'required|string|max:1000']);

        DB::beginTransaction();
        $writeOff = LoanWriteOff::findOrFail($id);
        $loan     = Loan::lockForUpdate()->findOrFail($writeOff->loan_id);
        $writeOff = LoanWriteOff::lockForUpdate()->findOrFail($id);

        try {
            LoanWriteOffService::reverse($loan, $writeOff, $request->reversal_reason);
        } catch (\InvalidArgumentException $e) {
            DB::rollBack();
            return back()->with('error', $e->getMessage());
        }

        AuditLog::log('updated', 'Loan', $loan->id, $loan->loan_id . ' (' . $loan->borrower->name . ')',
            ['status' => 'Written Off', 'written_off' => (float) $writeOff->amount],
            ['status' => 'Approved', 'reserve_returned' => (float) $writeOff->reserve_applied],
            'Reversed write-off: ' . $writeOff->reversal_reason);

        DB::commit();

        CreditScoreCalculator::recalculate($loan);

        return redirect()->route('loans.show', $loan->id)->with('success', _lang('Write-off reversed. The loan is active again.'));
    }

    /** Written-off loans: written off, recovered, still to recover. */
    public function report(Request $request)
    {
        $from = $request->query('date1');
        $to   = $request->query('date2');

        $writeOffs = LoanWriteOff::active()
            ->with(['loan.borrower.loan_officer', 'loan.borrower.branch', 'loan.currency', 'created_by'])
            ->whereHas('loan')
            ->when($from, fn ($q) => $q->where('written_off_on', '>=', $from))
            ->when($to, fn ($q) => $q->where('written_off_on', '<=', $to))
            ->orderByDesc('written_off_on')->orderByDesc('id')
            ->get();

        $recovered = \App\Models\LoanPayment::withoutGlobalScopes()
            ->whereIn('write_off_id', $writeOffs->pluck('id')->all() ?: [0])
            ->groupBy('write_off_id')
            ->selectRaw('write_off_id, SUM(total_amount) as total, MAX(paid_at) as last_paid')
            ->get()->keyBy('write_off_id');

        $rows = $writeOffs->map(fn ($w) => [
            'write_off' => $w,
            'loan'      => $w->loan,
            'recovered' => round((float) ($recovered[$w->id]->total ?? 0), 2),
            'last_paid' => $recovered[$w->id]->last_paid ?? null,
        ])->map(fn ($r) => $r + ['outstanding' => max(0, round((float) $r['write_off']->amount - $r['recovered'], 2))]);

        // Totals per currency, and per officer / branch.
        $byCurrency = $rows->groupBy(fn ($r) => $r['loan']->currency->name)->map(fn ($g) => [
            'count'       => $g->count(),
            'amount'      => round($g->sum(fn ($r) => (float) $r['write_off']->amount), 2),
            'reserve'     => round($g->sum(fn ($r) => (float) $r['write_off']->reserve_applied), 2),
            'recovered'   => round($g->sum('recovered'), 2),
            'outstanding' => round($g->sum('outstanding'), 2),
        ]);
        $groupBy = $request->query('group', 'officer') === 'branch' ? 'branch' : 'officer';
        $groups  = $rows->groupBy(fn ($r) => ($groupBy === 'branch'
            ? ($r['loan']->borrower->branch->name ?? _lang('Main Branch'))
            : ($r['loan']->borrower->loan_officer->name ?? _lang('No officer'))) . '|' . $r['loan']->currency->name)
            ->map(fn ($g, $key) => [
                'name'      => explode('|', $key)[0],
                'currency'  => explode('|', $key)[1],
                'count'     => $g->count(),
                'amount'    => round($g->sum(fn ($r) => (float) $r['write_off']->amount), 2),
                'recovered' => round($g->sum('recovered'), 2),
            ])->sortByDesc('amount')->values();

        return view('backend.reports.written_off_loans', compact('rows', 'byCurrency', 'groups', 'groupBy', 'from', 'to'));
    }
}
