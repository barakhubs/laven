<?php
namespace App\Http\Controllers;

use App\Models\CustomField;
use App\Models\Guarantor;
use App\Models\Loan;
use App\Models\LoanCollateral;
use App\Models\LoanPayment;
use App\Models\LoanProduct;
use App\Models\LoanRepayment;
use App\Models\SavingsAccount;
use App\Models\Transaction;
use App\Notifications\ApprovedLoanRequest;
use App\Notifications\RejectLoanRequest;
use App\Utilities\LoanCalculator as Calculator;
use Carbon\Carbon;
use DataTables;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class LoanController extends Controller {

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct() {
        date_default_timezone_set(get_option('timezone', 'Asia/Dhaka'));
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request, $status = '') {
        if ($status == 'pending') {
            $status = 0;
        } else if ($status == 'active') {
            $status = 1;
        } else if ($status == 'written_off') {
            $status = Loan::WRITTEN_OFF;
        }
        return view('backend.loan.list', compact('status'));
    }

    public function get_table_data(Request $request) {
        $loans = Loan::select('loans.*')
            ->with(['borrower', 'borrower.lastCall.created_by', 'borrower.lastLockingCall'])
            ->with('currency')
            ->with('loan_product')
            ->orderBy("loans.id", "desc");

        return Datatables::eloquent($loans)
            ->filter(function ($query) use ($request) {
                if ($request->has('status')) {
                    $query->where('status', $request->status);
                }
            }, true)
            ->editColumn('loan_id', function ($loan) {
                return loan_link($loan, null, 'font-weight-bold');
            })
            ->editColumn('borrower.first_name', function ($loan) {
                return member_link($loan->borrower);
            })
            ->editColumn('borrower.member_no', function ($loan) {
                return member_link($loan->borrower, $loan->borrower->member_no);
            })
            ->addColumn('duration', function ($loan) {
    if (! $loan->loan_product) {
        return '';
    }

    $term = (int) $loan->loan_product->term;
    preg_match('/\+(\d+)\s*(\w+)/', $loan->loan_product->term_period, $matches);

    if (empty($matches)) {
        return $term;
    }

    $interval    = (int) $matches[1];
    $unit        = $matches[2];
    $totalUnits  = $term * $interval;
    $unitLabel   = $totalUnits == 1 ? rtrim($unit, 's') : rtrim($unit, 's') . 's';

    return $totalUnits . ' ' . ucfirst($unitLabel);
})
            ->editColumn('applied_amount', function ($loan) {
                return decimalPlace($loan->applied_amount, currency($loan->currency->name));
            })
            ->editColumn('status', function ($loan) {
                [$text, $color] = Loan::statusLabel($loan->status);
                return show_status($text, $color);
            })
            ->filterColumn('borrower.first_name', function ($query, $keyword) {
                $query->whereHas('borrower', fn ($query) => $query->withoutGlobalScope('status')->search($keyword));
            }, true)
            ->addColumn('action', function ($loan) {
                return '<div class="text-center">'
                . '<a href="' . route('loans.show', $loan['id']) . '" class="btn btn-primary btn-xs"><i class="ti-eye"></i> ' . _lang('View') . '</a>&nbsp;'
                . '<a href="' . route('loans.edit', $loan['id']) . '" class="btn btn-warning btn-xs"><i class="ti-pencil-alt"></i> ' . _lang('Edit') . '</a>&nbsp;'
                . (auth()->user()->isSuperAdmin()
                    ? '<form action="' . route('loans.destroy', $loan['id']) . '" class="d-inline" method="post">'
                    . csrf_field()
                    . '<input name="_method" type="hidden" value="DELETE">'
                    . '<button class="btn btn-danger btn-xs btn-remove" type="submit"><i class="ti-trash"></i> ' . _lang('Delete') . '</button>'
                    . '</form>'
                    : '')
                . '</div>';
            })
            ->setRowId(function ($loan) {
                return "row_" . $loan->id;
            })
            ->addColumn('last_call', function ($loan) {
                return view('backend.loan_call.partials.cell', [
                    'status'   => \App\Models\LoanCall::statusOf($loan->borrower),
                    'memberId' => $loan->borrower_id,
                    'loanId'   => $loan->status == 1 ? $loan->id : null,
                    'name'     => $loan->borrower->name,
                ])->render();
            })
            ->rawColumns(['loan_id', 'borrower.first_name', 'borrower.member_no', 'status', 'action', 'last_call'])
            ->make(true);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create(Request $request) {
        $alert_col    = "col-lg-8 offset-lg-2";
        $customFields = CustomField::where('table', 'loans')
            ->where('status', 1)
            ->orderBy("id", "asc")
            ->get();
        $isSuperAdmin = auth()->user()->isSuperAdmin();
        if (! $request->ajax()) {
            return view('backend.loan.create', compact('alert_col', 'customFields', 'isSuperAdmin'));
        } else {
            return view('backend.loan.modal.create', compact('alert_col', 'customFields', 'isSuperAdmin'));
        }
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request) {
        @ini_set('max_execution_time', 0);
        @set_time_limit(0);

        // Only allow loan products that belong to the current request's
        // domain (main vs emergency). The create-form dropdown already
        // filters this, but that's UI-only — this is the actual
        // enforcement point so a crafted/replayed POST (or a stale tab
        // open on the other domain) can't create a loan against a
        // product that shouldn't be reachable on this domain.
        $loanProduct = LoanProduct::forCurrentLoanDomain()->find($request->loan_product_id);

        if (! $loanProduct) {
            $msg = _lang('Invalid loan product selected.');
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => [$msg]]);
            }
            return redirect()->route('loans.create')->with('error', $msg)->withInput();
        }

        $min_amount = $loanProduct->minimum_amount;
        $max_amount = $loanProduct->maximum_amount;

        $validationRules = [
            'loan_id'                => 'required|unique:loans',
            'loan_product_id'        => 'required',
            'borrower_id'            => 'required',
            'currency_id'            => 'required',
            'first_payment_date'     => 'required',
            'release_date'           => 'required',
            'applied_amount'         => "required|numeric|min:$min_amount|max:$max_amount",
            'late_payment_penalties' => 'required|numeric',
            'debit_account_id'       => 'required',
            'attachment'             => 'nullable|mimes:jpeg,JPEG,png,PNG,jpg,doc,pdf,docx,zip|max:8192', //8MB = 8192KB
        ];

        $validationMessages = [];

        // Custom field validation
        $customFields = CustomField::where('table', 'loans')
            ->orderBy("id", "desc")
            ->get();
        $customValidation = generate_custom_field_validation($customFields);

        $validationRules    = array_merge($validationRules, $customValidation['rules']);
        $validationMessages = array_merge($validationMessages, $customValidation['messages']);

        $validator = Validator::make($request->all(), $validationRules, $validationMessages);

        if ($validator->fails()) {
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => $validator->errors()->all()]);
            } else {
                return redirect()->route('loans.create')
                    ->withErrors($validator)
                    ->withInput();
            }
        }

        // Block loan if member has no NIN
        $borrower = \App\Models\Member::withoutGlobalScopes()->find($request->borrower_id);
        if (! $borrower || empty($borrower->nin)) {
            $msg = _lang('This member does not have a NIN on record. Please update their profile before creating a loan.');
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => [$msg]]);
            }
            return back()->with('error', $msg)->withInput();
        }

        // Block loan if member has no documents — superadmin may override
        $isDocOverride = auth()->user()->isSuperAdmin() && $request->boolean('doc_override');
        if (! $isDocOverride && $borrower->documents()->count() === 0) {
            $msg = _lang('This member has no documents on file. Please upload at least one document before creating a loan.');
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => [$msg]]);
            }
            return back()->with('error', $msg)->withInput();
        }
        if ($isDocOverride) {
            \Log::warning('Loan document-check override used', [
                'by'      => auth()->user()->name,
                'member'  => $borrower->id,
                'reason'  => $request->input('doc_override_reason') ?? 'No reason given',
            ]);
        }

        // Block if borrower already has an active (pending or approved) loan
        $hasActiveLoan = \App\Models\Loan::where('borrower_id', $request->borrower_id)
            ->whereIn('status', [0, 1])
            ->exists();

        if ($hasActiveLoan) {
            $msg = _lang('This member already has an active or pending loan. A new loan cannot be created until the existing one is cleared.');
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => [$msg]]);
            }
            return back()->with('error', $msg)->withInput();
        }

        //Check Debit account is valid account
        $account = SavingsAccount::where('id', $request->debit_account_id)
            ->where('member_id', $request->borrower_id)
            ->first();

        if (! $account) {
            return back()->with('error', _lang('Invalid account'));
        }

        $attachment = "";
        if ($request->hasfile('attachment')) {
            $file       = $request->file('attachment');
            $attachment = safe_upload_name($file);
            $file->move(public_path() . "/uploads/media/", $attachment);
        }

        DB::beginTransaction();

        // Store custom field data
        $customFieldsData = store_custom_field_data($customFields);

        $loan                         = new Loan();
        $loan->loan_id                = $loanProduct->loan_id_prefix . $loanProduct->starting_loan_id;
        $loan->loan_product_id        = $request->input('loan_product_id');
        $loan->borrower_id            = $request->input('borrower_id');
        $loan->currency_id            = $request->input('currency_id');
        $loan->first_payment_date     = $request->input('first_payment_date');
        $loan->release_date           = $request->input('release_date');
        $loan->applied_amount         = $request->input('applied_amount');
        $loan->late_payment_penalties = $request->input('late_payment_penalties');
        $loan->attachment             = $attachment;
        $loan->description            = $request->input('description');
        $loan->remarks                = $request->input('remarks');
        $loan->created_user_id        = Auth::id();
        $loan->branch_id              = auth()->user()->branch_id;
        $loan->custom_fields          = json_encode($customFieldsData);
        $loan->debit_account_id       = $request->debit_account_id;

        $loan->save();

        // Create Loan Repayments
        $calculator = new Calculator(
            $loan->applied_amount,
            $loan->first_payment_date,
            $loan->loan_product->interest_rate,
            $loan->loan_product->term,
            $loan->loan_product->term_period,
            $loan->late_payment_penalties
        );

        if ($loan->loan_product->interest_type == 'flat_rate') {
            $repayments = $calculator->get_flat_rate();
        } else if ($loan->loan_product->interest_type == 'fixed_rate') {
            $repayments = $calculator->get_fixed_rate();
        } else if ($loan->loan_product->interest_type == 'mortgage') {
            $repayments = $calculator->get_mortgage();
        } else if ($loan->loan_product->interest_type == 'one_time') {
            $repayments = $calculator->get_one_time();
        } else if ($loan->loan_product->interest_type == 'reducing_amount') {
            $repayments = $calculator->get_reducing_amount();
        } else if ($loan->loan_product->interest_type == 'interest_only') {
            $repayments = $calculator->get_interest_only();
        }

        $loan->total_payable = $calculator->payable_amount;
        $loan->save();

        // Loan application fee is no longer collected as cash from clients
        // (policy change) — the principal above is unaffected either way.

        //Increment Loan ID
        if ($loanProduct->starting_loan_id != null) {
            $loanProduct->increment('starting_loan_id');
        }

        DB::commit();

        if (! $request->ajax()) {
            return redirect()->route('loans.show', $loan->id)->with('success', _lang('New Loan added successfully'));
        } else {
            return response()->json(['result' => 'success', 'action' => 'store', 'message' => _lang('New Loan added successfully'), 'data' => $loan, 'table' => '#loans_table']);
        }

    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(Request $request, $id) {
        $loan            = Loan::find($id);
        $loancollaterals = LoanCollateral::where('loan_id', $loan->id)
            ->orderBy("id", "desc")
            ->get();
        $customFields = CustomField::where('table', 'loans')
            ->where('status', 1)
            ->orderBy("id", "asc")
            ->get();

        $repayments = LoanRepayment::where('loan_id', $loan->id)->orderBy('id', 'asc')->get();
        $paidInto   = LoanRepayment::paymentsFor($repayments->pluck('id'));
        // Installments are only saved on approval; until then show what approval will create.
        $projected  = $loan->status == 0 && $repayments->isEmpty() && $loan->loan_product ? $loan->calculateSchedule() : null;

        $guarantors = Guarantor::where('loan_id', $loan->id)->get();

        $payments = LoanPayment::where('loan_id', $loan->id)->orderBy('id', 'desc')->get();

        // 30% reserve: how much of each open installment it will cover
        // (from the last one backwards) and whether it can be used yet.
        $reserve         = \App\Services\LoanReserveService::status($loan, date('Y-m-d'));
        $reserveCoverage = $loan->status == 1
            ? \App\Services\LoanReserveService::coverage($loan, \App\Services\LoanRepaymentService::arrears($loan, date('Y-m-d'))['installments'])
            : [];

        $graces   = \App\Models\LoanPenaltyPause::where('loan_id', $loan->id)
            ->where('type', \App\Models\LoanPenaltyPause::GRACE)
            ->with(['repayments', 'created_by', 'ended_by_user'])
            ->orderByDesc('starts_on')->orderByDesc('id')
            ->get();
        $canGrace = $loan->status == 1 && auth()->user()->isSuperAdmin();

        $reschedules = \App\Models\LoanReschedule::with('created_by')->where('loan_id', $loan->id)->orderByDesc('id')->get();
        $writeOffs   = \App\Models\LoanWriteOff::with(['created_by', 'reversed_by_user'])->where('loan_id', $loan->id)->orderByDesc('id')->get();

        // "Verify figures" on the Repayments tab. A fault in the checker must
        // never stop the loan page from opening.
        $verification = null;
        if ($repayments->isNotEmpty() || $payments->isNotEmpty()) {
            try {
                $verification = \App\Services\LoanVerificationService::verify($loan, date('Y-m-d'));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // Every call to this client (this loan's and any others).
        $calls = \App\Models\LoanCall::with(['created_by', 'loan.currency'])->where('member_id', $loan->borrower_id)->orderByDesc('id')->get();

        return view('backend.loan.view', compact('loan', 'loancollaterals', 'repayments', 'payments', 'guarantors', 'customFields', 'reserve', 'reserveCoverage', 'graces', 'canGrace', 'paidInto', 'projected', 'verification', 'calls', 'reschedules', 'writeOffs'));

    }

    /**
     * Move the loan's unpaid installments to a new repayment day: pick the
     * next installment's new due date, the rest follow at the product's term
     * period. GET shows the form (and a preview once a date is chosen); POST
     * applies it.
     */
    /**
     * A client's loan statement: every payment and where it went, in plain
     * words, to print, download as PDF or share. ?loan_id= limits it to one loan.
     */
    public function statement(Request $request, $id) {
        [$member, $loans] = $this->statementLoans($request, $id);
        $query = array_filter(['loan_id' => $request->query('loan_id')]);

        return view('backend.loan.statement', \App\Services\LoanStatementService::data($member, $loans) + [
            'pdfUrl'  => route('loans.statement_pdf', [$member->id] + $query),
            'actions' => [_lang('Back') => $request->filled('loan_id') ? route('loans.show', $request->loan_id) : route('members.show', $member->id)],
        ]);
    }

    public function statement_pdf(Request $request, $id) {
        [$member, $loans] = $this->statementLoans($request, $id);
        $pdf = \App\Services\LoanStatementService::pdf(\App\Services\LoanStatementService::data($member, $loans));

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . \App\Services\LoanStatementService::filename($member) . '"',
        ]);
    }

    /**
     * One loan's payment schedule for the client, in black and white, to
     * print, download as PDF or share. Pending loans show the proposed one.
     */
    public function schedule_print(Request $request, $id) {
        $loan = $this->scheduleLoan($id);

        return view('backend.loan.schedule_print', \App\Services\LoanScheduleService::data($loan) + [
            'pdfUrl'  => route('loans.schedule_pdf', $loan->id),
            'actions' => [_lang('Back') => route('loans.show', $loan->id)],
        ]);
    }

    public function schedule_pdf(Request $request, $id) {
        $loan = $this->scheduleLoan($id);
        $pdf  = \App\Services\LoanScheduleService::pdf(\App\Services\LoanScheduleService::data($loan));

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . \App\Services\LoanScheduleService::filename($loan) . '"',
        ]);
    }

    /** Same access as the statement; the loan's branch scope still applies. Cancelled loans have no schedule. */
    private function scheduleLoan($id): Loan {
        $user = auth()->user();
        if ($user->user_type == 'customer' || (! $user->isAdmin() && ! has_permission('loans.show') && ! has_permission('members.show'))) {
            abort(403, _lang('Permission denied !'));
        }

        $loan = Loan::with(['borrower', 'currency', 'loan_product'])->findOrFail($id);
        abort_unless(in_array((int) $loan->status, [0, 1, 2, Loan::WRITTEN_OFF]), 404);

        return $loan;
    }

    /** The member and the loans their statement covers; staff need to be able to view loans or members. */
    private function statementLoans(Request $request, $id): array {
        $user = auth()->user();
        if ($user->user_type == 'customer' || (! $user->isAdmin() && ! has_permission('loans.show') && ! has_permission('members.show'))) {
            abort(403, _lang('Permission denied !'));
        }

        $member = \App\Models\Member::withoutGlobalScopes(['status'])->findOrFail($id);
        $loans  = $member->loans()->with(['loan_product', 'currency'])
            ->when($request->filled('loan_id'), fn ($q) => $q->where('loans.id', $request->loan_id))
            ->get();

        return [$member, $loans];
    }

    public function change_repayment_day(Request $request, $id) {
        if (! auth()->user()->isSuperAdmin()) {
            abort(403, 'Only Super Admins can change repayment dates.');
        }

        $loan = Loan::findOrFail($id);
        if ($loan->status != 1) {
            return redirect()->route('loans.show', $loan->id)->with('error', _lang('Only active loans can have their repayment day changed.'));
        }

        if ($request->isMethod('get')) {
            $firstDate = $request->query('first_date');
            $plan      = [];
            $error     = null;
            if ($firstDate) {
                $lastPaid = LoanRepayment::where('loan_id', $loan->id)->where('status', 1)->max('repayment_date');
                if ($lastPaid && \Carbon\Carbon::parse($firstDate)->lte(\Carbon\Carbon::parse($lastPaid))) {
                    $error = _lang('The new date must be after the last paid installment') . ' (' . $lastPaid . ').';
                } else {
                    $plan = \App\Services\LoanRepaymentService::repaymentDayPlan($loan, $firstDate, date('Y-m-d'));
                }
            }
            $nextDue   = $loan->next_payment->exists ? $loan->next_payment->getRawOriginal('repayment_date') : null;
            $alert_col = 'col-lg-8 offset-lg-2';

            return view('backend.loan.change_repayment_day', compact('loan', 'firstDate', 'plan', 'error', 'nextDue', 'alert_col'));
        }

        $request->validate(['first_date' => 'required|date']);

        DB::beginTransaction();
        $loan = Loan::lockForUpdate()->findOrFail($id);

        try {
            $lines = \App\Services\LoanRepaymentService::changeRepaymentDay($loan, $request->first_date);
        } catch (\InvalidArgumentException $e) {
            DB::rollBack();
            return back()->with('error', $e->getMessage());
        }

        \App\Models\AuditLog::log('updated', 'Loan', $loan->id, $loan->loan_id . ' (' . $loan->borrower->name . ')',
            collect($lines)->mapWithKeys(fn ($l) => ['installment ' . $l['id'] => $l['old']])->all(),
            collect($lines)->mapWithKeys(fn ($l) => ['installment ' . $l['id'] => $l['new']])->all(),
            'Changed repayment day: next installment now due ' . $lines[0]['new']);

        DB::commit();

        \App\Utilities\CreditScoreCalculator::recalculate($loan);

        return redirect()->route('loans.show', $loan->id)->with('success', _lang('Repayment dates updated. Next installment due') . ' ' . $lines[0]['new']);
    }

    /**
     * Reschedule a loan: spread what the client still owes over a new set of
     * installments (LoanRescheduleService). GET shows the form and, once
     * filled in, the new plan next to the old one; POST saves it.
     */
    public function reschedule(Request $request, $id) {
        if (! auth()->user()->isSuperAdmin()) {
            abort(403, 'Only Super Admins can reschedule loans.');
        }

        $loan = Loan::findOrFail($id);
        if ($loan->status != 1) {
            return redirect()->route('loans.show', $loan->id)->with('error', _lang('Only active loans can be rescheduled.'));
        }

        if ($request->isMethod('get')) {
            $input = [
                'first_date'     => $request->query('first_date'),
                'installments'   => $request->query('installments'),
                'amount'         => $request->query('amount'),
                'reason'         => $request->query('reason'),
                'notify_client'  => $request->query('notify_client', $request->has('first_date') ? 0 : 1),
            ];
            $plan  = null;
            $error = null;
            if ($input['first_date'] && $input['installments'] && is_numeric($input['amount'])) {
                try {
                    $plan = \App\Services\LoanRescheduleService::preview($loan, $input['first_date'], (int) $input['installments'], (float) $input['amount']);
                } catch (\InvalidArgumentException $e) {
                    $error = $e->getMessage();
                }
            }
            $arrears     = \App\Services\LoanRepaymentService::arrears($loan, date('Y-m-d'));
            $reschedules = \App\Models\LoanReschedule::where('loan_id', $loan->id)->count();
            $alert_col   = 'col-lg-10 offset-lg-1';

            return view('backend.loan.reschedule', compact('loan', 'input', 'plan', 'error', 'arrears', 'reschedules', 'alert_col'));
        }

        $request->validate([
            'first_date'     => 'required|date',
            'installments'   => 'required|integer|min:1|max:120',
            'amount'         => 'required|numeric|gt:0',
            'reason'         => 'required|string|max:1000',
        ]);

        DB::beginTransaction();
        $loan = Loan::lockForUpdate()->findOrFail($id);

        try {
            $reschedule = \App\Services\LoanRescheduleService::apply($loan, $request->first_date, (int) $request->installments, (float) $request->amount, $request->reason);
        } catch (\InvalidArgumentException $e) {
            DB::rollBack();
            return back()->withInput()->with('error', $e->getMessage());
        }

        \App\Models\AuditLog::log('updated', 'Loan', $loan->id, $loan->loan_id . ' (' . $loan->borrower->name . ')',
            ['installments' => LoanRepayment::withoutGlobalScopes()->where('closed_by_reschedule_id', $reschedule->id)->count(), 'owed' => $reschedule->old_total, 'last_due_date' => $reschedule->old_end_date->toDateString()],
            ['installments' => $reschedule->installments, 'owed' => $reschedule->new_total, 'first_due_date' => $reschedule->first_date->toDateString(), 'extra_interest' => $reschedule->extra_interest, 'amount_rescheduled' => $reschedule->amount, 'interest_waived' => $reschedule->interest_waived, 'penalty_kept' => $reschedule->penalty_kept, 'penalty_waived' => $reschedule->penalty_waived],
            'Rescheduled loan: ' . $reschedule->reason);

        DB::commit();

        \App\Utilities\CreditScoreCalculator::recalculate($loan);

        $message = _lang('Loan rescheduled.');
        if ($request->boolean('notify_client')) {
            $phone = format_recipient_number($loan->borrower);
            if (get_option('sms_gateway', 'none') == 'none' || ! $phone) {
                $message .= ' ' . _lang('The client was not sent an SMS (no SMS gateway or phone number).');
            } else {
                try {
                    (new \App\Utilities\SmsHelper())->send($phone, \App\Services\LoanRescheduleService::smsText($loan, $reschedule));
                    $reschedule->update(['client_notified' => true]);
                    $message .= ' ' . _lang('The client was sent the new plan by SMS.');
                } catch (\Exception $e) {
                    $message .= ' ' . _lang('The SMS to the client could not be sent.');
                }
            }
        }

        return redirect()->route('loans.show', [$loan->id, 'tab' => 'schedule'])->with('success', $message);
    }

    /**
     * Use the loan's 30% reserve to clear its remaining installments. Only
     * allowed once the client has paid everything except what it covers.
     */
    public function apply_reserve(Request $request, $id) {
        if (! auth()->user()->isSuperAdmin()) {
            abort(403, 'Only Super Admins can add loan repayments.');
        }

        // Penalty to charge; lowering it below what has built up waives the rest.
        $request->validate(['late_penalties' => 'nullable|numeric|min:0']);
        $penaltyCharge = $request->filled('late_penalties') ? (float) $request->late_penalties : null;

        DB::beginTransaction();

        $loan = Loan::lockForUpdate()->findOrFail($id);

        try {
            $loanpayment = \App\Services\LoanReserveService::apply($loan, date('Y-m-d'), $penaltyCharge);
        } catch (\InvalidArgumentException $e) {
            DB::rollBack();
            return back()->with('error', $e->getMessage());
        }

        DB::commit();

        \App\Utilities\CreditScoreCalculator::recalculate($loan);

        try {
            $loanpayment->member->notify(new \App\Notifications\LoanPaymentReceived($loanpayment));
        } catch (\Exception $e) {}

        return redirect()->route('loan_payments.receipt', [$loanpayment->id, 'next' => route('loans.show', $loan->id)])
            ->with('success', _lang('Remaining installments paid from the 30% reserve'));
    }

    /**
     * Approve Loan
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function approve(Request $request, $id) {
        if ($request->isMethod('get')) {
            $alert_col = 'col-lg-6 offset-lg-3';
            $loan      = Loan::find($id);

            $accounts = SavingsAccount::with('savings_type.currency')
                ->where('member_id', $loan->borrower_id)
                ->get();

            if ($loan->status == 1) {
                abort(403);
            }

            if ($loan->loan_id == NULL || $loan->release_date == NULL) {
                return back()->with('error', _lang('Loan ID and Release date must required !'));
            }

            $fees            = \App\Services\LoanFeeService::calculate($loan);
            $reserveAmount   = \App\Services\LoanReserveService::target($loan);
            $disbursedAmount = round($loan->applied_amount - $reserveAmount - $fees['total'], 2);
            $accountFeeDue   = \App\Services\AccountFeeService::dueOnApproval($loan);
            $accountFeePaid  = \App\Services\AccountFeeService::paid($loan->borrower_id);

            return view('backend.loan.approve', compact('loan', 'accounts', 'alert_col', 'fees', 'reserveAmount', 'disbursedAmount', 'accountFeeDue', 'accountFeePaid'));
        }

        DB::beginTransaction();

        $loan = Loan::find($id);

        if ($loan->status == 1) {
            abort(403);
        }

        if ($loan->loan_id == NULL || $loan->release_date == NULL) {
            return back()->with('error', _lang('Loan ID and Release date must required !'));
        }

        // Application + processing fees are not paid by the client: they are
        // withheld from the payout below and booked as revenue on the loan.
        // The client still owes the full applied_amount.
        $fees            = \App\Services\LoanFeeService::calculate($loan);
        $savingsAmount   = \App\Services\LoanReserveService::target($loan);
        $disbursedAmount = round($loan->applied_amount - $savingsAmount - $fees['total'], 2);

        // One-time account creation fee: a borrower who hasn't paid it pays
        // it now, in cash or taken from this payout (AccountFeeService).
        $accountFeeDue    = \App\Services\AccountFeeService::dueOnApproval($loan);
        $accountFeeMethod = null;
        $accountFeeHeld   = 0;
        if ($accountFeeDue > 0) {
            $accountFeeMethod = $request->account_fee_method;
            if (! in_array($accountFeeMethod, ['cash', 'deduct'], true)) {
                DB::rollBack();
                return back()->with('error', _lang('This client has not paid the account creation fee. Choose whether it is paid in cash or deducted from the payout.'));
            }
            if ($accountFeeMethod == 'deduct') {
                $accountFeeHeld   = $accountFeeDue;
                $disbursedAmount  = round($disbursedAmount - $accountFeeHeld, 2);
            }
        }

        if ($disbursedAmount <= 0) {
            DB::rollBack();
            return back()->with('error', _lang('Loan fees and the 30% reserve leave nothing to disburse. Check the loan product fee settings.'));
        }

        $loan->application_fee  = $fees['application'];
        $loan->processing_fee   = $fees['processing'];
        $loan->account_fee      = $accountFeeHeld;
        $loan->status           = 1;
        $loan->approved_date    = date('Y-m-d');
        $loan->approved_user_id = Auth::id();
        $loan->disburse_method  = $request->account_id == 'cash' ? 'cash' : 'account';
        $loan->save();

        // Create Loan Repayments
        $schedule   = $loan->calculateSchedule();
        $repayments = $schedule['repayments'];

        $loan->total_payable = $schedule['payable'];
        $loan->save();

        foreach ($repayments as $repayment) {
            $loan_repayment                   = new LoanRepayment();
            $loan_repayment->loan_id          = $loan->id;
            $loan_repayment->repayment_date   = $repayment['date'];
            $loan_repayment->amount_to_pay    = $repayment['amount_to_pay'];
            $loan_repayment->penalty          = $repayment['penalty'];
            $loan_repayment->principal_amount = $repayment['principal_amount'];
            $loan_repayment->interest         = $repayment['interest'];
            $loan_repayment->balance          = $repayment['balance'];
            $loan_repayment->save();
        }

        // 30% of the applied amount is set aside into the borrower's linked
        // savings account and the fees are withheld (both worked out above),
        // so only the rest is handed out. This does not change what the
        // borrower owes — the repayment schedule above is still built on the
        // full applied_amount.

        if ($request->account_id != 'cash') {
            //Transfer money to use account
            $transaction                     = new Transaction();
            $transaction->trans_date         = now();
            $transaction->member_id          = $loan->borrower_id;
            $transaction->savings_account_id = $request->account_id;
            $transaction->amount             = $disbursedAmount;
            $transaction->dr_cr              = 'cr';
            $transaction->type               = 'Loan';
            $transaction->method             = 'Manual';
            $transaction->status             = 2;
            $withheld = array_filter([
                $fees['total'] > 0 ? decimalPlace($fees['total']) . ' application & processing fees' : null,
                $accountFeeHeld > 0 ? decimalPlace($accountFeeHeld) . ' account creation fee' : null,
            ]);
            $transaction->description        = $withheld
                ? 'Loan approved and disbursed (less ' . implode(' and ', $withheld) . ')'
                : 'Loan approved and disbursed';
            $transaction->created_user_id    = auth()->id();
            $transaction->loan_id            = $loan->id;
            $transaction->save();
        }

        if ($accountFeeMethod) {
            \App\Services\AccountFeeService::record(
                $loan->borrower_id,
                $accountFeeDue,
                $accountFeeMethod == 'deduct' ? \App\Models\AccountFee::DEDUCTED : \App\Models\AccountFee::CASH,
                now(),
                $loan->id
            );
        }

        // Products without the reserve (e.g. YKN) pay out the full amount.
        if ($savingsAmount > 0) {
            $savingsCredit                     = new Transaction();
            $savingsCredit->trans_date         = now();
            $savingsCredit->member_id          = $loan->borrower_id;
            $savingsCredit->savings_account_id = $loan->debit_account_id;
            $savingsCredit->amount             = $savingsAmount;
            $savingsCredit->dr_cr              = 'cr';
            $savingsCredit->type               = 'loan_savings';
            $savingsCredit->method             = 'Manual';
            $savingsCredit->status             = 2;
            $savingsCredit->description        = '30% loan savings deposit';
            $savingsCredit->created_user_id    = auth()->id();
            $savingsCredit->loan_id            = $loan->id;
            $savingsCredit->save();
        }

        DB::commit();

        try {
            $loan->borrower->notify(new ApprovedLoanRequest($loan));
        } catch (\Exception $e) {}

        return redirect()->route('loans.show', $loan->id)->with('success', _lang('Loan Request Approved'));

    }

    /**
     * Reject Loan
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function reject(Request $request, $id) {
        $loan = Loan::find($id);
        /** If not pending */
        if ($loan->status != 0) {
            abort(403);
        }
        $loan->status = 3; //Cancelled
        $loan->save();

        try {
            $loan->borrower->notify(new RejectLoanRequest($loan));
        } catch (\Exception $e) {}

        return back()->with('success', _lang('Loan Request Rejected'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit(Request $request, $id) {
        $loan = Loan::find($id);
        if ($loan->status == 2) {
            return back()->with('error', _lang('Sorry, This Loan is already completed'));
        }

        $customFields = CustomField::where('table', 'loans')
            ->where('status', 1)
            ->orderBy("id", "asc")
            ->get();

        if (! $request->ajax()) {
            return view('backend.loan.edit', compact('loan', 'id', 'customFields'));
        } else {
            return view('backend.loan.modal.edit', compact('loan', 'id', 'customFields'));
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id) {
        @ini_set('max_execution_time', 0);
        @set_time_limit(0);

        $loan = Loan::find($id);
        if ($loan->status == 2) {
            return back()->with('error', _lang('Sorry, This Loan is already completed'));
        }
        if ($loan->status != 0) {
            $loan->description = $request->input('description');
            $loan->remarks     = $request->input('remarks');

            $loan->save();

            return redirect()->route('loans.index')->with('success', _lang('Updated successfully'));
        } else {
            $validationRules = [
                'loan_id'                => [
                    'required',
                    Rule::unique('loans')->ignore($id),
                ],
                'loan_product_id'        => 'required',
                'borrower_id'            => 'required',
                'currency_id'            => 'required',
                'first_payment_date'     => 'required',
                'release_date'           => 'required',
                'applied_amount'         => 'required|numeric',
                'late_payment_penalties' => 'required|numeric',
                'debit_account_id'       => 'required',
                'attachment'             => 'nullable|mimes:jpeg,JPEG,png,PNG,jpg,doc,pdf,docx,zip|max:8192', //8MB = 8192KB
            ];

            $validationMessages = [];

            // Custom field validation
            $customFields = CustomField::where('table', 'loans')
                ->orderBy("id", "desc")
                ->get();
            $customValidation = generate_custom_field_validation($customFields, true);

            $validationRules    = array_merge($validationRules, $customValidation['rules']);
            $validationMessages = array_merge($validationMessages, $customValidation['messages']);

            $validator = Validator::make($request->all(), $validationRules, $validationMessages);
        }

        if ($validator->fails()) {
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => $validator->errors()->all()]);
            } else {
                return redirect()->route('loans.edit', $id)
                    ->withErrors($validator)
                    ->withInput();
            }
        }

        if ($request->filled('loan_product_id') && ! LoanProduct::forCurrentLoanDomain()->where('id', $request->loan_product_id)->exists()) {
            $msg = _lang('Invalid loan product selected.');
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => [$msg]]);
            }
            return redirect()->route('loans.edit', $id)->with('error', $msg)->withInput();
        }

        if ($request->hasfile('attachment')) {
            $file       = $request->file('attachment');
            $attachment = safe_upload_name($file);
            $file->move(public_path() . "/uploads/media/", $attachment);
        }

        DB::beginTransaction();

        // Store custom field data
        $customFieldsData = store_custom_field_data($customFields, json_decode($loan->custom_fields, true));

        $loan                         = Loan::find($id);
        $loan->loan_id                = $request->input('loan_id');
        $loan->loan_product_id        = $request->input('loan_product_id');
        $loan->borrower_id            = $request->input('borrower_id');
        $loan->currency_id            = $request->input('currency_id');
        $loan->first_payment_date     = $request->input('first_payment_date');
        $loan->release_date           = $request->input('release_date');
        $loan->applied_amount         = $request->input('applied_amount');
        $loan->late_payment_penalties = $request->input('late_payment_penalties');
        if ($request->hasfile('attachment')) {
            $loan->attachment = $attachment;
        }
        $loan->description      = $request->input('description');
        $loan->remarks          = $request->input('remarks');
        $loan->debit_account_id = $request->debit_account_id;
        $loan->custom_fields    = json_encode($customFieldsData);

        // Create Loan Repayments
        $calculator = new Calculator(
            $loan->applied_amount,
            $loan->first_payment_date,
            $loan->loan_product->interest_rate,
            $loan->loan_product->term,
            $loan->loan_product->term_period,
            $loan->late_payment_penalties
        );

        if ($loan->loan_product->interest_type == 'flat_rate') {
            $repayments = $calculator->get_flat_rate();
        } else if ($loan->loan_product->interest_type == 'fixed_rate') {
            $repayments = $calculator->get_fixed_rate();
        } else if ($loan->loan_product->interest_type == 'mortgage') {
            $repayments = $calculator->get_mortgage();
        } else if ($loan->loan_product->interest_type == 'one_time') {
            $repayments = $calculator->get_one_time();
        } else if ($loan->loan_product->interest_type == 'reducing_amount') {
            $repayments = $calculator->get_reducing_amount();
        } else if ($loan->loan_product->interest_type == 'interest_only') {
            $repayments = $calculator->get_interest_only();
        }

        $loan->total_payable = $calculator->payable_amount;
        $loan->save();

        DB::commit();

        if (! $request->ajax()) {
            return redirect()->route('loans.index')->with('success', _lang('Updated successfully'));
        } else {
            return response()->json(['result' => 'success', 'action' => 'update', 'message' => _lang('Updated successfully'), 'data' => $loan, 'table' => '#loans_table']);
        }
    }

    public function upcoming_loan_repayments(Request $request) {
        $startDate      = Carbon::today();
        $endDate        = Carbon::today()->addDays(7);
        $loanRepayments = LoanRepayment::with('loan')
            ->whereBetween('repayment_date', [$startDate, $endDate])
            ->where('status', 0)
            ->notWrittenOff()
            ->orderBy('repayment_date')
            ->orderBy('id')
            ->get();
        $callStatus = \App\Models\LoanCall::statusFor($loanRepayments->map(fn ($r) => $r->loan->borrower_id));

        return view('backend.loan.upcoming_loan_repayments', compact('loanRepayments', 'startDate', 'endDate', 'callStatus'));

    }

    /**
     * Installments due in the chosen window, one row each; the Overdue view
     * rolls each loan's missed installments into one row. Figures are worked
     * out the same way as the loan details page: penalty owed as of today,
     * total owed, and how much of it the 30% reserve will cover (so Client
     * Pays matches the loan's Client Pays column). Rows on a grace period
     * are flagged, and hidden with ?hide_grace=1. Each row shows the client's
     * last call; clients called recently are greyed out and listed last.
     */
    public function due_payments(Request $request) {
    $filter    = $request->get('filter', 'today');
    $hideGrace = $request->boolean('hide_grace');
    $today     = Carbon::today();

    if ($filter === 'today') {
        $startDate = $today->copy();
        $endDate   = $today->copy();
    } elseif ($filter === '2days') {
        $startDate = $today->copy();
        $endDate   = $today->copy()->addDays(2);
    } elseif ($filter === '3days') {
        $startDate = $today->copy();
        $endDate   = $today->copy()->addDays(3);
    } elseif ($filter === 'week') {
        $startDate = $today->copy();
        $endDate   = $today->copy()->addDays(7);
    } elseif ($filter === 'overdue') {
        $startDate = Carbon::parse('2000-01-01');
        $endDate   = $today->copy()->subDay();
    } elseif ($filter === 'custom') {
        $startDate = Carbon::parse($request->get('start_date', $today->toDateString()));
        $endDate   = Carbon::parse($request->get('end_date', $today->toDateString()));
    } else {
        $startDate = $today->copy();
        $endDate   = $today->copy();
    }

    $repayments = LoanRepayment::with([
            'loan',
            'loan.borrower' => function ($query) {
                $query->withoutGlobalScopes();
            },
            'loan.borrower.branch',
            'loan.currency',
        ])
        ->whereBetween('repayment_date', [$startDate->toDateString(), $endDate->toDateString()])
        ->where('status', 0)
        ->notWrittenOff()
        ->orderBy('repayment_date', 'asc')
        ->orderBy('id', 'asc')
        ->get()
        ->filter(fn ($repayment) => $repayment->loan && $repayment->loan->borrower && $repayment->loan->borrower->exists)
        ->values();

    // Pauses covering today, per installment: a grace period wins over the
    // pause after a payment, then the one ending last (as activePause()).
    $pauses = [];
    if ($repayments->isNotEmpty()) {
        $activePauses = \App\Models\LoanPenaltyPause::with(['repayments' => fn ($q) => $q->whereIn('loan_repayments.id', $repayments->pluck('id'))])
            ->whereHas('repayments', fn ($q) => $q->whereIn('loan_repayments.id', $repayments->pluck('id')))
            ->where('starts_on', '<=', $today->toDateString())
            ->where('ends_on', '>=', $today->toDateString())
            ->orderByRaw("CASE WHEN type = 'grace' THEN 1 ELSE 0 END")
            ->orderBy('ends_on')
            ->get();
        foreach ($activePauses as $pause) {
            foreach ($pause->repayments as $covered) {
                $pauses[$covered->id] = $pause;
            }
        }
    }

    // What the 30% reserve will cover on each installment, per loan.
    $reserveCoverage = [];
    $coverageFor     = function (Loan $loan, $repaymentId) use (&$reserveCoverage, $today) {
        if (! array_key_exists($loan->id, $reserveCoverage)) {
            $reserveCoverage[$loan->id] = $loan->status == 1
                ? \App\Services\LoanReserveService::coverage($loan, \App\Services\LoanRepaymentService::arrears($loan, $today->toDateString())['installments'])
                : [];
        }

        return $reserveCoverage[$loan->id][$repaymentId] ?? 0;
    };

    $groups = $filter === 'overdue'
        ? $repayments->groupBy('loan_id')->values()
        : $repayments->map(fn ($repayment) => collect([$repayment]));

    $rows = $groups->map(function ($installments) use ($pauses, $coverageFor, $today) {
        $oldest = $installments->first();
        $row    = (object) [
            'repayment'     => $oldest,
            'loan'          => $oldest->loan,
            'missed_count'  => $installments->count(),
            'principal_due' => 0,
            'interest_due'  => 0,
            'penalty_owed'  => 0,
            'daily_penalty' => 0,
            'total_owed'    => 0,
            'from_reserve'  => 0,
            'client_pays'   => 0,
            'grace'         => null,
            'paused'        => null,
        ];

        foreach ($installments as $repayment) {
            $due     = \App\Services\LoanRepaymentService::due($repayment, $today->toDateString());
            $reserve = $coverageFor($repayment->loan, $repayment->id);

            $row->principal_due += $due['principal'];
            $row->interest_due  += $due['interest'];
            $row->penalty_owed  += $due['penalty'];
            $row->daily_penalty += $repayment->current_daily_penalty;
            $row->total_owed    += $due['total'];
            $row->from_reserve  += $reserve;
            $row->client_pays   += max(0, $due['total'] - $reserve);

            $pause = $pauses[$repayment->id] ?? null;
            if ($pause && $pause->type === \App\Models\LoanPenaltyPause::GRACE) {
                if (! $row->grace || $pause->ends_on->gt($row->grace->ends_on)) {
                    $row->grace = $pause;
                }
            } elseif ($pause && (! $row->paused || $pause->ends_on->gt($row->paused->ends_on))) {
                $row->paused = $pause;
            }
        }

        foreach (['principal_due', 'interest_due', 'penalty_owed', 'daily_penalty', 'total_owed', 'from_reserve', 'client_pays'] as $key) {
            $row->$key = round($row->$key, 2);
        }

        return $row;
    });

    // Each client's latest call; a client called about money due recently is
    // locked so nobody else calls them (see LoanCall::lockUntil).
    $callStatus = \App\Models\LoanCall::statusFor($rows->map(fn ($row) => $row->loan->borrower_id));
    $rows->each(function ($row) use ($callStatus) {
        $row->call_status = $callStatus[$row->loan->borrower_id] ?? [];
        $row->last_call   = $row->call_status['last'] ?? null;
        $row->locked      = $row->call_status['locked'] ?? false;
    });

    $onGraceCount = $rows->filter(fn ($row) => $row->grace)->count();
    if ($hideGrace) {
        $rows = $rows->reject(fn ($row) => $row->grace)->values();
    }

    return view('backend.loan.due_payments', compact('rows', 'filter', 'startDate', 'endDate', 'hideGrace', 'onGraceCount'));
}

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id) {
        if (! auth()->user()->isSuperAdmin()) {
            abort(403, 'Only Super Admins can delete records.');
        }
        DB::beginTransaction();

        $loan = Loan::find($id);

        $loancollaterals = LoanCollateral::where('loan_id', $loan->id);
        $loancollaterals->delete();

        $repayments = LoanRepayment::where('loan_id', $loan->id);
        $repayments->delete();

        // Savings deposits of cash overpayments go with their payments, as when one payment is deleted.
        Transaction::whereIn('id', LoanPayment::where('loan_id', $loan->id)->whereNotNull('overpayment_transaction_id')->pluck('overpayment_transaction_id'))->delete();

        $loanpayment = LoanPayment::where('loan_id', $loan->id);
        $loanpayment->delete();

        $transaction = Transaction::where('loan_id', $loan->id);
        $transaction->delete();

        // Write-offs and their penalty stop go with the loan.
        \App\Models\LoanWriteOff::where('loan_id', $loan->id)->delete();
        \App\Models\LoanPenaltyPause::where('loan_id', $loan->id)->where('type', \App\Models\LoanPenaltyPause::WRITE_OFF)->delete();

        // An account fee withheld from this payout was never really collected
        // once the payout is gone; one paid in cash at approval still stands.
        \App\Models\AccountFee::where('loan_id', $loan->id)->where('method', \App\Models\AccountFee::DEDUCTED)->delete();
        \App\Models\AccountFee::where('loan_id', $loan->id)->update(['loan_id' => null]);

        $loan->delete();

        DB::commit();

        return redirect()->route('loans.index')->with('success', _lang('Deleted successfully'));
    }

    public function calculator() {
        $data                           = [];
        $data['first_payment_date']     = '';
        $data['apply_amount']           = '';
        $data['interest_rate']          = '';
        $data['interest_type']          = '';
        $data['term']                   = '';
        $data['term_period']            = '';
        $data['late_payment_penalties'] = 0;
        return view('backend.loan.calculator', $data);
    }

    public function calculate(Request $request) {
        $validator = Validator::make($request->all(), [
            'apply_amount'           => 'required|numeric',
            'interest_rate'          => 'required',
            'interest_type'          => 'required',
            'term'                   => 'required|integer|max:100',
            'term_period'            => $request->interest_type == 'one_time' ? '' : 'required',
            'late_payment_penalties' => 'required',
            'first_payment_date'     => 'required',
        ]);

        if ($validator->fails()) {
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => $validator->errors()->all()]);
            } else {
                return redirect()->route('loans.admin_calculator')->withErrors($validator)->withInput();
            }
        }

        $first_payment_date     = $request->first_payment_date;
        $apply_amount           = $request->apply_amount;
        $interest_rate          = $request->interest_rate;
        $interest_type          = $request->interest_type;
        $term                   = $request->term;
        $term_period            = $request->term_period;
        $late_payment_penalties = $request->late_payment_penalties;

        $data       = [];
        $table_data = [];

        if ($interest_type == 'flat_rate') {

            $calculator             = new Calculator($apply_amount, $first_payment_date, $interest_rate, $term, $term_period, $late_payment_penalties);
            $table_data             = $calculator->get_flat_rate();
            $data['payable_amount'] = $calculator->payable_amount;

        } else if ($interest_type == 'fixed_rate') {

            $calculator             = new Calculator($apply_amount, $first_payment_date, $interest_rate, $term, $term_period, $late_payment_penalties);
            $table_data             = $calculator->get_fixed_rate();
            $data['payable_amount'] = $calculator->payable_amount;

        } else if ($interest_type == 'mortgage') {

            $calculator             = new Calculator($apply_amount, $first_payment_date, $interest_rate, $term, $term_period, $late_payment_penalties);
            $table_data             = $calculator->get_mortgage();
            $data['payable_amount'] = $calculator->payable_amount;

        } else if ($interest_type == 'one_time') {

            $calculator             = new Calculator($apply_amount, $first_payment_date, $interest_rate, 1, $term_period, $late_payment_penalties);
            $table_data             = $calculator->get_one_time();
            $data['payable_amount'] = $calculator->payable_amount;

        } else if ($interest_type == 'reducing_amount') {

            $calculator             = new Calculator($apply_amount, $first_payment_date, $interest_rate, $term, $term_period, $late_payment_penalties);
            $table_data             = $calculator->get_reducing_amount();
            $data['payable_amount'] = $calculator->payable_amount;

        } else if ($interest_type == 'interest_only') {

            $calculator             = new Calculator($apply_amount, $first_payment_date, $interest_rate, $term, $term_period, $late_payment_penalties);
            $table_data             = $calculator->get_interest_only();
            $data['payable_amount'] = $calculator->payable_amount;

        }

        $data['table_data']             = $table_data;
        $data['first_payment_date']     = $request->first_payment_date;
        $data['apply_amount']           = $request->apply_amount;
        $data['interest_rate']          = $request->interest_rate;
        $data['interest_type']          = $request->interest_type;
        $data['term']                   = $request->term;
        $data['term_period']            = $request->term_period;
        $data['late_payment_penalties'] = $request->late_payment_penalties;

        return view('backend.loan.calculator', $data);

    }

}