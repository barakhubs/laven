@extends('layouts.app')

@section('content')
@php $cur = currency($loan->currency->name); @endphp
<div class="row">
	<div class="col-lg-10 offset-lg-1">
		<div class="card">
			<div class="card-header d-flex justify-content-between align-items-center">
				<span class="panel-title"><i class="fas fa-file-excel text-danger mr-1"></i>{{ _lang('Write Off Loan') }}</span>
				<a class="btn btn-secondary btn-xs" href="{{ route('loans.show', $loan->id) }}"><i class="fas fa-arrow-left mr-1"></i>{{ _lang('Back to Loan') }}</a>
			</div>
			<div class="card-body">
				<p class="mb-3">
					<strong>{{ $loan->loan_id }}</strong> &mdash; <a href="{{ route('members.show', $loan->borrower_id) }}">{{ $loan->borrower->name }}</a>
					<br><small class="text-muted">{{ $loan->loan_product->name }} &middot; {{ _lang('Applied Amount') }} {{ decimalPlace($loan->applied_amount, $cur) }} &middot; {{ _lang('Release Date') }} {{ $loan->release_date }}</small>
				</p>

				<div class="alert alert-warning small mb-4">
					<i class="fas fa-info-circle mr-1"></i>
					{{ _lang('Writing off means the business no longer counts this loan as money it expects back. The client still owes it.') }}
					{{ _lang('The 30% reserve is used first. Late penalty stops from tomorrow. The loan leaves the active loans, due lists, reminders and portfolio-at-risk figures.') }}
					{{ _lang('Any payment taken later is recorded as a recovery. If nothing has been recovered yet, the write-off can be reversed.') }}
				</div>

				@if($error)
				<div class="alert alert-danger">{{ $error }}</div>
				@endif

				@if($plan)
				<div class="row">
					<div class="col-md-4 mb-3">
						<div class="border rounded p-3 h-100">
							<div class="text-muted small text-uppercase">{{ _lang('Owed today') }}</div>
							<div class="h4 mb-0">{{ decimalPlace($plan['owed']['total'], $cur) }}</div>
							<small class="text-muted">{{ $plan['installments'] }} {{ _lang('unpaid installments') }}, {{ $plan['overdue_count'] }} {{ _lang('overdue') }}@if($plan['days_late']) ({{ _lang('oldest') }} {{ $plan['days_late'] }} {{ _lang('days late') }})@endif</small>
						</div>
					</div>
					<div class="col-md-4 mb-3">
						<div class="border rounded p-3 h-100">
							<div class="text-muted small text-uppercase">{{ _lang('Paid from 30% reserve') }}</div>
							<div class="h4 mb-0 text-success">{{ decimalPlace($plan['reserve']['applied'], $cur) }}</div>
							<small class="text-muted">
								@if(! $plan['reserve']['required'])
								{{ _lang('This loan product has no reserve.') }}
								@elseif($plan['reserve']['applied'] + 0.005 < $plan['reserve']['remaining'])
								{{ _lang('Reserve set aside') }} {{ decimalPlace($plan['reserve']['remaining'], $cur) }}, {{ _lang('but the savings account only holds') }} {{ decimalPlace($plan['reserve']['available'], $cur) }}.
								@else
								{{ _lang('Taken from the linked savings account.') }}
								@endif
							</small>
						</div>
					</div>
					<div class="col-md-4 mb-3">
						<div class="border border-danger rounded p-3 h-100">
							<div class="text-danger small text-uppercase">{{ _lang('To write off') }}</div>
							<div class="h4 mb-0 text-danger">{{ decimalPlace($plan['written_off']['total'], $cur) }}</div>
							<small class="text-muted">{{ _lang('Still owed by the client after this.') }}</small>
						</div>
					</div>
				</div>

				<div class="table-responsive">
					<table class="table table-bordered table-sm">
						<thead>
							<tr>
								<th></th>
								<th class="text-right">{{ _lang('Owed today') }}</th>
								<th class="text-right">{{ _lang('Paid from reserve') }}</th>
								<th class="text-right">{{ _lang('Written off') }}</th>
							</tr>
						</thead>
						<tbody>
							<tr>
								<td>{{ _lang('Principal') }}</td>
								<td class="text-right">{{ decimalPlace($plan['owed']['principal'], $cur) }}</td>
								<td class="text-right">{{ decimalPlace($plan['reserve']['covered']['principal'], $cur) }}</td>
								<td class="text-right">{{ decimalPlace($plan['written_off']['principal'], $cur) }}</td>
							</tr>
							<tr>
								<td>
									{{ _lang('Interest') }}
									@if($plan['interest_not_due'] > 0)
									<br><small class="text-muted">{{ _lang('incl.') }} {{ decimalPlace($plan['interest_not_due'], $cur) }} {{ _lang('on installments not yet due') }}</small>
									@endif
								</td>
								<td class="text-right">{{ decimalPlace($plan['owed']['interest'], $cur) }}</td>
								<td class="text-right">{{ decimalPlace($plan['reserve']['covered']['interest'], $cur) }}</td>
								<td class="text-right">{{ decimalPlace($plan['written_off']['interest'], $cur) }}</td>
							</tr>
							<tr>
								<td>{{ _lang('Late penalty') }} <br><small class="text-muted">{{ _lang('stops growing from tomorrow') }}</small></td>
								<td class="text-right">{{ decimalPlace($plan['owed']['penalty'], $cur) }}</td>
								<td class="text-right">{{ decimalPlace($plan['reserve']['covered']['penalty'], $cur) }}</td>
								<td class="text-right">{{ decimalPlace($plan['written_off']['penalty'], $cur) }}</td>
							</tr>
						</tbody>
						<tfoot>
							<tr>
								<th>{{ _lang('Total') }}</th>
								<th class="text-right">{{ decimalPlace($plan['owed']['total'], $cur) }}</th>
								<th class="text-right text-success">{{ decimalPlace($plan['reserve']['applied'], $cur) }}</th>
								<th class="text-right text-danger">{{ decimalPlace($plan['written_off']['total'], $cur) }}</th>
							</tr>
						</tfoot>
					</table>
				</div>
				@if($plan['reserve']['applied'] > 0)
				<p class="small text-muted mt-n2">{{ _lang('Like any payment, the reserve goes to the oldest installment first: its penalty, then interest, then principal.') }}</p>
				@endif

				<div class="row mt-3">
					<div class="col-md-6 mb-3">
						<h6 class="mb-2"><i class="fas fa-user-shield mr-1"></i>{{ _lang('Guarantors') }}</h6>
						@if($plan['guarantors']->isEmpty())
						<div class="text-muted small border rounded p-2">{{ _lang('No guarantors on this loan.') }}</div>
						@else
						<table class="table table-sm table-bordered mb-0">
							<thead><tr><th>{{ _lang('Name') }}</th><th>{{ _lang('Phone') }}</th><th class="text-right">{{ _lang('Guaranteed') }}</th></tr></thead>
							<tbody>
								@foreach($plan['guarantors'] as $g)
								<tr>
									<td>
										@if(! $g->isExternal() && $g->member_id)
										<a href="{{ route('members.show', $g->member_id) }}">{{ $g->display_name }}</a>
										@else
										{{ $g->display_name }} <span class="badge badge-light border">{{ _lang('External') }}</span>
										@endif
										@if($g->savingsAccount && $g->savingsAccount->id)<br><small class="text-muted">{{ _lang('Account') }} {{ $g->savingsAccount->account_number }}</small>@endif
									</td>
									<td>{{ $g->display_phone ?? '-' }}</td>
									<td class="text-right">{{ decimalPlace($g->amount, $cur) }}</td>
								</tr>
								@endforeach
							</tbody>
						</table>
						<small class="text-muted">{{ _lang('Guaranteed savings stay blocked while the loan is written off.') }}</small>
						@endif
					</div>
					<div class="col-md-6 mb-3">
						<h6 class="mb-2"><i class="fas fa-history mr-1"></i>{{ _lang('Last payment') }}</h6>
						<div class="border rounded p-2 small">
							@if($plan['last_payment'])
							{{ decimalPlace($plan['last_payment']->total_amount, $cur) }} {{ _lang('on') }} {{ $plan['last_payment']->paid_at }}
							@else
							{{ _lang('The client has never made a payment on this loan.') }}
							@endif
						</div>
					</div>
				</div>

				<form method="post" action="{{ route('loan_write_offs.store', $loan->id) }}" class="mt-2" onsubmit="return confirm('{{ _lang('Write off this loan?') }}');">
					{{ csrf_field() }}
					<div class="form-group">
						<label class="control-label">{{ _lang('Reason') }}</label>
						<textarea class="form-control" name="reason" rows="3" maxlength="1000" required placeholder="{{ _lang('e.g. client left the country, business closed, all collection efforts failed') }}">{{ old('reason') }}</textarea>
					</div>
					<div class="form-group">
						<div class="custom-control custom-checkbox">
							<input type="checkbox" class="custom-control-input" id="confirm" name="confirm" value="1" required>
							<label class="custom-control-label" for="confirm">
								{{ _lang('I confirm writing off') }} <strong>{{ decimalPlace($plan['written_off']['total'], $cur) }}</strong>@if($plan['reserve']['applied'] > 0) {{ _lang('after taking') }} <strong>{{ decimalPlace($plan['reserve']['applied'], $cur) }}</strong> {{ _lang('from the 30% reserve') }}@endif.
							</label>
						</div>
					</div>
					<button type="submit" class="btn btn-danger btn-block"><i class="fas fa-file-excel mr-1"></i>{{ _lang('Write Off Loan') }}</button>
				</form>
				@endif
			</div>
		</div>
	</div>
</div>
@endsection
