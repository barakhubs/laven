@extends('layouts.app')

@section('content')
<div class="row">
	<div class="{{ $alert_col }}">
		<div class="card">
			<div class="card-header text-center">
				<span class="panel-title">{{ _lang('Confirm Loan Approval') }}</span>
			</div>
			<div class="card-body">
				<form method="post" class="validate" autocomplete="off" action="{{ route('loans.approve', $loan->id) }}">
					@csrf
					<div class="row">
						<div class="col-lg-12">
							<table class="table table-bordered">
								<tr>
									<td>{{ _lang("Loan ID") }}</td>
									<td>{{ $loan->loan_id }}</td>
								</tr>
								<tr>
									<td>{{ _lang("Loan Type") }}</td>
									<td>{{ $loan->loan_product->name }}</td>
								</tr>
								<tr>
									<td>{{ _lang("Borrower") }}</td>
									<td>{!! member_link($loan->borrower) !!}</td>
								</tr>
								<tr>
									<td>{{ _lang("Member No") }}</td>
									<td>{!! member_link($loan->borrower, $loan->borrower->member_no) !!}</td>
								</tr>
								<tr>
									<td>{{ _lang("Status") }}</td>
									<td>
									@if($loan->status == 0)
									{!! xss_clean(show_status(_lang('Pending'), 'warning')) !!}
									@elseif($loan->status == 1)
									{!! xss_clean(show_status(_lang('Approved'), 'success')) !!}
									@elseif($loan->status == 2)
									{!! xss_clean(show_status(_lang('Completed'), 'info')) !!}
									@elseif($loan->status == 3)
									{!! xss_clean(show_status(_lang('Cancelled'), 'danger')) !!}
									@endif
									</td>
								</tr>
								<tr>
									<td>{{ _lang("First Payment Date") }}</td>
									<td>{{ $loan->first_payment_date }}</td>
								</tr>
								<tr>
									<td>{{ _lang("Release Date") }}</td>
									<td>
									{{ $loan->release_date != '' ? $loan->release_date : '' }}
									</td>
								</tr>
								<tr>
									<td>{{ _lang("Applied Amount") }}</td>
									<td>
									{{ decimalPlace($loan->applied_amount, currency($loan->currency->name)) }}
									</td>
								</tr>
								@if($reserveAmount > 0)
								<tr>
									<td>{{ _lang("Less: 30% Reserve (to savings)") }}</td>
									<td>- {{ decimalPlace($reserveAmount, currency($loan->currency->name)) }}</td>
								</tr>
								@endif
								@if($fees['application'] > 0)
								<tr>
									<td>{{ _lang("Less: Application Fee") }}</td>
									<td>- {{ decimalPlace($fees['application'], currency($loan->currency->name)) }}</td>
								</tr>
								@endif
								@if($fees['processing'] > 0)
								<tr>
									<td>{{ _lang("Less: Processing Fee") }}</td>
									<td>- {{ decimalPlace($fees['processing'], currency($loan->currency->name)) }}</td>
								</tr>
								@endif
								@if($accountFeeDue > 0)
								<tr id="account_fee_row" class="d-none">
									<td>{{ _lang("Less: Account Creation Fee") }}</td>
									<td>- {{ decimalPlace($accountFeeDue, currency($loan->currency->name)) }}</td>
								</tr>
								@endif
								<tr>
									<td><b>{{ _lang("Amount Paid Out to Client") }}</b></td>
									<td><b id="payout_amount">{{ decimalPlace($disbursedAmount, currency($loan->currency->name)) }}</b></td>
								</tr>
								<tr>
									<td>{{ _lang("Account Creation Fee") }}</td>
									<td>
									@if($accountFeePaid)
										<span class="badge badge-success">{{ _lang('Paid') }}</span>
										{{ decimalPlace($accountFeePaid->amount, currency($loan->currency->name)) }} &middot; {{ $accountFeePaid->paid_on->format(get_date_format()) }} &middot; {{ $accountFeePaid->method_label }}
									@elseif($accountFeeDue > 0)
										<span class="badge badge-danger">{{ _lang('Not paid') }}</span>
										{{ decimalPlace($accountFeeDue, currency($loan->currency->name)) }} {{ _lang('must be paid before this loan is given out') }}
									@else
										<span class="text-muted">{{ _lang('Not required') }}</span>
									@endif
									</td>
								</tr>
								<tr>
									<td>{{ _lang("Late Payment Penalties") }}</td>
									<td>{{ $loan->late_payment_penalties }} %</td>
								</tr>
							</table>
						</div>

						@if($accountFeeDue > 0)
						<div class="col-lg-12">
							<div class="form-group">
								<label class="control-label">{{ _lang('How is the account creation fee paid?') }}</label>
								<div class="custom-control custom-radio">
									<input type="radio" class="custom-control-input" id="account_fee_cash" name="account_fee_method" value="cash" {{ old('account_fee_method') == 'cash' ? 'checked' : '' }} required>
									<label class="custom-control-label" for="account_fee_cash">{{ _lang('Client paid it in cash') }}</label>
								</div>
								<div class="custom-control custom-radio">
									<input type="radio" class="custom-control-input" id="account_fee_deduct" name="account_fee_method" value="deduct" {{ old('account_fee_method') == 'deduct' ? 'checked' : '' }}>
									<label class="custom-control-label" for="account_fee_deduct">{{ _lang('Deduct it from the payout') }} ({{ decimalPlace($disbursedAmount - $accountFeeDue, currency($loan->currency->name)) }} {{ _lang('paid out') }})</label>
								</div>
							</div>
						</div>
						@endif

						<div class="col-lg-12">
							<div class="form-group">
								<label class="control-label">{{ _lang('Credit Account') }}</label>
								<select class="form-control auto-select" data-selected="{{ old('account_id', 'cash') }}" name="account_id" id="account_id" required>
									<option value="cash">{{ _lang('Cash Handover') }}</option>
									@foreach($accounts as $account)
									<option value="{{ $account->id }}">{{ $account->account_number }} ({{ $account->savings_type->name.' - '.$account->savings_type->currency->name }})</option>
									@endforeach
								</select>
							</div>
						</div>

						<div class="col-lg-12 mt-2">
							<div class="form-group">
								<button type="submit" class="btn btn-primary"><i class="fas fa-check-circle mr-1"></i>{{ _lang('Confirm') }}</button>
								<a href="" class="btn btn-danger"><i class="fas fa-undo mr-1"></i>{{ _lang('Back') }}</a>
							</div>
						</div>
					</div>
				</form>
			</div>
		</div>
	</div>
</div>
@endsection

@if($accountFeeDue > 0)
@section('js-script')
<script>
(function ($) {
	var full = @json(decimalPlace($disbursedAmount, currency($loan->currency->name)));
	var less = @json(decimalPlace($disbursedAmount - $accountFeeDue, currency($loan->currency->name)));
	function refresh() {
		var deduct = $('#account_fee_deduct').is(':checked');
		$('#account_fee_row').toggleClass('d-none', !deduct);
		$('#payout_amount').text(deduct ? less : full);
	}
	$(document).on('change', 'input[name=account_fee_method]', refresh);
	refresh();
})(jQuery);
</script>
@endsection
@endif
