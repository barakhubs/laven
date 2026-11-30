<?php

namespace App\Http\Controllers;

use App\Models\Guarantor;
use App\Models\Loan;
use App\Models\SavingsAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class GuarantorController extends Controller {

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct() {
        date_default_timezone_set(get_option('timezone', 'Asia/Dhaka'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create(Request $request) {
        if (!$request->ajax()) {
            return back();
        }
        $loan = $request->filled('loan_id') ? Loan::find($request->loan_id) : null;

        return view('backend.guarantor.modal.create', compact('loan'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request) {
        return $this->save($request, new Guarantor(), 'store', _lang('Saved Successfully'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit(Request $request, $id) {
        $guarantor = Guarantor::findOrFail($id);
        if (!$request->ajax()) {
            return back();
        }
        $loan = $guarantor->loan;

        return view('backend.guarantor.modal.edit', compact('guarantor', 'id', 'loan'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id) {
        return $this->save($request, Guarantor::findOrFail($id), 'update', _lang('Updated Successfully'));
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
        $guarantor = Guarantor::findOrFail($id);
        $document  = $guarantor->id_document;
        $guarantor->delete();
        $this->deleteDocument($document);

        return back()->with('success', _lang('Deleted Successfully'));
    }

    /**
     * Validate and save a guarantor. A member guarantor pledges savings (the
     * amount is blocked on their account); an outside guarantor is recorded by
     * name, phone, NIN and address and nothing is blocked.
     */
    private function save(Request $request, Guarantor $guarantor, string $action, string $message) {
        $loan = Loan::find($request->loan_id);
        if (! $loan) {
            return $this->fail($request, [_lang('Select the loan this guarantor is for')]);
        }

        $type = $request->input('guarantor_type') === Guarantor::EXTERNAL ? Guarantor::EXTERNAL : Guarantor::MEMBER;

        $rules = [
            'loan_id' => 'required',
            'amount'  => 'required|numeric|gt:0',
        ];
        $messages = [];

        if ($type === Guarantor::MEMBER) {
            $rules['member_id']          = 'required|not_in:' . $loan->borrower_id;
            $rules['savings_account_id'] = 'required';
            $messages['member_id.not_in'] = $loan->borrower->name . ' ' . _lang('is the borrower of Loan') . ' (' . $loan->loan_id . ')';
        } else {
            $rules += [
                'name'         => 'required|string|max:191',
                'country_code' => 'required|string|max:10',
                'phone'        => 'required|string|max:30',
                'nin'          => 'required|string|size:14|alpha_num',
                'address'      => 'required|string|max:1000',
                'relationship' => 'nullable|string|max:100',
                'occupation'   => 'nullable|string|max:150',
                'id_document'  => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:4096',
            ];
            $messages['nin.size'] = _lang('NIN must be exactly 14 letters and numbers');
        }

        $validator = Validator::make($request->all(), $rules, $messages);
        if ($validator->fails()) {
            return $this->fail($request, $validator->errors()->all());
        }

        if ($type === Guarantor::MEMBER) {
            $account = SavingsAccount::find($request->savings_account_id);
            if (! $account || $account->member_id != $request->member_id) {
                return $this->fail($request, [_lang('Select one of the guarantor\'s savings accounts')]);
            }
            if ($account->savings_type->currency_id != $loan->currency_id) {
                return $this->fail($request, [_lang('Loan currency and account currency is mismatch')]);
            }
            // On edit, what this guarantee already blocks on the same member is available again.
            $previousAmount = $guarantor->exists && $guarantor->member_id == $request->member_id
                && $guarantor->savings_account_id == $request->savings_account_id ? (float) $guarantor->amount : 0;
            if ($request->amount > get_account_balance($account->id, $request->member_id) + $previousAmount) {
                return $this->fail($request, [_lang('Insufficient account balance')]);
            }
        } else {
            $nin = strtoupper(trim($request->nin));
            if ($loan->borrower->nin && strtoupper($loan->borrower->nin) === $nin) {
                return $this->fail($request, [_lang('This NIN belongs to the borrower of this loan; the borrower cannot guarantee their own loan')]);
            }
        }

        $oldDocument = $guarantor->id_document;

        $guarantor->loan_id        = $loan->id;
        $guarantor->guarantor_type = $type;
        $guarantor->amount         = $request->input('amount');

        if ($type === Guarantor::MEMBER) {
            $guarantor->member_id          = $request->input('member_id');
            $guarantor->savings_account_id = $request->input('savings_account_id');
            $guarantor->name = $guarantor->phone = $guarantor->nin = $guarantor->address = null;
            $guarantor->relationship = $guarantor->occupation = $guarantor->id_document = null;
        } else {
            $guarantor->member_id          = null;
            $guarantor->savings_account_id = null;
            $guarantor->name               = trim($request->input('name'));
            $guarantor->phone              = $this->e164($request->input('country_code'), $request->input('phone'));
            $guarantor->nin                = strtoupper(trim($request->input('nin')));
            $guarantor->address            = trim($request->input('address'));
            $guarantor->relationship       = $request->filled('relationship') ? trim($request->input('relationship')) : null;
            $guarantor->occupation         = $request->filled('occupation') ? trim($request->input('occupation')) : null;

            if ($request->hasFile('id_document')) {
                $file     = $request->file('id_document');
                $fileName = 'guarantor_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . strtolower($file->getClientOriginalExtension());
                $file->move(public_path() . '/uploads/media/', $fileName);
                $guarantor->id_document = $fileName;
            }
        }

        $guarantor->save();

        if ($oldDocument && $oldDocument !== $guarantor->id_document) {
            $this->deleteDocument($oldDocument);
        }

        if (! $request->ajax()) {
            return back()->with('success', $message);
        }

        return response()->json(['result' => 'success', 'action' => $action, 'message' => $message, 'data' => $guarantor, 'table' => '#guarantors_table']);
    }

    private function fail(Request $request, array $errors) {
        if ($request->ajax()) {
            return response()->json(['result' => 'error', 'message' => $errors]);
        }

        return back()->withErrors($errors)->withInput();
    }

    /** "+256772123456" from the dial code and however the number was typed (0772…, 772…, 256772…). */
    private function e164(string $countryCode, string $phone): string {
        $cc     = preg_replace('/\D/', '', $countryCode);
        $digits = preg_replace('/\D/', '', $phone);
        if ($cc !== '' && str_starts_with($digits, $cc) && strlen($digits) > 10) {
            $digits = substr($digits, strlen($cc));
        }

        return '+' . $cc . ltrim($digits, '0');
    }

    private function deleteDocument(?string $file): void {
        if ($file && is_file(public_path('uploads/media/' . $file))) {
            @unlink(public_path('uploads/media/' . $file));
        }
    }
}
