<?php

namespace App\Http\Controllers;

use App\Models\AccountFee;
use App\Models\Member;
use App\Services\AccountFeeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Record a member's one-time account creation fee paid in cash. */
class AccountFeeController extends Controller
{
    public function __construct()
    {
        date_default_timezone_set(get_option('timezone', 'Africa/Kampala'));
    }

    public function create(Request $request, $memberId)
    {
        $member = Member::withoutGlobalScopes(['status'])->findOrFail($memberId);
        if (! $request->ajax()) {
            return redirect()->route('members.show', $member->id);
        }
        $amount = AccountFeeService::amount();

        return view('backend.account_fee.modal.create', compact('member', 'amount'));
    }

    public function store(Request $request, $memberId)
    {
        $member = Member::withoutGlobalScopes(['status'])->findOrFail($memberId);

        $validator = Validator::make($request->all(), [
            'amount'  => 'required|numeric|gt:0',
            'paid_on' => 'required|date|before_or_equal:today',
            'note'    => 'nullable|string|max:191',
        ]);
        if ($validator->fails()) {
            return $this->reply($request, 'error', $validator->errors()->all());
        }
        if (AccountFeeService::paid($member->id)) {
            return $this->reply($request, 'error', [_lang('This member has already paid the account creation fee.')]);
        }

        AccountFeeService::record($member->id, (float) $request->amount, AccountFee::CASH, $request->paid_on, null, $request->note);

        return $this->reply($request, 'success', _lang('Account creation fee recorded'));
    }

    /** Undo a cash entry made by mistake. A fee taken from a payout stays with its loan. */
    public function destroy(Request $request, $id)
    {
        $fee = AccountFee::findOrFail($id);
        if ($fee->method !== AccountFee::CASH) {
            return back()->with('error', _lang('This fee was deducted from a loan payout and cannot be removed.'));
        }
        $memberId = $fee->member_id;
        $fee->delete();

        return redirect()->route('members.show', $memberId)->with('success', _lang('Account creation fee removed'));
    }

    private function reply(Request $request, string $result, $message)
    {
        if ($request->ajax()) {
            return response()->json(['result' => $result, 'message' => $message]);
        }

        return back()->with($result, is_array($message) ? implode(' ', $message) : $message);
    }
}
