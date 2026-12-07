<form method="post" class="ajax-submit" autocomplete="off" action="{{ route('account_fees.store', $member->id) }}">
	@csrf
	<div class="row px-2">
		<div class="col-md-12">
			<p class="mb-3">
				{{ _lang('Member') }}: <strong>{{ $member->first_name.' '.$member->last_name }}</strong> ({{ $member->member_no }})<br>
				<small class="text-muted">{{ _lang('Use this when the client paid the fee in cash. A fee taken from a loan payout is recorded when the loan is approved.') }}</small>
			</p>
		</div>
		<div class="col-md-6">
			<div class="form-group">
				<label class="control-label">{{ _lang('Amount') }}</label>
				<input type="text" class="form-control float-field" name="amount" value="{{ old('amount', $amount) }}" required>
			</div>
		</div>
		<div class="col-md-6">
			<div class="form-group">
				<label class="control-label">{{ _lang('Date Paid') }}</label>
				<input type="text" class="form-control datepicker" name="paid_on" value="{{ old('paid_on', date('Y-m-d')) }}" readonly required>
			</div>
		</div>
		<div class="col-md-12">
			<div class="form-group">
				<label class="control-label">{{ _lang('Note') }}</label>
				<input type="text" class="form-control" name="note" value="{{ old('note') }}" placeholder="{{ _lang('Optional, e.g. receipt number') }}">
			</div>
		</div>
		<div class="col-md-12">
			<div class="form-group">
				<button type="submit" class="btn btn-primary"><i class="ti-check-box mr-1"></i>{{ _lang('Save') }}</button>
			</div>
		</div>
	</div>
</form>
