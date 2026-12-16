@php
    // A loan's payment schedule for the client, in black and white only.
    // forPdf: the dompdf download (no buttons/script). actions: [label => url]
    // extra buttons on screen (e.g. Back). pdfUrl: where Download/Share get the PDF.
    $forPdf  = $forPdf ?? false;
    $actions = $actions ?? [];
    // Some numbers are saved with the country code already on them.
    $code    = ltrim((string) optional($member)->country_code, '+');
    $mobile  = trim((string) optional($member)->mobile);
    $phone   = $mobile === '' || str_starts_with($mobile, '+') || ($code !== '' && str_starts_with($mobile, $code)) || $code === ''
        ? $mobile : '+' . $code . ' ' . ltrim($mobile, '0');
    $count   = count($rows);
    $running = in_array((int) $loan->status, [1, \App\Models\Loan::WRITTEN_OFF]);
    $money   = fn ($v) => decimalPlace($v, $cur);
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ _lang('Payment Schedule') }} - {{ optional($member)->name }}</title>
    <style>
        @page { size: A4; margin: 12mm 12mm; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 0; background: #fff; color: #000; font-family: DejaVu Sans, Arial, Helvetica, sans-serif; font-size: 12px; line-height: 1.4; }
        .page { max-width: 820px; margin: 0 auto; padding: 16px; }
        table { width: 100%; border-collapse: collapse; }
        .head { border-bottom: 3px solid #000; padding-bottom: 8px; margin-bottom: 12px; }
        .head td { vertical-align: top; }
        .company { font-size: 20px; font-weight: bold; }
        .title { font-size: 18px; font-weight: bold; text-align: right; letter-spacing: 1px; }
        .right { text-align: right; }
        .info td { padding: 2px 0; vertical-align: top; width: 50%; }
        .info .k { display: inline-block; width: 92px; }
        .summary { margin-top: 12px; }
        .summary td { border: 1.5px solid #000; padding: 6px 8px; width: 25%; vertical-align: top; }
        .summary .k { display: block; font-size: 11px; }
        .summary .v { display: block; font-size: 15px; font-weight: bold; }
        .notice { margin-top: 10px; border: 2px solid #000; padding: 7px 9px; font-weight: bold; }
        .notice.soft { border-width: 1px; font-weight: normal; }
        .sched-wrap { margin-top: 12px; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .sched { font-size: 12px; }
        .sched th { text-align: left; font-size: 11px; padding: 6px; border-top: 2px solid #000; border-bottom: 2px solid #000; }
        .sched td { padding: 6px; border-bottom: 1px solid #000; vertical-align: top; }
        .sched .r { text-align: right; white-space: nowrap; }
        .sched .c { text-align: center; }
        .sched .nowrap { white-space: nowrap; }
        .sched tr.overdue td { font-weight: bold; }
        .sched tr.paid td.st { font-weight: bold; }
        .sched tfoot td { font-weight: bold; border-top: 2px solid #000; border-bottom: 2px solid #000; }
        .small { font-size: 10px; font-weight: normal; }
        .tag { display: inline-block; border: 1.5px solid #000; padding: 0 5px; font-size: 10px; font-weight: bold; letter-spacing: .5px; }
        .tag.solid { background: #000; color: #fff; }
        .box { margin-top: 12px; border: 2px solid #000; padding: 8px 10px; page-break-inside: avoid; }
        .box td { padding: 3px 0; }
        .box .big { font-size: 15px; font-weight: bold; }
        .box .line td { border-top: 1px solid #000; }
        .notes { margin-top: 12px; page-break-inside: avoid; }
        .notes h3 { font-size: 12px; margin: 0 0 4px; text-transform: uppercase; letter-spacing: .5px; }
        .notes ol { margin: 0; padding-left: 18px; }
        .notes li { margin-bottom: 2px; }
        .sign { margin-top: 30px; page-break-inside: avoid; }
        .sign td { width: 50%; padding-right: 24px; vertical-align: bottom; }
        .sign .ln { border-bottom: 1px solid #000; height: 28px; }
        .bar { text-align: center; margin: 0 0 14px; }
        .btn { display: inline-block; margin: 3px; padding: 8px 14px; border-radius: 4px; border: 1.5px solid #000; background: #000; color: #fff; text-decoration: none; font-size: 13px; cursor: pointer; font-family: inherit; }
        .btn.alt { background: #fff; color: #000; }
        #share-msg { font-size: 12px; margin-top: 4px; }
        @media (max-width: 600px) {
            .page { padding: 10px; }
            .info td, .summary td { display: block; width: 100%; }
            .summary td + td { border-top: none; }
            .sched { font-size: 11px; }
            .sched th, .sched td { padding: 4px; }
        }
        @media print {
            .bar { display: none; }
            .page { padding: 0; max-width: none; }
            .sched thead { display: table-header-group; }
            .sched tr { page-break-inside: avoid; }
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
        .sched th { white-space: nowrap; }
        @if($forPdf)
        /* dompdf: the page margins already frame it, and DejaVu runs wide; keep a usual loan on one sheet. */
        .page { padding: 0; max-width: none; }
        body { font-size: 11px; line-height: 1.3; }
        .head { padding-bottom: 6px; margin-bottom: 8px; }
        .summary { margin-top: 8px; }
        .summary td { padding: 4px 7px; }
        .summary .v { font-size: 13px; }
        .sched { font-size: 11px; }
        .sched th, .sched td { padding: 4px 5px; }
        .box, .notes { margin-top: 9px; }
        .box { padding: 6px 9px; }
        .box td { padding: 2px 0; }
        .box .big { font-size: 13px; }
        @page { margin: 9mm 11mm; }
        .sign { margin-top: 14px; }
        .sign .ln { height: 22px; }
        @endif
    </style>
</head>
<body>
<div class="page">
    @unless($forPdf)
    <div class="bar">
        <button type="button" class="btn" onclick="window.print()">{{ _lang('Print') }}</button>
        <a class="btn" href="{{ $pdfUrl }}">{{ _lang('Download PDF') }}</a>
        <button type="button" class="btn" id="share-btn">{{ _lang('Share') }}</button>
        @foreach($actions as $label => $url)
        <a class="btn alt" href="{{ $url }}">{{ $label }}</a>
        @endforeach
        <div id="share-msg"></div>
    </div>
    @endunless

    <table class="head">
        <tr>
            <td>
                <div class="company">Laven Solutions</div>
                <div>Arua, Uganda &middot; Tel: 0774912351 / 0703190460</div>
                <div>lavensolutions.co.ug</div>
            </td>
            <td>
                <div class="title">{{ _lang('PAYMENT SCHEDULE') }}</div>
                <div class="right">{{ _lang('Printed on') }}: {{ $printed }}</div>
            </td>
        </tr>
    </table>

    <table class="info">
        <tr>
            <td><span class="k">{{ _lang('Client') }}</span> <strong>{{ optional($member)->name }}</strong></td>
            <td><span class="k">{{ _lang('Loan No') }}</span> <strong>{{ $loan->loan_id ?: '#' . $loan->id }}</strong></td>
        </tr>
        <tr>
            <td><span class="k">{{ _lang('Member No') }}</span> {{ optional($member)->member_no ?: '-' }}</td>
            <td><span class="k">{{ _lang('Loan type') }}</span> {{ optional($loan->loan_product)->name ?: '-' }}</td>
        </tr>
        <tr>
            <td>@if($phone)<span class="k">{{ _lang('Phone') }}</span> {{ $phone }}@endif</td>
            <td><span class="k">{{ _lang('Date given') }}</span> {{ $loan->release_date ?: ($proposed ? _lang('Not yet given') : '-') }}</td>
        </tr>
    </table>

    <table class="summary">
        <tr>
            <td><span class="k">{{ _lang('Amount borrowed') }}</span><span class="v">{{ $money($borrowed) }}</span></td>
            <td><span class="k">{{ _lang('Interest') }}</span><span class="v">{{ $money($interest) }}</span></td>
            <td><span class="k">{{ _lang('Total to pay back') }}</span><span class="v">{{ $money($payable) }}</span></td>
            <td><span class="k">{{ _lang('Payments') }}</span><span class="v">{{ $count }} &times; {{ $frequency }}</span></td>
        </tr>
    </table>

    @if($proposed)
    <div class="notice">{{ _lang('PROPOSED SCHEDULE: this loan is not yet approved. The dates and amounts are final only when the loan is given.') }}</div>
    @elseif((int) $loan->status === 2)
    <div class="notice">{{ _lang('This loan is fully paid. Thank you.') }}</div>
    @elseif((int) $loan->status === \App\Models\Loan::WRITTEN_OFF)
    <div class="notice">{{ _lang('This loan was written off. The amounts below are still owed.') }}</div>
    @endif
    @if($rescheduled_on && ! $proposed)
    <div class="notice soft">{{ _lang('This loan was rescheduled on') }} {{ $rescheduled_on }}. {{ _lang('The payments below follow the new plan.') }}
        @if($carried > 0){{ _lang('Late fees of') }} {{ $money($carried) }} {{ _lang('from before the reschedule are shared across the new payments.') }}@endif</div>
    @endif

    <div class="sched-wrap">
    <table class="sched">
        <thead>
            <tr>
                <th class="c">{{ _lang('No.') }}</th>
                <th>{{ _lang('Pay on or before') }}</th>
                <th class="r"{!! $proposed ? ' style="width:40%"' : '' !!}>{{ _lang('Amount to pay') }}</th>
                @unless($proposed)
                <th class="r">{{ _lang('Amount paid') }}</th>
                <th class="r">{{ _lang('Still to pay') }}</th>
                <th>{{ _lang('Status') }}</th>
                @endunless
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
            <tr class="{{ $row['state'] }}">
                <td class="c">{{ $row['no'] }}</td>
                <td class="nowrap">{{ $row['date'] }}</td>
                <td class="r">{{ $money($row['amount']) }}
                    @if($row['carried'] > 0)<br><span class="small">{{ _lang('incl. earlier late fee') }} {{ $money($row['carried']) }}</span>@endif
                </td>
                @unless($proposed)
                <td class="r">{{ $row['paid'] > 0 ? $money($row['paid']) : '-' }}
                    @if($row['fee_paid'] > 0)<br><span class="small">{{ _lang('incl. late fee') }} {{ $money($row['fee_paid']) }}</span>@endif
                    @if($row['forgiven'] > 0)<br><span class="small">{{ _lang('Forgiven') }}: {{ $money($row['forgiven']) }}</span>@endif
                </td>
                <td class="r">{{ $row['left'] > 0 ? $money($row['left']) : '-' }}
                    @if($row['late_fee'] > 0)<br><span class="small">{{ _lang('incl. late fee') }} {{ $money($row['late_fee']) }}</span>@endif
                </td>
                <td class="st">
                    @switch($row['state'])
                        @case('paid')
                            {{ _lang('PAID') }}
                            @if($row['days_late'] > 0)<br><span class="small">{{ $row['days_late'] }} {{ $row['days_late'] == 1 ? _lang('day late') : _lang('days late') }}</span>@endif
                            @break
                        @case('overdue')
                            <span class="tag solid">{{ _lang('OVERDUE') }}</span>
                            <br><span class="small">{{ $row['days_late'] }} {{ $row['days_late'] == 1 ? _lang('day late') : _lang('days late') }}</span>
                            @break
                        @case('today')
                            <span class="tag">{{ _lang('DUE TODAY') }}</span>
                            @break
                        @case('part')
                            {{ _lang('Part paid') }}
                            @break
                        @default
                            {{ $proposed ? '' : _lang('Not yet due') }}
                    @endswitch
                    @if($row['savings'] > 0)<br><span class="small">{{ _lang('30% savings pay') }} {{ $money($row['savings']) }}</span>@endif
                </td>
                @endunless
            </tr>
            @empty
            <tr><td colspan="{{ $proposed ? 3 : 6 }}">{{ _lang('No payments are scheduled for this loan.') }}</td></tr>
            @endforelse
        </tbody>
        @if($count)
        <tfoot>
            <tr>
                <td></td>
                <td>{{ _lang('Total') }}</td>
                <td class="r">{{ $money($totals['amount']) }}</td>
                @unless($proposed)
                <td class="r">{{ $money($totals['paid']) }}</td>
                <td class="r">{{ $money($totals['left']) }}</td>
                <td></td>
                @endunless
            </tr>
        </tfoot>
        @endif
    </table>
    </div>

    @if($running)
    <div class="box">
        <table>
            @if($overdue['total'] > 0)
            <tr><td><strong>{{ _lang('Overdue now') }}</strong>
                &middot; {{ $overdue['count'] }} {{ $overdue['count'] == 1 ? _lang('payment missed') : _lang('payments missed') }}
                <span class="small">({{ _lang('please pay this first') }})</span></td>
                <td class="right big">{{ $money($overdue['total']) }}</td></tr>
            @else
            <tr><td><strong>{{ _lang('Nothing overdue. Thank you for paying on time.') }}</strong></td><td></td></tr>
            @endif
            @if($next)
            <tr><td>{{ _lang('Next payment') }}: <strong>{{ $next['date'] }}</strong>
                @if($next['savings'] > 0)<span class="small">({{ _lang('30% savings pay') }} {{ $money($next['savings']) }})</span>@endif</td>
                <td class="right"><strong>{{ $money(max(0, $next['left'] - $next['savings'])) }}</strong></td></tr>
            @endif
            <tr class="line"><td class="big">{{ _lang('Total still to pay') }}
                @if($late_fees > 0)<span class="small">({{ _lang('includes late fees') }} {{ $money($late_fees) }})</span>@endif</td>
                <td class="right big">{{ $money($totals['left']) }}</td></tr>
            @if($savings > 0)
            <tr><td>{{ _lang('Less 30% savings (pay the last payments)') }}</td><td class="right">- {{ $money($savings) }}</td></tr>
            <tr class="line"><td class="big">{{ _lang('You pay') }}</td><td class="right big">{{ $money(max(0, $totals['left'] - $savings)) }}</td></tr>
            @endif
        </table>
    </div>
    @endif

    <div class="notes">
        <h3>{{ _lang('Please note') }}</h3>
        <ol>
            <li>{{ _lang('Pay the "Amount to pay" on or before each date in the schedule.') }}</li>
            <li>{{ _lang('If a payment is late, a late fee is added for every day it is late. Paying on time keeps your loan cheaper and helps you get your next loan.') }}</li>
            @if($savings > 0 || ($proposed && \App\Services\LoanReserveService::required($loan)))
            <li>{{ _lang('Your 30% savings pay the last payments of the loan, once everything else is paid. They do not pay late payments.') }}</li>
            @endif
            @unless($proposed)
            <li>{{ _lang('"Still to pay" is what is left on each payment on the day this was printed, late fees included.') }}</li>
            @endunless
            <li>{{ _lang('Always ask for a receipt when you pay, and keep this schedule. Amounts are in') }} {{ $cur }}.</li>
            <li>{{ _lang('Questions? Call us on 0774912351 or 0703190460.') }}</li>
        </ol>
    </div>

    <table class="sign">
        <tr>
            <td><div class="ln"></div>{{ _lang('Client signature') }}</td>
            <td><div class="ln"></div>{{ _lang('For Laven Solutions') }}</td>
        </tr>
    </table>

</div>

@unless($forPdf)
<script>
(function () {
    var btn = document.getElementById('share-btn');
    var msg = document.getElementById('share-msg');
    var pdfUrl = @json($pdfUrl);
    var fileName = @json(\App\Services\LoanScheduleService::filename($loan));
    var title = @json(_lang('Payment Schedule') . ' - ' . optional($member)->name);

    btn.addEventListener('click', function () {
        msg.textContent = @json(_lang('Preparing PDF...'));
        fetch(pdfUrl, { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.blob(); })
            .then(function (blob) {
                var file = new File([blob], fileName, { type: 'application/pdf' });
                if (navigator.canShare && navigator.canShare({ files: [file] })) {
                    msg.textContent = '';
                    return navigator.share({ files: [file], title: title }).catch(function () {});
                }
                // No file sharing here (most computers): save the PDF to attach by hand.
                var a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = fileName;
                document.body.appendChild(a);
                a.click();
                a.remove();
                msg.textContent = @json(_lang('This browser cannot share files directly. The PDF has been downloaded; attach it in WhatsApp, email or SMS.'));
            })
            .catch(function () { msg.textContent = @json(_lang('Could not prepare the PDF. Please try again.')); });
    });
})();
</script>
@endunless
</body>
</html>
