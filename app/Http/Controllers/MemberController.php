<?php
namespace App\Http\Controllers;

use DataTables;
use App\Models\User;
use App\Models\Member;
use App\Models\PhoneOtp;
use App\Mail\GeneralMail;
use App\Models\AuditLog;
use App\Models\CustomField;
use App\Models\Transaction;
use App\Utilities\Overrider;
use App\Utilities\SmsHelper;
use Illuminate\Http\Request;
use App\Imports\MembersImport;
use App\Models\SavingsAccount;
use App\Models\SavingsProduct;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Validator;
use App\Notifications\MemberRequestAccepted;

class MemberController extends Controller {

    /**
     * Create a new controller instance.
     */
    public function __construct() {
        date_default_timezone_set(get_option('timezone', 'Asia/Dhaka'));
    }

    /**
     * Display a listing of the resource.
     */
    public function index() {
        return view('backend.member.list');
    }

    public function get_table_data() {
        $members = Member::select('members.*')
            ->withCount(['loans as total_loans'])
            ->withCount(['loans as active_loans' => function ($q) {
                $q->where('status', 1);
            }])
            ->with(['loans' => function ($q) {
                $q->where('status', 1)->select('id', 'borrower_id', 'total_payable', 'total_paid');
            }, 'lastCall.created_by', 'lastLockingCall'])
            ->orderBy("members.id", "desc");

        return Datatables::eloquent($members)
            ->editColumn('photo', function ($member) {
                $photo = $member->photo != null ? profile_picture($member->photo) : asset('backend/images/avatar.png');
                return '<div class="profile_picture text-center">'
                    . '<a href="' . route('members.show', $member->id) . '">'
                    . '<img src="' . $photo . '" class="thumb-sm img-thumbnail">'
                    . '</a>'
                    . '</div>';
            })
            ->editColumn('first_name', function ($member) {
                return '<a href="' . route('members.show', $member->id) . '" class="font-weight-bold">' . $member->first_name . '</a>';
            })
            ->editColumn('last_name', function ($member) {
                return '<a href="' . route('members.show', $member->id) . '">' . $member->last_name . '</a>';
            })
            ->addColumn('mobile', function ($member) {
                return $member->mobile ?? '-';
            })
            ->addColumn('loan_summary', function ($member) {
                $activeBalance = $member->loans->sum(fn($l) => $l->total_payable - $l->total_paid);
                $totalPaid     = $member->loans->sum('total_paid');
                $hasActive     = $member->active_loans > 0;

                return '
                <div style="display:flex; flex-direction:column; gap:6px;">
                    <div style="display:flex; gap:6px; flex-wrap:wrap;">
                        <span style="background:#e8f0fe; color:#3b5bdb; border-radius:20px; padding:2px 10px; font-size:11.5px; font-weight:600;">
                            📋 ' . _lang('Loans') . ': ' . $member->total_loans . '
                        </span>
                        <span style="background:' . ($hasActive ? '#d3f9d8' : '#f1f3f5') . '; color:' . ($hasActive ? '#2f9e44' : '#868e96') . '; border-radius:20px; padding:2px 10px; font-size:11.5px; font-weight:600;">
                            ✅ ' . _lang('Active') . ': ' . $member->active_loans . '
                        </span>
                    </div>
                    <div style="display:flex; gap:6px; flex-wrap:wrap;">
                        <span style="background:' . ($activeBalance > 0 ? '#fff4e6' : '#f1f3f5') . '; color:' . ($activeBalance > 0 ? '#e8590c' : '#868e96') . '; border-radius:20px; padding:2px 10px; font-size:11.5px; font-weight:600;">
                            💰 ' . _lang('Balance') . ': ' . number_format($activeBalance, 2) . '
                        </span>
                        <span style="background:#ebfbee; color:#2f9e44; border-radius:20px; padding:2px 10px; font-size:11.5px; font-weight:600;">
                            💳 ' . _lang('Paid') . ': ' . number_format($totalPaid, 2) . '
                        </span>
                    </div>
                </div>';
            })
            ->addColumn('action', function ($member) {
                return '<div class="dropdown text-center">'
                . '<button class="btn btn-primary btn-xs dropdown-toggle" type="button" data-toggle="dropdown">' . _lang('Action')
                . '&nbsp;</button>'
                . '<div class="dropdown-menu">'
                . '<a class="dropdown-item font-weight-bold" href="' . route('members.show', $member->id) . '"><i class="ti-eye"></i>  ' . _lang('View Profile') . '</a>'
                . '<a class="dropdown-item" href="' . route('members.edit', $member->id) . '"><i class="ti-pencil-alt"></i> ' . _lang('Edit') . '</a>'
                . '<a class="dropdown-item" href="' . route('members.show', $member->id) . '?tab=savings_overview"><i class="ti-wallet"></i>  ' . _lang('Savings') . '</a>'
                . '<a class="dropdown-item" href="' . route('members.show', $member->id) . '?tab=loan_summary"><i class="ti-credit-card"></i>  ' . _lang('Loans') . '</a>'
                . '<a class="dropdown-item" href="' . route('member_documents.index', $member->id) . '"><i class="ti-files"></i>  ' . _lang('Documents') . '</a>'
                . (auth()->user()->isSuperAdmin()
                    ? '<form action="' . route('members.destroy', $member->id) . '" method="post">'
                    . csrf_field()
                    . '<input name="_method" type="hidden" value="DELETE">'
                    . '<button class="dropdown-item btn-remove" type="submit"><i class="ti-trash"></i> ' . _lang('Delete') . '</button>'
                    . '</form>'
                    : '')
                    . '</div>'
                    . '</div>';
            })
            ->filterColumn('first_name', fn ($query, $keyword) => $query->search($keyword), true)
            ->setRowId(function ($member) {
                return "row_" . $member->id;
            })
            ->addColumn('last_call', function ($member) {
                return view('backend.loan_call.partials.cell', [
                    'status'   => \App\Models\LoanCall::statusOf($member),
                    'memberId' => $member->id,
                    'name'     => $member->name,
                ])->render();
            })
            ->rawColumns(['photo', 'first_name', 'last_name', 'loan_summary', 'last_call', 'action'])
            ->make(true);
    }

    public function pending_requests() {
        $data            = [];
        $data['members'] = Member::where('status', 0)
            ->withoutGlobalScopes(['status'])
            ->paginate(25);
        return view('backend.member.pending_requests', $data);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request) {
        $customFields = CustomField::where('table', 'members')
            ->where('status', 1)
            ->orderBy("id", "asc")
            ->get();

        $memberNo = get_option('starting_member_no');
        $loanOfficers = User::whereIn('user_type', ['admin', 'superadmin', 'user'])
            ->orderBy('name', 'asc')
            ->get();
        return view('backend.member.create', compact('customFields', 'memberNo', 'loanOfficers'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request) {
        $validationRules = [
            'first_name'   => 'required',
            'last_name'    => 'required',
            'email'        => 'nullable|email|unique:members|max:191',
            'member_no'    => 'required|max:50',
            'nin'          => 'required|string|size:14|alpha_num',
            'mobile'       => 'required|string|max:30',
            'country_code' => 'required_with:mobile',
            'photo'        => 'nullable|image',
            'loan_officer_id' => 'nullable|exists:users,id',
            // User Login Attributes
            'name'         => 'required_if:client_login,1|max:191',
            'login_email'  => 'required_if:client_login,1|email|unique:users,email|max:191',
            'status'       => 'required_if:client_login,1',
        ];

        $validationMessages = [
            'name.required_if'           => 'Name is required',
            'login_email.required_if'    => 'Email is required',
            'password.required_if'       => 'Password is required',
            'country_code.required_with' => 'Country code is required',
        ];

        // Custom field validation
        $customFields = CustomField::where('table', 'members')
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
                return redirect()->route('members.create')
                    ->withErrors($validator)
                    ->withInput();
            }
        }

        // --- Cross-branch uniqueness checks (bypass Branch global scope) ---
        $errors = [];

        $ninExists = Member::withoutGlobalScopes()
            ->whereRaw('UPPER(nin) = ?', [strtoupper(trim($request->nin))])
            ->exists();
        if ($ninExists) {
            $errors[] = 'This NIN is already registered in the system.';
        }

        $normalizedPhone = !empty($request->input('mobile'))
            ? $this->buildE164($request->input('country_code'), $request->input('mobile'))
            : null;
        $phoneExists = $normalizedPhone && (Member::withoutGlobalScopes()
            ->where('mobile', $normalizedPhone)
            ->exists()
            // Also the same number saved another way (0771…, 256771…)
            || \App\Services\PhoneLogin::matches(preg_replace('/\D/', '', $normalizedPhone))->isNotEmpty());
        if ($phoneExists) {
            $errors[] = 'This phone number is already registered in the system.';
        }

        $memberNoExists = Member::withoutGlobalScopes()
            ->where('member_no', $request->member_no)
            ->exists();
        if ($memberNoExists) {
            $errors[] = 'This member number is already in use.';
        }

        if (! empty($errors)) {
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => $errors]);
            } else {
                return redirect()->route('members.create')
                    ->withErrors($errors)
                    ->withInput();
            }
        }

        // --- OTP verification (superadmin can override) ---
        $isAdminOverride = auth()->user()->isSuperAdmin() && $request->boolean('otp_override');

        if ($isAdminOverride) {
            Log::warning('Member OTP override used', [
                'by'     => auth()->user()->name,
                'phone'  => $request->mobile,
                'reason' => $request->otp_override_reason ?? 'No reason given',
            ]);
        } else {
            $fullPhone = $request->input('otp_phone');
            $otpToken  = $request->input('otp_token');

            \Log::debug('OTP DEBUG', [
                'otp_phone' => $fullPhone,
                'otp_token' => $otpToken,
                'valid'     => \App\Http\Controllers\PhoneOtpController::validateToken($otpToken ?? '', $fullPhone ?? '') ? 'YES' : 'NO',
            ]);

            // --- TEMPORARY DEEP DEBUG ---
            [$id, $sig] = array_pad(explode('.', $otpToken ?? '', 2), 2, '');
            $otpRecord = \App\Models\PhoneOtp::find((int) $id);
            \Log::debug('OTP DEEP DEBUG', [
                'record_found'   => $otpRecord ? 'YES' : 'NO',
                'is_verified'    => $otpRecord ? ($otpRecord->verified ? 'YES' : 'NO') : 'N/A',
                'is_expired'     => $otpRecord ? ($otpRecord->isExpired() ? 'YES' : 'NO') : 'N/A',
                'phone_match'    => $otpRecord ? ($otpRecord->phone === $fullPhone ? 'YES' : 'NO') : 'N/A',
                'db_phone'       => $otpRecord ? $otpRecord->phone : 'N/A',
                'input_phone'    => $fullPhone,
                'sig_match'      => $otpRecord ? (hash_equals(\App\Http\Controllers\PhoneOtpController::sign((int)$id, $fullPhone), $sig) ? 'YES' : 'NO') : 'N/A',
            ]);

            [$id, $sig] = array_pad(explode('.', $otpToken ?? '', 2), 2, '');
            \Log::debug('OTP SUBMIT DEBUG', [
                'token_id'   => $id,
                'otp_phone'  => $fullPhone,
                'otp_token'  => $otpToken,
            ]);

            [$id, $sig] = array_pad(explode('.', $otpToken ?? '', 2), 2, '');
            $otpRecord = \App\Models\PhoneOtp::find((int) $id);
            \Log::debug('OTP TIMEZONE DEBUG', [
                'now'        => now()->toDateTimeString(),
                'timezone'   => config('app.timezone'),
                'expires_at' => $otpRecord?->expires_at->toDateTimeString(),
                'expired'    => $otpRecord?->isExpired() ? 'YES' : 'NO',
            ]);
            // --- END DEEP DEBUG ---

            $otpValid = ($otpToken && $fullPhone)
                ? \App\Http\Controllers\PhoneOtpController::validateToken($otpToken, $fullPhone)
                : null;

            if (! $otpValid) {
                $msg = 'Phone number must be verified via OTP before saving a member.';
                if ($request->ajax()) {
                    return response()->json(['result' => 'error', 'message' => [$msg]]);
                }
                return redirect()->route('members.create')->withErrors([$msg])->withInput();
            }
        }

        $photo = 'default.png';
        if ($request->hasfile('photo')) {
            $file  = $request->file('photo');
            $photo = safe_upload_name($file);
            $file->move(public_path() . "/uploads/profile/", $photo);
        }

        DB::beginTransaction();

        // Store custom field data
        $customFieldsData = store_custom_field_data($customFields);

        // Create Login details
        if ($request->client_login == 1) {
            $plainPassword         = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz0123456789'), 0, 4))
                                . rand(10, 99);
            $user                  = new User();
            $user->name            = $request->input('name');
            $user->email           = $request->input('login_email');
            $user->password        = Hash::make($plainPassword);
            $user->user_type       = 'customer';
            $user->status          = $request->input('status');
            $user->profile_picture = $photo;
            $user->save();

            // Send password via SMS
            $fullPhone = '+' . preg_replace('/\D/', '', $request->input('country_code'))
                    . preg_replace('/\D/', '', $request->input('mobile'));
            try {
                (new SmsHelper())->send($fullPhone, _lang('Your login password to Laven App is: ') . $plainPassword);
            } catch (\Exception $e) {
                \Log::warning('Failed to send password SMS', ['phone' => $fullPhone, 'error' => $e->getMessage()]);
            }
        }

        $member             = new Member();
        $member->first_name = $request->input('first_name');
        $member->last_name  = $request->input('last_name');
        if (auth()->user()->user_type == 'admin') {
            $member->branch_id = $request->branch_id;
        } else {
            $member->branch_id = auth()->user()->branch_id;
        }
        if ($request->client_login == 1) {
            $member->user_id = $user->id;
        }
        $member->email         = $request->input('email');
        $member->country_code  = $request->input('country_code');
        $member->mobile        = !empty($request->input('mobile'))
            ? $this->buildE164($request->input('country_code'), $request->input('mobile'))
            : null;
        $member->nin           = strtoupper(trim($request->input('nin')));
        $member->business_name = $request->input('business_name');
        $member->member_no     = get_option('starting_member_no', $request->input('member_no'));
        $member->gender        = $request->input('gender');
        $member->city          = $request->input('city');
        $member->state         = $request->input('state');
        $member->zip           = $request->input('zip');
        $member->address       = $request->input('address');
        $member->credit_source = $request->input('credit_source');
        $member->loan_officer_id = $request->input('loan_officer_id') ?: null;
        $member->photo         = $photo;
        $member->custom_fields = json_encode($customFieldsData);

        $member->save();

        // Increment Member No
        $memberNo = get_option('starting_member_no');
        if ($memberNo != '') {
            update_option('starting_member_no', $memberNo + 1);
        }

        $this->generateAccounts($member->id);

        DB::commit();

        // --- Audit Log ---
        AuditLog::log(
            'created',
            'Member',
            $member->id,
            "Member: {$member->first_name} {$member->last_name} ({$member->member_no})",
            null,
            $member->only(['first_name', 'last_name', 'email', 'mobile', 'nin', 'member_no', 'branch_id']),
            "New member registered: {$member->first_name} {$member->last_name} | NIN: {$member->nin} | Phone: {$member->mobile} | By: " . auth()->user()->name
        );

        if (! $request->ajax()) {
            return redirect()->route('members.show', $member->id)->with('success', _lang('Saved Successfully'));
        } else {
            return response()->json(['result' => 'success', 'action' => 'store', 'message' => _lang('Saved Successfully'), 'data' => $member, 'table' => '#members_table']);
        }
    }

    /**
     * Display the specified resource.
     */
    /**
     * Figures for the member profile page (backend.member.view). Shared by
     * the staff member page and the client's own "My Profile" in the portal.
     */
    public static function profileData(Member $member): array {
        $id = $member->id;

        $savingsAccounts = \App\Models\SavingsAccount::with('savings_type.currency')
            ->where('member_id', $id)
            ->get();

        $loans = $member->loans()->with(['loan_product', 'currency', 'payments'])->get();

        // Totals
        $totalSavingsBalance = 0;
        foreach ($savingsAccounts as $account) {
            // Whole balance (shown under the Balance column): what's
            // available plus what's held by guarantees and 30% reserves.
            $totalSavingsBalance += get_account_balance($account->id, $id) + get_blocked_balance($account->id, $id) + get_loan_reserve_balance($account->id, $id);
        }

        $totalLoanApplied   = $loans->sum('applied_amount');
        $totalLoanPaid      = $loans->sum('total_paid');
        $totalLoanDue       = $loans->whereIn('status', [1, \App\Models\Loan::WRITTEN_OFF])->sum(function ($loan) {
            return $loan->remaining_balance;
        });
        $totalInterestPaid  = $loans->flatMap->payments->sum('interest');
        $totalPenaltiesPaid = $loans->flatMap->payments->sum('late_penalties');

        $activeLoans    = $loans->where('status', 1)->count();
        $completedLoans = $loans->where('status', 2)->count();
        $pendingLoans   = $loans->where('status', 0)->count();

        // Recent transactions (last 10)
        $recentTransactions = Transaction::with(['account.savings_type.currency'])
            ->where('member_id', $id)
            ->orderBy('trans_date', 'desc')
            ->limit(10)
            ->get();

        return compact(
            'member', 'id',
            'savingsAccounts', 'loans',
            'totalSavingsBalance', 'totalLoanApplied', 'totalLoanPaid',
            'totalLoanDue', 'totalInterestPaid', 'totalPenaltiesPaid',
            'activeLoans', 'completedLoans', 'pendingLoans',
            'recentTransactions'
        );
    }

    public function show(Request $request, $id) {
        $member       = Member::withoutGlobalScopes(['status'])->find($id);
        $customFields = CustomField::where('table', 'members')
            ->where('status', 1)
            ->orderBy("id", "asc")
            ->get();
        if (! $request->ajax()) {
            $calls = \App\Models\LoanCall::with(['created_by', 'loan.currency'])->where('member_id', $member->id)->orderByDesc('id')->get();

            return view('backend.member.view', self::profileData($member) + compact('customFields', 'calls'));
        } else {
            return view('backend.member.modal.view', compact('member', 'id', 'customFields'));
        }
    }

    public function get_member_transaction_data($member_id) {
        $transactions = Transaction::select('transactions.*')
            ->with(['member', 'account', 'account.savings_type'])
            ->where('member_id', $member_id)
            ->orderBy("transactions.trans_date", "desc");

        return Datatables::eloquent($transactions)
            ->editColumn('member.first_name', function ($transactions) {
                return member_link($transactions->member);
            })
            ->editColumn('account.account_number', function ($transactions) {
                return account_link($transactions->account);
            })
            ->editColumn('dr_cr', function ($transactions) {
                return strtoupper($transactions->dr_cr);
            })
            ->editColumn('status', function ($transactions) {
                return transaction_status($transactions->status);
            })
            ->editColumn('amount', function ($transaction) {
                $symbol = $transaction->dr_cr == 'dr' ? '-' : '+';
                $class  = $transaction->dr_cr == 'dr' ? 'text-danger' : 'text-success';
                return '<span class="' . $class . '">' . $symbol . ' ' . decimalPlace($transaction->amount, currency($transaction->account->savings_type->currency->name)) . '</span>';
            })
            ->editColumn('type', function ($transaction) {
                return str_replace('_', ' ', $transaction->type);
            })
            ->filterColumn('member.first_name', function ($query, $keyword) {
                $query->whereHas('member', fn ($query) => $query->withoutGlobalScope('status')->search($keyword));
            }, true)
            ->addColumn('action', function ($transaction) {
                return '<div class="dropdown text-center">'
                . '<button class="btn btn-primary btn-xs dropdown-toggle" type="button" data-toggle="dropdown">' . _lang('Action')
                . '&nbsp;</button>'
                . '<div class="dropdown-menu">'
                . '<a class="dropdown-item" href="' . route('transactions.edit', $transaction['id']) . '"><i class="ti-pencil-alt"></i> ' . _lang('Edit') . '</a>'
                . '<a class="dropdown-item" href="' . route('transactions.show', $transaction['id']) . '"><i class="ti-eye"></i>  ' . _lang('View') . '</a>'
                . (auth()->user()->isSuperAdmin()
                    ? '<form action="' . route('transactions.destroy', $transaction['id']) . '" method="post">'
                    . csrf_field()
                    . '<input name="_method" type="hidden" value="DELETE">'
                    . '<button class="dropdown-item btn-remove" type="submit"><i class="ti-trash"></i> ' . _lang('Delete') . '</button>'
                    . '</form>'
                    : '')
                    . '</div>'
                    . '</div>';
            })
            ->setRowId(function ($transaction) {
                return "row_" . $transaction->id;
            })
            ->rawColumns(['member.first_name', 'account.account_number', 'action', 'status', 'amount'])
            ->make(true);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, $id) {
        $customFields = CustomField::where('table', 'members')
            ->where('status', 1)
            ->orderBy("id", "asc")
            ->get();
        $member = Member::withoutGlobalScopes(['status'])->find($id);
        $loanOfficers = User::whereIn('user_type', ['admin', 'superadmin', 'user'])
            ->orderBy('name', 'asc')
            ->get();
        if (! $request->ajax()) {
            return view('backend.member.edit', compact('member', 'id', 'customFields', 'loanOfficers'));
        } else {
            return view('backend.member.modal.edit', compact('member', 'id', 'customFields', 'loanOfficers'));
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id) {
        $member = Member::withoutGlobalScopes(['status'])->find($id);

        $validationRules = [
            'first_name'   => 'required',
            'last_name'    => 'required',
            'email'        => [
                'nullable',
                'email',
                Rule::unique('members')->ignore($id),
            ],
            'member_no'    => [
                'required',
                Rule::unique('members')->ignore($id),
            ],
            'nin'          => [
                'nullable',
                'string',
                'size:14',
                'alpha_num',
                Rule::unique('members')->ignore($id),
            ],
            'mobile'       => [
                'nullable',
                'string',
                'max:30',
                Rule::unique('members')->ignore($id),
            ],
            'country_code' => 'required_with:mobile',
            'photo'        => 'nullable|image',
            'loan_officer_id' => 'nullable|exists:users,id',
            'name'         => 'required_if:client_login,1|max:191',
            'login_email'  => [
                'required_if:client_login,1',
                Rule::unique('users', 'email')->ignore($member->user_id),
            ],
            'password'     => 'nullable|max:20|min:6',
            'status'       => 'required_if:client_login,1',
        ];

        $validationMessages = [
            'name.required_if'           => 'Name is required',
            'login_email.required_if'    => 'Email is required',
            'password.required_if'       => 'Password is required',
            'country_code.required_with' => 'Country code is required',
        ];

        // Custom field validation
        $customFields = CustomField::where('table', 'members')
            ->orderBy("id", "desc")
            ->get();
        $customValidation = generate_custom_field_validation($customFields, true);

        $validationRules    = array_merge($validationRules, $customValidation['rules']);
        $validationMessages = array_merge($validationMessages, $customValidation['messages']);

        $validator = Validator::make($request->all(), $validationRules, $validationMessages);

        if ($validator->fails()) {
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => $validator->errors()->all()]);
            } else {
                return redirect()->route('members.edit', $id)
                    ->withErrors($validator)
                    ->withInput();
            }
        }

        if ($request->hasfile('photo')) {
            $file  = $request->file('photo');
            $photo = safe_upload_name($file);
            $file->move(public_path() . "/uploads/profile/", $photo);
        }

        DB::beginTransaction();

        // Snapshot old values BEFORE any changes
        $oldValues = $member->only([
            'first_name', 'last_name', 'email', 'mobile',
            'nin', 'member_no', 'branch_id', 'status', 'address', 'city', 'state',
        ]);

        // Store custom field data
        $customFieldsData = store_custom_field_data($customFields, json_decode($member->custom_fields, true));

        if ($request->client_login == 1) {
            if ($member->user_id != NULL) {
                $user = User::find($member->user_id);
            } else {
                $user = new User();
            }
            $user->name   = $request->input('name');
            $user->email  = $request->input('login_email');
            $user->status = $request->input('status');
            if ($request->password) {
                $user->password = Hash::make($request->password);
            }
            $user->user_type = 'customer';
            $user->save();
        }

        $member->first_name = $request->input('first_name');
        $member->last_name  = $request->input('last_name');
        if (auth()->user()->user_type == 'admin') {
            $member->branch_id = $request->branch_id;
        } else {
            $member->branch_id = auth()->user()->branch_id;
        }
        if ($request->client_login == 1) {
            $member->user_id = $user->id;
        }
        $member->email         = $request->input('email');
        $member->country_code  = $request->input('country_code');
        $member->mobile        = !empty($request->input('mobile'))
            ? $this->buildE164($request->input('country_code'), $request->input('mobile'))
            : null;
        $member->nin           = auth()->user()->isSuperAdmin() && $request->input('nin') ? strtoupper(trim($request->input('nin'))) : $member->nin;
        $member->business_name = $request->input('business_name');
        $member->member_no     = auth()->user()->isSuperAdmin() ? $request->input('member_no') : $member->member_no;
        $member->gender        = $request->input('gender');
        $member->city          = $request->input('city');
        $member->state         = $request->input('state');
        $member->zip           = $request->input('zip');
        $member->address       = $request->input('address');
        $member->credit_source = $request->input('credit_source');
        $member->loan_officer_id = $request->input('loan_officer_id') ?: null;
        if ($request->hasfile('photo')) {
            $member->photo = $photo;
        }
        $member->custom_fields = json_encode($customFieldsData);

        $member->save();

        DB::commit();

        // --- Audit Log ---
        $newValues = $member->only([
            'first_name', 'last_name', 'email', 'mobile',
            'nin', 'member_no', 'branch_id', 'status', 'address', 'city', 'state',
        ]);
        AuditLog::log(
            'updated',
            'Member',
            $member->id,
            "Member: {$member->first_name} {$member->last_name} ({$member->member_no})",
            $oldValues,
            $newValues,
            "Member profile updated by " . auth()->user()->name . " (ID: " . auth()->id() . ")"
        );

        if (! $request->ajax()) {
            return redirect()->route('members.index')->with('success', _lang('Updated Successfully'));
        } else {
            return response()->json(['result' => 'success', 'action' => 'update', 'message' => _lang('Updated Successfully'), 'data' => $member, 'table' => '#members_table']);
        }
    }

    public function send_email(Request $request) {
        @ini_set('max_execution_time', 0);
        @set_time_limit(0);

        Overrider::load("Settings");

        $validator = Validator::make($request->all(), [
            'user_email' => 'required',
            'subject'    => 'required',
            'message'    => 'required',
        ]);

        if ($validator->fails()) {
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => $validator->errors()->all()]);
            } else {
                return back()->withErrors($validator)
                    ->withInput();
            }
        }

        $subject = $request->input("subject");
        $message = $request->input("message");

        $mail          = new \stdClass();
        $mail->subject = $subject;
        $mail->body    = $message;

        try {
            Mail::to($request->user_email)->send(new GeneralMail($mail));
        } catch (\Exception $e) {
            if (! $request->ajax()) {
                return back()->with('error', _lang('Sorry, Error Occured !'));
            } else {
                return response()->json(['result' => 'error', 'message' => _lang('Sorry, Error Occured !')]);
            }
        }

        if (! $request->ajax()) {
            return back()->with('success', _lang('Email Send Sucessfully'));
        } else {
            return response()->json(['result' => 'success', 'action' => 'update', 'message' => _lang('Email Send Sucessfully'), 'data' => $contact]);
        }
    }

    public function send_sms(Request $request) {
        @ini_set('max_execution_time', 0);
        @set_time_limit(0);

        $validator = Validator::make($request->all(), [
            'phone'   => 'required',
            'message' => 'required:max:160',
        ]);

        if ($validator->fails()) {
            if ($request->ajax()) {
                return response()->json(['result' => 'error', 'message' => $validator->errors()->all()]);
            } else {
                return back()->withErrors($validator)
                    ->withInput();
            }
        }

        $message = $request->input("message");

        if (get_option('sms_gateway') == 'none') {
            return back()->with('error', _lang('Sorry, SMS Gateway is disabled !'));
        }

        try {
            $sms = new SmsHelper();
            $sms->send($request->phone, $message);
        } catch (\Exception $e) {
            if (! $request->ajax()) {
                return back()->with('error', _lang('Sorry, Error Occured !'));
            } else {
                return response()->json(['result' => 'error', 'message' => _lang('Sorry, Error Occured !')]);
            }
        }

        if (! $request->ajax()) {
            return back()->with('success', _lang('SMS Send Sucessfully'));
        } else {
            return response()->json(['result' => 'success', 'action' => 'update', 'message' => _lang('SMS Send Sucessfully'), 'data' => $contact]);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id) {
        if (! auth()->user()->isSuperAdmin()) {
            abort(403, 'Only Super Admins can delete records.');
        }

        $member = Member::find($id);

        // Snapshot before deletion
        $memberLabel = "{$member->first_name} {$member->last_name} ({$member->member_no})";
        $memberSnap  = $member->only([
            'first_name', 'last_name', 'email', 'mobile',
            'nin', 'member_no', 'branch_id', 'status',
        ]);

        if ($member->user) {
            $member->user->delete();
        }
        $member->delete();

        // --- Audit Log ---
        AuditLog::log(
            'deleted',
            'Member',
            $id,
            "Member: {$memberLabel}",
            $memberSnap,
            null,
            "Member permanently deleted by " . auth()->user()->name . " (ID: " . auth()->id() . ")"
        );

        return redirect()->route('members.index')->with('success', _lang('Deleted Successfully'));
    }

    public function accept_request(Request $request, $id) {
        if ($request->isMethod('get')) {
            $member = Member::withoutGlobalScopes(['status'])->find($id);
            return view('backend.member.modal.accept_request', compact('member'));
        } else {
            $validator = Validator::make($request->all(), [
                'member_no' => [
                    'required',
                    Rule::unique('members')->ignore($id),
                ],
            ]);

            if ($validator->fails()) {
                if ($request->ajax()) {
                    return response()->json(['result' => 'error', 'message' => $validator->errors()->all()]);
                } else {
                    return back()->withErrors($validator)->withInput();
                }
            }

            DB::beginTransaction();

            $member            = Member::withoutGlobalScopes(['status'])->find($id);
            $member->member_no = auth()->user()->isSuperAdmin() ? $request->member_no : $member->member_no;
            $member->status    = 1;
            $member->save();

            $member->user->status = 1;
            $member->user->save();

            $this->generateAccounts($member->id);

            DB::commit();

            // --- Audit Log ---
            AuditLog::log(
                'approved',
                'Member',
                $member->id,
                "Member: {$member->first_name} {$member->last_name} ({$member->member_no})",
                ['status' => 0],
                ['status' => 1],
                "Member request approved by " . auth()->user()->name
            );

            if ($member->status == 1) {
                try {
                    $member->notify(new MemberRequestAccepted($member));
                } catch (\Exception $e) {}
            }

            if (! $request->ajax()) {
                return redirect()->route('members.index')->with('success', _lang('Member Request Accepted'));
            } else {
                return response()->json(['result' => 'success', 'action' => 'update', 'message' => _lang('Member Request Accepted'), 'data' => $member, 'table' => '#members_table']);
            }
        }
    }

    public function reject_request($id) {
        $member = Member::withoutGlobalScopes(['status'])->find($id);

        // --- Audit Log ---
        AuditLog::log(
            'rejected',
            'Member',
            $id,
            "Member: {$member->first_name} {$member->last_name}",
            ['status' => 0],
            null,
            "Member request rejected and record deleted by " . auth()->user()->name
        );

        $member->user->delete();
        $member->delete();
        return redirect()->back()->with('error', _lang('Member Request Rejected'));
    }

    public function import(Request $request) {
        if ($request->isMethod('get')) {
            return view('backend.member.import');
        } else if ($request->isMethod('post')) {
            @ini_set('max_execution_time', 0);
            @set_time_limit(0);

            $validator = Validator::make($request->all(), [
                'file' => 'required|mimes:xlsx',
            ]);

            if ($validator->fails()) {
                return back()->withErrors($validator)->withInput();
            }

            $new_rows = 0;

            DB::beginTransaction();

            $previous_rows = Member::count();

            $data   = [];
            $import = Excel::import(new MembersImport($data), $request->file('file'));

            $current_rows = Member::count();

            $new_rows = $current_rows - $previous_rows;

            DB::commit();

            // --- Audit Log ---
            AuditLog::log(
                'created',
                'Member',
                null,
                "Bulk Import",
                null,
                ['rows_imported' => $new_rows],
                "Bulk member import: {$new_rows} rows imported by " . auth()->user()->name
            );

            if ($new_rows == 0) {
                return back()->with('error', _lang('Nothing Imported, Data may already exists !'));
            }
            return back()->with('success', $new_rows . ' ' . _lang('Rows Imported Sucessfully'));
        }
    }

    private function generateAccounts($member_id) {
        $accountsTypes = SavingsProduct::where('auto_create', 1)->get();
        foreach ($accountsTypes as $accountType) {
            $savingsaccount                     = new SavingsAccount();
            $savingsaccount->account_number     = $accountType->account_number_prefix . $accountType->starting_account_number;
            $savingsaccount->member_id          = $member_id;
            $savingsaccount->savings_product_id = $accountType->id;
            $savingsaccount->status             = 1;
            $savingsaccount->opening_balance    = 0;
            $savingsaccount->description        = '';
            $savingsaccount->created_user_id    = auth()->id();

            $savingsaccount->save();

            // Increment account number
            $accountType->starting_account_number = $accountType->starting_account_number + 1;
            $accountType->save();
        }
    }

    /**
     * Build an E.164 phone number (+<countryDigits><localDigits>) from separate
     * country-code and local-number inputs.
     */
    private function buildE164(string $countryCode, string $mobile): string
    {
        $ccDigits    = preg_replace('/\D/', '', $countryCode);
        $mobileClean = preg_replace('/\D/', '', $mobile);

        if (str_starts_with($mobileClean, $ccDigits)) {
            $mobileClean = substr($mobileClean, strlen($ccDigits));
        }

        $mobileClean = ltrim($mobileClean, '0');

        return '+' . $ccDigits . $mobileClean;
    }

    /**
     * Return just the local part of a stored E.164 number given its country code.
     */
    public static function localPhoneNumber(?string $storedMobile, ?string $countryCode): string
    {
        if (empty($storedMobile)) {
            return '';
        }

        $ccDigits    = preg_replace('/\D/', '', $countryCode ?? '');
        $mobileClean = preg_replace('/\D/', '', $storedMobile);

        if ($ccDigits && str_starts_with($mobileClean, $ccDigits)) {
            return substr($mobileClean, strlen($ccDigits));
        }

        return $storedMobile;
    }
}

