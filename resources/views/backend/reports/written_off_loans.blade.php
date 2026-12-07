@extends('layouts.app')

@section('content')
@php $date_format = get_date_format(); @endphp
<div class="row">
	<div class="col-12">
		<div class="card">
			<div class="card-header d-flex align-items-center">
				<span class="panel-title"><i class="fas fa-file-excel mr-1"></i>{{ _lang('Written-Off Loans') }}</span>
			</div>
			<div class="card-body">
				<form method="get" action="{{ route('reports.written_off_loans') }}" class="mb-4" autocomplete="off">
					<div class="row align-items-end">
						<div class="col-md-3">
							<div class="form-group mb-2">
								<label class="control-label">{{ _lang('Written off from') }}</label>
								<input type="date" class="form-control" name="date1" value="{{ $from }}">
							</div>
						</div>
						<div class="col-md-3">
							<div class="form-group mb-2">
								<label class="control-label">{{ _lang('To') }}</label>
								<input type="date" class="form-control" name="date2" value="{{ $to }}">
							</div>
						</div>
						<div class="col-md-3">
							<div class="form-group mb-2">
								<label class="control-label">{{ _lang('Totals by') }}</label>
								<select class="form-control" name="group">
									<option value="officer" {{ $groupBy === 'officer' ? 'selected' : '' }}>{{ _lang('Loan officer') }}</option>
									<option value="branch" {{ $groupBy === 'branch' ? 'selected' : '' }}>{{ _lang('Branch') }}</option>
								</select>
							</div>
						</div>
						<div class="col-md-3">
							<button type="submit" class="btn btn-primary btn-block mb-2"><i class="fas fa-filter mr-1"></i>{{ _lang('Show') }}</button>
						</div>
					</div>
				</form>

				@if($rows->isEmpty())
				<div class="text-center text-muted py-5">
					<i class="fas fa-check-circle fa-2x mb-2 text-success"></i>
					<p class="mb-0">{{ _lang('No loans have been written off') }}{{ $from || $to ? ' ' . _lang('in this period') : '' }}.</p>
				</div>
				@else

				@foreach($byCurrency as $currencyName => $t)
				@php $cur = currency($currencyName); @endphp
				<div class="row mb-2">
					<div class="col-6 col-md-3 mb-2">
						<div class="border rounded p-3 h-100">
							<div class="text-muted small text-uppercase">{{ _lang('Loans written off') }}</div>
							<div class="h4 mb-0">{{ $t['count'] }}</div>
						</div>
					</div>
					<div class="col-6 col-md-3 mb-2">
						<div class="border border-danger rounded p-3 h-100">
							<div class="text-danger small text-uppercase">{{ _lang('Written off') }}</div>
							<div class="h4 mb-0 text-danger">{{ decimalPlace($t['amount'], $cur) }}</div>
							<small class="text-muted">{{ _lang('after') }} {{ decimalPlace($t['reserve'], $cur) }} {{ _lang('from reserves') }}</small>
						</div>
					</div>
					<div class="col-6 col-md-3 mb-2">
						<div class="border border-success rounded p-3 h-100">
							<div class="text-success small text-uppercase">{{ _lang('Recovered') }}</div>
							<div class="h4 mb-0 text-success">{{ decimalPlace($t['recovered'], $cur) }}</div>
							<small class="text-muted">{{ $t['amount'] > 0 ? round($t['recovered'] / $t['amount'] * 100, 1) : 0 }}% {{ _lang('recovery rate') }}</small>
						</div>
					</div>
					<div class="col-6 col-md-3 mb-2">
						<div class="border rounded p-3 h-100">
							<div class="text-muted small text-uppercase">{{ _lang('Still to recover') }}</div>
							<div class="h4 mb-0">{{ decimalPlace($t['outstanding'], $cur) }}</div>
						</div>
					</div>
				</div>
				@endforeach

				<h6 class="mt-3">{{ $groupBy === 'branch' ? _lang('By branch') : _lang('By loan officer') }}</h6>
				<div class="table-responsive">
					<table class="table table-bordered table-sm">
						<thead>
							<tr>
								<th>{{ $groupBy === 'branch' ? _lang('Branch') : _lang('Loan officer') }}</th>
								<th class="text-right">{{ _lang('Loans') }}</th>
								<th class="text-right">{{ _lang('Written off') }}</th>
								<th class="text-right">{{ _lang('Recovered') }}</th>
								<th class="text-right">{{ _lang('Recovery rate') }}</th>
							</tr>
						</thead>
						<tbody>
							@foreach($groups as $g)
							<tr>
								<td>{{ $g['name'] }}</td>
								<td class="text-right">{{ $g['count'] }}</td>
								<td class="text-right">{{ decimalPlace($g['amount'], currency($g['currency'])) }}</td>
								<td class="text-right">{{ decimalPlace($g['recovered'], currency($g['currency'])) }}</td>
								<td class="text-right">{{ $g['amount'] > 0 ? round($g['recovered'] / $g['amount'] * 100, 1) : 0 }}%</td>
							</tr>
							@endforeach
						</tbody>
					</table>
				</div>

				<h6 class="mt-3">{{ _lang('Loans') }}</h6>
				<div class="table-responsive">
					<table class="table table-bordered report-table">
						<thead>
							<tr>
								<th>{{ _lang('Written off') }}</th>
								<th>{{ _lang('Loan ID') }}</th>
								<th>{{ _lang('Member') }}</th>
								<th>{{ _lang('Officer') }}</th>
								<th class="text-right">{{ _lang('From reserve') }}</th>
								<th class="text-right">{{ _lang('Written off') }}</th>
								<th class="text-right">{{ _lang('Recovered') }}</th>
								<th class="text-right">{{ _lang('Still to recover') }}</th>
								<th>{{ _lang('Last recovery') }}</th>
								<th>{{ _lang('Reason') }}</th>
								<th>{{ _lang('By') }}</th>
							</tr>
						</thead>
						<tbody>
							@foreach($rows as $r)
							@php $w = $r['write_off']; $cur = currency($r['loan']->currency->name); @endphp
							<tr>
								<td class="text-nowrap">{{ $w->written_off_on->format($date_format) }}</td>
								<td class="text-nowrap">
									<a href="{{ route('loans.show', $r['loan']->id) }}" target="_blank">{{ $r['loan']->loan_id }}</a>
									@if($r['loan']->status == 2)<br><span class="badge badge-success">{{ _lang('Fully recovered') }}</span>@endif
								</td>
								<td data-search="{{ member_search_text($r['loan']->borrower) }}"><a href="{{ route('members.show', $r['loan']->borrower_id) }}" target="_blank">{{ $r['loan']->borrower->name }}</a></td>
								<td>{{ $r['loan']->borrower->loan_officer->name ?? '-' }}</td>
								<td class="text-right">{{ decimalPlace($w->reserve_applied, $cur) }}</td>
								<td class="text-right text-danger">{{ decimalPlace($w->amount, $cur) }}</td>
								<td class="text-right text-success">{{ decimalPlace($r['recovered'], $cur) }}</td>
								<td class="text-right">{{ decimalPlace($r['outstanding'], $cur) }}</td>
								<td class="text-nowrap">{{ $r['last_paid'] ? \Carbon\Carbon::parse($r['last_paid'])->format($date_format) : '-' }}</td>
								<td>{{ $w->reason }}</td>
								<td>{{ $w->created_by->name ?? '-' }}</td>
							</tr>
							@endforeach
						</tbody>
					</table>
				</div>
				@endif
			</div>
		</div>
	</div>
</div>
@endsection
