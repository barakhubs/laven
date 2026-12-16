<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\LoanRepayment;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * A printable payment schedule for one loan, for the client to keep: every
 * installment with its due date, what to pay, what has been paid and what
 * is left, in plain words and in black and white. The print page and the
 * PDF download both use this, so they always agree.
 */
class LoanScheduleService
{
    /** How often the client pays, in plain words, by the product's term period. */
    private const FREQUENCY = [
        '+1 day'   => 'Every day',
        '+3 day'   => 'Every 3 days',
        '+5 day'   => 'Every 5 days',
        '+7 day'   => 'Every week',
        '+10 day'  => 'Every 10 days',
        '+14 day'  => 'Every 2 weeks',
        '+15 day'  => 'Every 15 days',
        '+21 day'  => 'Every 3 weeks',
        '+1 month' => 'Every month',
        '+2 month' => 'Every 2 months',
        '+3 month' => 'Every 3 months',
        '+4 month' => 'Every 4 months',
        '+6 month' => 'Every 6 months',
        '+9 month' => 'Every 9 months',
        '+1 year'  => 'Every year',
    ];

    /** View data for backend.loan.schedule_print. */
    public static function data(Loan $loan): array
    {
        $loan->loadMissing(['borrower', 'currency', 'loan_product']);
        $today    = Carbon::today();
        $cur      = currency($loan->currency->name);
        $proposed = (int) $loan->status === 0;

        $repayments = LoanRepayment::withoutGlobalScopes()->where('loan_id', $loan->id)->orderBy('id')->get();
        $rows       = [];

        if ($proposed && $repayments->isEmpty()) {
            // Installments are only saved on approval; show what approval will create.
            $schedule = $loan->loan_product ? $loan->calculateSchedule() : ['repayments' => [], 'payable' => 0];
            foreach ($schedule['repayments'] as $r) {
                $rows[] = self::row(Carbon::parse($r['date']), ['amount' => (float) $r['amount_to_pay'], 'left' => (float) $r['amount_to_pay'], 'state' => 'upcoming']);
            }
            $payable = (float) $schedule['payable'];
        } else {
            // What the 30% savings will pay: the last installments, newest first.
            $coverage = [];
            if (in_array((int) $loan->status, [1, Loan::WRITTEN_OFF]) && LoanReserveService::required($loan)) {
                $coverage = LoanReserveService::coverage($loan, LoanRepaymentService::arrears($loan, $today->toDateString())['installments']);
            }

            // Installments replaced by a reschedule are not the client's plan any more.
            foreach ($repayments->where('is_rescheduled', '!=', 1) as $r) {
                $due = Carbon::parse($r->getRawOriginal('repayment_date'))->startOfDay();

                // Late fee kept by a reschedule is part of what is due on the date.
                $carried    = (float) $r->penalty_carried;
                $penaltyIn  = (float) $r->penalty_paid;
                $forgiven   = round((float) $r->interest_waived + (float) $r->penalty_waived, 2);
                $installIn  = round((float) $r->interest_paid + (float) $r->principal_paid, 2);
                $line       = [
                    'amount'   => (float) $r->amount_to_pay + $carried,
                    'carried'  => $carried,
                    'fee_paid' => $penaltyIn,
                    'forgiven' => $forgiven,
                ];

                if ((int) $r->status === 1) {
                    // Older installments were closed without recording the split: count them as paid in full.
                    if ($installIn <= 0) {
                        $installIn = max(0, (float) $r->amount_to_pay - (float) $r->interest_waived);
                    }
                    $daysLate = $r->cleared_at ? max(0, (int) $due->diffInDays(Carbon::parse($r->cleared_at)->startOfDay(), false)) : 0;
                    $rows[]   = self::row($due, $line + ['paid' => $installIn + $penaltyIn, 'state' => 'paid', 'days_late' => $daysLate]);
                    continue;
                }

                $owed        = LoanRepaymentService::due($r, $today);
                $carriedLeft = max(0, $carried - $penaltyIn - (float) $r->penalty_waived);
                $paid        = round($installIn + $penaltyIn, 2);
                $daysLate    = $today->gt($due) ? (int) $due->diffInDays($today) : 0;
                $state       = $daysLate > 0 ? 'overdue' : ($today->eq($due) ? 'today' : ($paid > 0 ? 'part' : 'upcoming'));
                $rows[]      = self::row($due, $line + [
                    'paid'      => $paid,
                    'left'      => $owed['total'],
                    'late_fee'  => max(0, $owed['penalty'] - $carriedLeft),
                    'state'     => $state,
                    'days_late' => $daysLate,
                    'savings'   => (float) ($coverage[$r->id] ?? 0),
                ]);
            }
            $payable = (float) $loan->total_payable;
        }

        foreach ($rows as $i => &$row) {
            $row['no'] = $i + 1;
        }
        unset($row);

        $rows    = collect($rows);
        $open    = $rows->where('state', '!=', 'paid');
        $overdue = $rows->where('state', 'overdue');
        $next    = $open->first(fn ($r) => $r['state'] !== 'overdue');

        $reschedule = \App\Models\LoanReschedule::where('loan_id', $loan->id)->orderByDesc('id')->first();

        return [
            'loan'       => $loan,
            'member'     => $loan->borrower,
            'cur'        => $cur,
            'proposed'   => $proposed,
            'printed'    => now()->format(get_date_format()),
            'frequency'  => _lang(self::FREQUENCY[optional($loan->loan_product)->term_period] ?? 'As shown below'),
            'borrowed'   => (float) $loan->applied_amount,
            'interest'   => max(0, round($payable - (float) $loan->applied_amount, 2)),
            'payable'    => $payable,
            'rows'       => $rows->all(),
            'totals'     => [
                // Installments are rounded each; show the exact loan total when that is all the difference is.
                'amount' => abs($rows->sum('amount') - ($payable + $rows->sum('carried'))) < 1 ? round($payable + $rows->sum('carried'), 2) : round($rows->sum('amount'), 2),
                'paid'   => round($rows->sum('paid'), 2),
                'left'   => round($rows->sum('left'), 2),
            ],
            'late_fees'  => round($rows->sum('late_fee'), 2),
            'carried'    => round($rows->sum('carried'), 2),
            'overdue'    => ['count' => $overdue->count(), 'total' => round($overdue->sum('left'), 2), 'days' => (int) $overdue->max('days_late')],
            'next'       => $next,
            'savings'    => round($rows->sum('savings'), 2),
            'rescheduled_on' => $reschedule ? $reschedule->rescheduled_on->format(get_date_format()) : null,
        ];
    }

    /**
     * One installment line. state: paid, part, today, overdue or upcoming.
     * amount: due on the date (earlier late fee kept by a reschedule
     * included, as carried). paid: everything paid into it, late fees
     * included (fee_paid). left: still to pay today, new late fee
     * (late_fee) included. savings: what the 30% savings will pay of it.
     */
    private static function row(Carbon $due, array $v): array
    {
        $v += ['carried' => 0, 'paid' => 0, 'fee_paid' => 0, 'forgiven' => 0, 'left' => 0, 'late_fee' => 0, 'days_late' => 0, 'savings' => 0];

        return [
            'date'      => $due->format(get_date_format()),
            'amount'    => round($v['amount'], 2),
            'carried'   => round($v['carried'], 2),
            'paid'      => round($v['paid'], 2),
            'fee_paid'  => round($v['fee_paid'], 2),
            'forgiven'  => round($v['forgiven'], 2),
            'left'      => round($v['left'], 2),
            'late_fee'  => round($v['late_fee'], 2),
            'state'     => $v['state'],
            'days_late' => (int) $v['days_late'],
            'savings'   => round(min($v['savings'], $v['left']), 2),
        ];
    }

    /** The schedule as an A4 PDF. */
    public static function pdf(array $data): string
    {
        $html = view('backend.loan.schedule_print', $data + ['forPdf' => true, 'actions' => []])->render();

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->loadHtml($html);
        $dompdf->render();

        return $dompdf->output();
    }

    /** A file name like Laven-Schedule-JOHN-DOE-LN1023-16-12-2026.pdf */
    public static function filename(Loan $loan): string
    {
        $name = preg_replace('/[^A-Za-z0-9]+/', '-', trim((string) optional($loan->borrower)->name)) ?: 'Client';
        $id   = preg_replace('/[^A-Za-z0-9]+/', '-', (string) ($loan->loan_id ?: $loan->id));

        return 'Laven-Schedule-' . trim($name, '-') . '-' . trim($id, '-') . '-' . date('d-m-Y') . '.pdf';
    }
}
