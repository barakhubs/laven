<?php
namespace App\Http\Controllers;

use App\Models\DepositRequest;
use App\Services\RequestApprovalService;
use App\Models\Transaction;
use App\Notifications\ApprovedDepositRequest;
use App\Notifications\RejectDepositRequest;
use DataTables;
use DB;
use Illuminate\Http\Request;

class DepositRequestController extends Controller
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
        return view('backend.deposit_request.list');
    }

    public function get_table_data(Request $request)
    {

        $deposit_requests = DepositRequest::select('deposit_requests.*')
            ->with(['member', 'method', 'account.savings_type', 'account.savings_type.currency'])
            ->orderBy("deposit_requests.id", "desc");

        return Datatables::eloquent($deposit_requests)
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
            ->editColumn('amount', function ($deposit_request) {
                return decimalPlace($deposit_request->amount, currency($deposit_request->account->savings_type->currency->name));
            })
            ->editColumn('status', function ($deposit_request) {
                return transaction_status($deposit_request->status);
            })
            ->filterColumn('member.first_name', function ($query, $keyword) {
                $query->whereHas('member', fn ($query) => $query->withoutGlobalScope('status')->search($keyword));
            }, true)
            ->addColumn('action', function ($deposit_request) {
                $actions = '<form action="' . route('deposit_requests.destroy', $deposit_request['id']) . '" class="text-center" method="post">';
                $actions .= '<a href="' . route('deposit_requests.show', $deposit_request['id']) . '" class="btn btn-outline-primary btn-xs"><i class="ti-eye"></i> ' . _lang('Details') . '</a>&nbsp;';
                $actions .= $deposit_request->status != 2 ? '<a href="' . route('deposit_requests.approve', $deposit_request['id']) . '" class="btn btn-outline-success btn-xs"><i class="ti-check-box"></i> ' . _lang('Approve') . '</a>&nbsp;' : '';
                $actions .= $deposit_request->status != 0 ? '<a href="' . route('deposit_requests.reject', $deposit_request['id']) . '" class="btn btn-outline-warning btn-xs"><i class="ti-close"></i> ' . _lang('Reject') . '</a>&nbsp;' : '';
                $actions .= csrf_field();
                if (auth()->user()->isSuperAdmin()) {
                    $actions .= '<input name="_method" type="hidden" value="DELETE">';
                    $actions .= '<button class="btn btn-outline-danger btn-xs btn-remove" type="submit"><i class="ti-trash"></i> ' . _lang('Delete') . '</button>';
                }
                $actions .= '</form>';

                return $actions;
            })
            ->setRowId(function ($deposit_request) {
                return "row_" . $deposit_request->id;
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
        $depositrequest = DepositRequest::find($id);
        return view('backend.deposit_request.view', compact('depositrequest', 'id'));
    }

    /**
     * Approve Wire Transfer
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function approve($id)
    {
        RequestApprovalService::approveDeposit(DepositRequest::findOrFail($id));
        return redirect()->route('deposit_requests.index')->with('success', _lang('Request Approved'));
    }

    public function reject($id)
    {
        RequestApprovalService::rejectDeposit(DepositRequest::findOrFail($id));
        return redirect()->route('deposit_requests.index')->with('success', _lang('Request Rejected'));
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
        $depositRequest = DepositRequest::find($id);
        if ($depositRequest->transaction_id != null) {
            $transaction = Transaction::find($depositRequest->transaction_id);
            if ($transaction) {
                $transaction->delete();
            }
        }
        $depositRequest->delete();
        return redirect()->route('deposit_requests.index')->with('success', _lang('Deleted Successfully'));
    }
}

