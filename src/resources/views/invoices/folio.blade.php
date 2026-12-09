<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Tax Invoice · {{ $folio->folio_number }}</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; color: #1e293b; margin: 0; padding: 32px; background: #f8fafc; }
        .sheet { max-width: 800px; margin: 0 auto; background: #fff; padding: 40px; border: 1px solid #e2e8f0; border-radius: 8px; }
        .header { display: flex; justify-content: space-between; border-bottom: 2px solid #0f2942; padding-bottom: 16px; margin-bottom: 24px; }
        .brand { font-size: 22px; font-weight: 800; color: #0f2942; }
        .meta { text-align: right; font-size: 13px; color: #475569; }
        .grid { display: flex; justify-content: space-between; margin-bottom: 24px; font-size: 13px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; margin-bottom: 24px; }
        th { background: #f1f5f9; text-align: left; padding: 10px; border-bottom: 1px solid #cbd5e1; }
        td { padding: 10px; border-bottom: 1px solid #e2e8f0; }
        .right { text-align: right; }
        .totals { width: 300px; margin-left: auto; font-size: 14px; }
        .totals div { display: flex; justify-content: space-between; padding: 6px 0; }
        .totals .grand { font-weight: 800; font-size: 16px; border-top: 2px solid #0f2942; padding-top: 10px; margin-top: 6px; }
        .actions { max-width: 800px; margin: 0 auto 16px; text-align: right; }
        .btn { background: #0f2942; color: #fff; border: none; padding: 10px 18px; border-radius: 6px; font-weight: 600; cursor: pointer; }
        @media print {
            body { background: #fff; padding: 0; }
            .sheet { border: none; padding: 0; }
            .actions { display: none; }
        }
    </style>
</head>
<body>
    <div class="actions">
        <button class="btn" onclick="window.print()">Print / Save as PDF</button>
    </div>
    <div class="sheet">
        <div class="header">
            <div>
                <div class="brand">{{ $property->name }}</div>
                <div style="font-size: 12px; color: #64748b; margin-top: 4px;">Property Code: {{ $property->code }} · {{ $property->timezone }}</div>
            </div>
            <div class="meta">
                <div style="font-size: 16px; font-weight: 700; color: #0f2942;">TAX INVOICE / FOLIO</div>
                <div>Folio #: <strong>{{ $folio->folio_number }}</strong></div>
                <div>Status: <strong>{{ strtoupper($folio->status) }}</strong></div>
                <div>Date: {{ now()->toDateString() }}</div>
            </div>
        </div>

        <div class="grid">
            <div>
                <div style="color: #64748b; font-size: 11px; text-transform: uppercase;">Billed To</div>
                <div style="font-weight: 700; font-size: 15px;">{{ $guest->first_name }} {{ $guest->last_name }}</div>
                @if($guest->email)<div>{{ $guest->email }}</div>@endif
            </div>
            <div style="text-align: right;">
                <div style="color: #64748b; font-size: 11px; text-transform: uppercase;">Reservation Details</div>
                <div>Confirmation: <strong>{{ $reservation->confirmation_code }}</strong></div>
                <div>Stay: {{ $reservation->check_in_date->toDateString() }} &rarr; {{ $reservation->check_out_date->toDateString() }}</div>
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Description</th>
                    <th class="right">Amount ({{ $folio->currency_code }})</th>
                </tr>
            </thead>
            <tbody>
                @foreach($entries as $e)
                <tr>
                    <td>{{ $e->business_date->toDateString() }}</td>
                    <td style="text-transform: uppercase; font-size: 11px; color: #475569;">{{ $e->entry_type }}</td>
                    <td>{{ $e->description }}</td>
                    <td class="right">{{ number_format($e->amount_minor, 0, ',', '.') }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>

        <div class="totals">
            <div><span>Total Charges & Taxes</span><span>{{ $folio->currency_code }} {{ number_format($totalCharges, 0, ',', '.') }}</span></div>
            <div><span>Total Payments / Credits</span><span>- {{ $folio->currency_code }} {{ number_format($totalPayments, 0, ',', '.') }}</span></div>
            <div class="grand"><span>Balance Due</span><span>{{ $folio->currency_code }} {{ number_format($balanceMinor, 0, ',', '.') }}</span></div>
        </div>
    </div>
</body>
</html>