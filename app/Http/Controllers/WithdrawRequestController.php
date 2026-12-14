<?php
namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Models\WithdrawRequest;
use App\Services\RequestApprovalService;
use App\Notifications\ApprovedWithdrawRequest;
use App\Notifications\RejectWithdrawRequest;
use DataTables;
use DB;
use Illuminate\Http\Request;

class WithdrawRequestController extends Controller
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
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        return view('backend.withdraw_request.list');
    }

    public function get_table_data(Request $request)
    {

        $withdraw_requests = WithdrawRequest::select('withdraw_requests.*')
            ->with(['member', 'method', 'account.savings_type', 'account.savings_type.currency'])
            ->orderBy("withdraw_requests.id", "desc");

        return Datatables::eloquent($withdraw_requests)
            ->filter(function ($query) use ($request) {
                $status = $request->has('status') ? $request->status : 1;
                $query->where('status', $status);
            }, true)
            ->editColumn('member.first_name', function ($deposit_request) {
                return member_link($deposit_request->member);
            })
            ->editColumn('account.account_number', function ($request) {
                return account_link($request->account);
            })
            ->editColumn('amount', function ($withdraw_request) {
                return decimalPlace($withdraw_request->amount, currency($withdraw_request->method->currency->name));
            })
            ->editColumn('status', function ($withdraw_request) {
                return transaction_status($withdraw_request->status);
            })
            ->filterColumn('member.first_name', function ($query, $keyword) {
                $query->whereHas('member', fn ($query) => $query->withoutGlobalScope('status')->search($keyword));
            }, true)
            ->addColumn('action', function ($withdraw_request) {
                $actions = '<form action="' . route('withdraw_requests.destroy', $withdraw_request['id']) . '" class="text-center" method="post">';
                $actions .= '<a href="' . route('withdraw_requests.show', $withdraw_request['id']) . '" class="btn btn-outline-primary btn-xs"><i class="ti-eye"></i> ' . _lang('Details') . '</a>&nbsp;';
                $actions .= $withdraw_request->status != 2 ? '<a href="' . route('withdraw_requests.approve', $withdraw_request['id']) . '" class="btn btn-outline-success btn-xs"><i class="ti-check-box"></i> ' . _lang('Approve') . '</a>&nbsp;' : '';
                $actions .= $withdraw_request->status != 1 ? '<a href="' . route('withdraw_requests.reject', $withdraw_request['id']) . '" class="btn btn-outline-warning btn-xs"><i class="ti-close"></i> ' . _lang('Reject') . '</a>&nbsp;' : '';
                $actions .= csrf_field();
                if (auth()->user()->isSuperAdmin()) {
                    $actions .= '<input name="_method" type="hidden" value="DELETE">';
                    $actions .= '<button class="btn btn-outline-danger btn-xs btn-remove" type="submit"><i class="ti-trash"></i> ' . _lang('Delete') . '</button>';
                }
                $actions .= '</form>';

                return $actions;

            })
            ->setRowId(function ($withdraw_request) {
                return "row_" . $withdraw_request->id;
            })
            ->rawColumns(['member.first_name', 'account.account_number', 'user.name', 'status', 'action'])
            ->make(true);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(Request $request, $id)
    {
        $withdrawRequest = WithdrawRequest::find($id);
        return view('backend.withdraw_request.view', compact('withdrawRequest', 'id'));
    }

    /**
     * Approve Wire Transfer
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function approve($id)
    {
        RequestApprovalService::approveWithdraw(WithdrawRequest::findOrFail($id));
        return redirect()->route('withdraw_requests.index')->with('success', _lang('Request Approved'));
    }

    public function reject($id)
    {
        RequestApprovalService::rejectWithdraw(WithdrawRequest::findOrFail($id));
        return redirect()->route('withdraw_requests.index')->with('success', _lang('Request Rejected'));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if (! auth()->user()->isSuperAdmin()) {
            abort(403, 'Only Super Admins can delete records.');
        }
        $withdrawRequest = WithdrawRequest::find($id);
        if ($withdrawRequest->transaction_id != null) {
            $transaction = Transaction::find($withdrawRequest->transaction_id);
            if ($transaction) {
                $transaction->delete();
            }
        }
        $withdrawRequest->delete();
        return redirect()->route('withdraw_requests.index')->with('success', _lang('Deleted Successfully'));
    }
}