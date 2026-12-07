{{-- The loan's write-offs: the one in force (with recoveries) and any reversed ones. --}}
@if($writeOffs->isNotEmpty())
@php $cur = currency($loan->currency->name); @endphp
@foreach($writeOffs as $writeOff)
@if(! $writeOff->isReversed())
@php
   $recovered = $writeOff->recovered;
   $blocker   = \App\Services\LoanWriteOffService::reverseBlocker($writeOff, $loan);
@endphp
<div class="card border-dark mt-4 mb-0">
   <div class="card-header bg-dark text-white d-flex align-items-center py-2">
      <span><i class="fas fa-file-excel mr-1"></i>{{ _lang('Written off on') }} {{ $writeOff->written_off_on->format(get_date_format()) }}</span>
      <small class="ml-auto">{{ _lang('By') }} {{ $writeOff->created_by->name ?? '-' }}</small>
   </div>
   <div class="card-body py-3">
      <div class="row text-center">
         <div class="col-6 col-md-3 mb-2">
            <div class="text-muted small">{{ _lang('Paid from 30% reserve') }}</div>
            <div class="font-weight-bold">{{ decimalPlace($writeOff->reserve_applied, $cur) }}</div>
         </div>
         <div class="col-6 col-md-3 mb-2">
            <div class="text-muted small">{{ _lang('Written off') }}</div>
            <div class="font-weight-bold text-danger">{{ decimalPlace($writeOff->amount, $cur) }}</div>
         </div>
         <div class="col-6 col-md-3 mb-2">
            <div class="text-muted small">{{ _lang('Recovered since') }}</div>
            <div class="font-weight-bold text-success">{{ decimalPlace($recovered, $cur) }}</div>
         </div>
         <div class="col-6 col-md-3 mb-2">
            <div class="text-muted small">{{ _lang('Still to recover') }}</div>
            <div class="font-weight-bold">{{ decimalPlace($writeOff->outstanding, $cur) }}</div>
         </div>
      </div>
      <p class="small mb-2">
         <span class="text-muted">{{ _lang('Written off') }}:</span>
         {{ _lang('principal') }} {{ decimalPlace($writeOff->principal, $cur) }},
         {{ _lang('interest') }} {{ decimalPlace($writeOff->interest, $cur) }},
         {{ _lang('penalty') }} {{ decimalPlace($writeOff->penalty, $cur) }}.
         {{ _lang('Late penalty stopped from the day after.') }}
      </p>
      <p class="small mb-0"><span class="text-muted">{{ _lang('Reason') }}:</span> {{ $writeOff->reason }}</p>

      @if(auth()->user()->isSuperAdmin() && $loan->status == \App\Models\Loan::WRITTEN_OFF)
      <hr class="my-2">
      @if($blocker)
      <small class="text-muted">{{ $blocker }}</small>
      @else
      <a class="small text-danger" data-toggle="collapse" href="#reverse-write-off-{{ $writeOff->id }}"><i class="fas fa-undo mr-1"></i>{{ _lang('Reverse Write-Off') }}</a>
      <form method="post" action="{{ route('loan_write_offs.reverse', $writeOff->id) }}" class="collapse mt-2" id="reverse-write-off-{{ $writeOff->id }}"
         onsubmit="return confirm('{{ _lang('Reverse this write-off? The loan becomes active again, the reserve goes back to savings and penalty counts for the days since.') }}');">
         @csrf
         <small class="d-block text-muted mb-1">{{ _lang('For a write-off made by mistake. The loan is put back exactly as before: the reserve payment is undone and late penalty counts for the days since.') }}</small>
         <div class="input-group input-group-sm" style="max-width: 520px;">
            <input type="text" name="reversal_reason" class="form-control" maxlength="1000" required placeholder="{{ _lang('Why it is being reversed') }}">
            <div class="input-group-append"><button type="submit" class="btn btn-outline-danger">{{ _lang('Reverse') }}</button></div>
         </div>
      </form>
      @endif
      @endif
   </div>
</div>
@else
<div class="alert alert-light border small mt-4 mb-0">
   <i class="fas fa-undo mr-1"></i>{{ _lang('Written off on') }} {{ $writeOff->written_off_on->format(get_date_format()) }} ({{ decimalPlace($writeOff->amount, $cur) }}) {{ _lang('by') }} {{ $writeOff->created_by->name ?? '-' }},
   {{ _lang('reversed') }} {{ $writeOff->reversed_at->format(get_date_format()) }} {{ _lang('by') }} {{ $writeOff->reversed_by_user->name ?? '-' }}: {{ $writeOff->reversal_reason }}
</div>
@endif
@endforeach
@endif
