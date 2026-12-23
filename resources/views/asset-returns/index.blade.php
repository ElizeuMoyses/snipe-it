@extends('layouts/default')

@section('title')
    {{ trans($portal ? 'asset_returns.mine' : 'asset_returns.title') }}
    @parent
@stop

@section('header_right')
    @if ($backUrl)
        <a class="btn btn-default" href="{{ $backUrl }}">{{ trans('asset_returns.back') }}</a>
    @endif
@endsection

@section('content')
    <div class="row">
        <div class="col-md-12">
            <div class="box box-default">
                @if ($context)
                    <div class="box-header with-border">
                        <h2 class="box-title">{{ $context }}</h2>
                    </div>
                @endif

                <div class="box-body">
                    @if (! $portal)
                        <p>{{ trans('asset_returns.management_help') }}</p>
                    @endif

                    @if ($receipts->isEmpty())
                        <p class="text-muted">{{ trans('asset_returns.empty') }}</p>
                    @else
                        <div class="table-responsive">
                            <table class="table table-striped">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ trans('asset_returns.protocol') }}</th>
                                        <th scope="col">{{ trans('asset_returns.effective_at') }}</th>
                                        <th scope="col">{{ trans('general.asset') }}</th>
                                        @if ($showEmployee)
                                            <th scope="col">{{ trans('asset_returns.employee') }}</th>
                                        @endif
                                        <th scope="col">{{ trans('asset_returns.reason') }}</th>
                                        <th scope="col">{{ trans('asset_returns.physical_receipt') }}</th>
                                        <th scope="col">{{ trans('asset_returns.pdf') }}</th>
                                        <th scope="col">{{ trans('general.action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($receipts as $receipt)
                                        @php
                                            $snapshot = $receipt->snapshot;
                                            $status = $documentStatuses[$receipt->id];
                                            $statusClass = match ($status) {
                                                'ready' => 'success',
                                                'failed', 'unavailable' => 'danger',
                                                default => 'default',
                                            };
                                        @endphp
                                        <tr>
                                            <th scope="row">{{ $receipt->protocol }}</th>
                                            <td>
                                                <time datetime="{{ $receipt->effective_at->toIso8601String() }}">
                                                    @if (str_starts_with(app()->getLocale(), 'pt'))
                                                        {{ $receipt->effective_at->format(($snapshot['date_only'] ?? false) ? 'd/m/Y' : 'd/m/Y H:i') }}
                                                    @else
                                                        {{ Helper::getFormattedDateObject($receipt->effective_at, ($snapshot['date_only'] ?? false) ? 'date' : 'datetime', false) }}
                                                    @endif
                                                </time>
                                            </td>
                                            <td>
                                                <strong>{{ $snapshot['asset_tag'] }}</strong>
                                                @if ($snapshot['asset_name'] ?? $snapshot['model'] ?? null)
                                                    <br>{{ $snapshot['asset_name'] ?? $snapshot['model'] }}
                                                @endif
                                            </td>
                                            @if ($showEmployee)
                                                <td>{{ $snapshot['employee'] }}</td>
                                            @endif
                                            <td>{{ $snapshot['reason_label'] }}</td>
                                            <td>{{ trans($receipt->physically_received ? 'asset_returns.received' : 'asset_returns.receipt_unconfirmed') }}</td>
                                            <td>
                                                <span class="label label-{{ $statusClass }}">
                                                    {{ trans('asset_returns.status.'.$status) }}
                                                </span>
                                            </td>
                                            <td>
                                                @if ($status === 'ready')
                                                    <a class="btn btn-default btn-xs"
                                                       href="{{ route($portal ? 'account.return-receipts.show' : 'asset-returns.show', $receipt) }}"
                                                       target="_blank" rel="noopener noreferrer">{{ trans('asset_returns.open_pdf') }}</a>
                                                    <a class="btn btn-default btn-xs"
                                                       href="{{ route($portal ? 'account.return-receipts.download' : 'asset-returns.download', $receipt) }}">{{ trans('asset_returns.download_pdf') }}</a>
                                                @elseif (! $portal)
                                                    @if ($status === 'unavailable')
                                                        {{ trans('asset_returns.backup_required') }}
                                                    @else
                                                        <form method="POST" action="{{ route('asset-returns.retry', $receipt) }}">
                                                            @csrf
                                                            <button class="btn btn-default btn-xs" type="submit">
                                                                {{ trans('asset_returns.retry') }}
                                                            </button>
                                                        </form>
                                                    @endif
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif

                    {{ $receipts->links() }}
                </div>
            </div>
        </div>
    </div>
@stop
