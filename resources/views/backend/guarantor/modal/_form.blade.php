@php
	/** @var \App\Models\Guarantor|null $guarantor */
	$guarantor = $guarantor ?? null;
	$type      = old('guarantor_type', $guarantor->guarantor_type ?? \App\Models\Guarantor::MEMBER);

	// Split a stored "+256772123456" back into dial code + local number for editing.
	$dialCode = old('country_code', '256');
	$localPhone = old('phone');
	if ($localPhone === null && $guarantor && $guarantor->isExternal() && $guarantor->phone) {
		$localPhone = $guarantor->phone;
		foreach (get_country_codes() as $c) {
			if (str_starts_with($guarantor->phone, '+' . $c['dial_code'])) {
				$dialCode   = $c['dial_code'];
				$localPhone = '0' . substr($guarantor->phone, strlen($c['dial_code']) + 1);
				break;
			}
		}
	}
@endphp

<div class="row px-2" id="guarantor-form">
	<div class="col-md-12">
		@if($loan)
			<input type="hidden" name="loan_id" value="{{ $loan->id }}">
			<div class="form-group">
				<label class="control-label">{{ _lang('Loan ID') }}</label>
				<input type="text" class="form-control" value="{{ $loan->loan_id }} ({{ $loan->borrower->name }})" readonly>
			</div>
		@else
			<div class="form-group">
				<label class="control-label">{{ _lang('Loan ID') }}</label>
				<select class="form-control auto-select select2" data-selected="{{ old('loan_id') }}" name="loan_id" required>
					<option value="">{{ _lang('Select One') }}</option>
					@foreach(\App\Models\Loan::where('status',0)->get() as $l)
					<option value="{{ $l->id }}">{{ $l->loan_id }} ({{ _lang('Applied Amount').': '.decimalPlace($l->applied_amount, currency($l->currency->name)) }})</option>
					@endforeach
				</select>
			</div>
		@endif
	</div>

	<div class="col-md-12">
		<div class="form-group">
			<label class="control-label d-block">{{ _lang('Guarantor Type') }}</label>
			<div class="custom-control custom-radio custom-control-inline">
				<input type="radio" id="gt_member" name="guarantor_type" value="member" class="custom-control-input" {{ $type === 'member' ? 'checked' : '' }}>
				<label class="custom-control-label" for="gt_member">{{ _lang('Member (pledges savings)') }}</label>
			</div>
			<div class="custom-control custom-radio custom-control-inline">
				<input type="radio" id="gt_external" name="guarantor_type" value="external" class="custom-control-input" {{ $type === 'external' ? 'checked' : '' }}>
				<label class="custom-control-label" for="gt_external">{{ _lang('Outside person (not a member)') }}</label>
			</div>
		</div>
	</div>

	{{-- Member guarantor: savings are blocked for the amount guaranteed. --}}
	<div class="col-md-12 guarantor-section" data-type="member">
		<div class="form-group">
			<label class="control-label">{{ _lang('Guarantor') }}</label>
			<select class="form-control auto-select select2" data-selected="{{ old('member_id', $guarantor->member_id ?? '') }}" id="member_id" name="member_id" required>
				<option value="">{{ _lang('Select One') }}</option>
				@foreach(\App\Models\Member::all() as $member)
				<option value="{{ $member->id }}" data-search="{{ member_search_text($member) }}">{{ $member->first_name.' '.$member->last_name }} ({{ $member->member_no }})</option>
				@endforeach
			</select>
		</div>
		<div class="form-group">
			<label class="control-label">{{ _lang('Account Number') }}</label>
			<select class="form-control select2 auto-select" data-selected="{{ old('savings_account_id', $guarantor->savings_account_id ?? '') }}" name="savings_account_id" id="savings_account_id" required>
				@if($guarantor && $guarantor->member_id)
					@foreach(\App\Models\SavingsAccount::where('member_id', $guarantor->member_id)->get() as $account)
					<option value="{{ $account->id }}">{{ $account->account_number }} ({{ $account->savings_type->name.' - '.$account->savings_type->currency->name }})</option>
					@endforeach
				@endif
			</select>
			<small class="text-muted">{{ _lang('The amount guaranteed is blocked on this savings account until the loan is closed.') }}</small>
		</div>
	</div>

	{{-- Outside guarantor: identity and contact details only, nothing is blocked. --}}
	<div class="col-md-12 guarantor-section" data-type="external">
		<div class="row">
			<div class="col-md-12">
				<div class="form-group">
					<label class="control-label">{{ _lang('Full Name') }}</label>
					<input type="text" class="form-control" name="name" value="{{ old('name', $guarantor->name ?? '') }}" required>
				</div>
			</div>
			<div class="col-md-6">
				<div class="form-group">
					<label class="control-label">{{ _lang('Phone Number') }}</label>
					<div class="input-group">
						<div class="input-group-prepend">
							<select class="form-control" name="country_code" style="max-width:110px" required>
								@foreach(get_country_codes() as $c)
								<option value="{{ $c['dial_code'] }}" {{ (string) $dialCode === (string) $c['dial_code'] ? 'selected' : '' }}>+{{ $c['dial_code'] }}</option>
								@endforeach
							</select>
						</div>
						<input type="text" class="form-control" name="phone" value="{{ $localPhone }}" placeholder="0772 123456" required>
					</div>
				</div>
			</div>
			<div class="col-md-6">
				<div class="form-group">
					<label class="control-label">{{ _lang('NIN') }}</label>
					<input type="text" class="form-control text-uppercase" name="nin" value="{{ old('nin', $guarantor->nin ?? '') }}" maxlength="14" placeholder="CM12345678ABCD" required>
				</div>
			</div>
			<div class="col-md-12">
				<div class="form-group">
					<label class="control-label">{{ _lang('Address') }}</label>
					<textarea class="form-control" name="address" rows="2" placeholder="{{ _lang('Village / Parish, Sub-county, District') }}" required>{{ old('address', $guarantor->address ?? '') }}</textarea>
				</div>
			</div>
			<div class="col-md-6">
				<div class="form-group">
					<label class="control-label">{{ _lang('Relationship to Borrower') }}</label>
					<input type="text" class="form-control" name="relationship" value="{{ old('relationship', $guarantor->relationship ?? '') }}" placeholder="{{ _lang('e.g. Brother, Employer, Friend') }}">
				</div>
			</div>
			<div class="col-md-6">
				<div class="form-group">
					<label class="control-label">{{ _lang('Occupation') }}</label>
					<input type="text" class="form-control" name="occupation" value="{{ old('occupation', $guarantor->occupation ?? '') }}">
				</div>
			</div>
			<div class="col-md-12">
				<div class="form-group">
					<label class="control-label">{{ _lang('National ID Copy') }} <small class="text-muted">({{ _lang('optional') }}, JPG / PNG / PDF)</small></label>
					<input type="file" class="form-control" name="id_document" accept=".jpg,.jpeg,.png,.pdf">
					@if($guarantor && $guarantor->id_document)
						<small><a href="{{ asset('uploads/media/' . $guarantor->id_document) }}" target="_blank">{{ _lang('View current ID copy') }}</a> &middot; {{ _lang('choose a file only to replace it') }}</small>
					@endif
				</div>
			</div>
		</div>
	</div>

	<div class="col-md-12">
		<div class="form-group">
			<label class="control-label">{{ _lang('Amount Guaranteed') }}</label>
			<input type="text" class="form-control float-field" name="amount" value="{{ old('amount', $guarantor->amount ?? '') }}" required>
		</div>
	</div>

	<div class="col-md-12 mt-2">
		<div class="form-group">
			<button type="submit" class="btn btn-primary"><i class="ti-check-box"></i>&nbsp;{{ $guarantor ? _lang('Update') : _lang('Submit') }}</button>
		</div>
	</div>
</div>

<script>
(function ($) {
	var $form = $('#guarantor-form');

	// Show the chosen type's fields; disable the other's so they aren't required or sent.
	function showType() {
		var type = $form.find('input[name=guarantor_type]:checked').val();
		$form.find('.guarantor-section').each(function () {
			var on = $(this).data('type') === type;
			$(this).toggleClass('d-none', !on).find('input, select, textarea').prop('disabled', !on);
		});
	}
	$form.on('change', 'input[name=guarantor_type]', showType);
	showType();

	$form.on('change', '#member_id', function () {
		var member_id = $(this).val();
		if (member_id == '') {
			return;
		}
		$.ajax({
			url: "{{ url('admin/savings_accounts/get_account_by_member_id/') }}/" + member_id,
			success: function (data) {
				var $accounts = $form.find('#savings_account_id').html('');
				$.each(data['accounts'], function (i, account) {
					$accounts.append(`<option value="${account.id}">${account.account_number} (${account.savings_type.name} - ${account.savings_type.currency.name})</option>`);
				});
			}
		});
	});
})(jQuery);
</script>
