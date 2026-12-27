<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\FolioEntry;
use App\Models\Property;
use App\Support\LocalTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * C7.2: finance report over a range of business dates. Each day carries net revenue by kind (the
 * NetRevenue rules), the taxable base (net rooms and add-ons, before service charge and tax), money
 * received and refunded per method, and the net money in. Days without entries are listed as zero.
 * C7.2b: the payments, refunds and reversed payments behind those totals, one by one.
 */
final class FinanceReportService
{
    public function __construct(private readonly NetRevenue $net) {}

    /** @return array<string, mixed> */
    public function forRange(Property $property, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $byDate = $this->net->byDate($property, $from, $to);
        $days = [];
        $totals = $this->row(NetRevenue::empty());

        foreach (CarbonPeriod::create($from, $to) as $day) {
            $date = $day->toDateString();
            $row = ['date' => $date] + $this->row($byDate[$date] ?? NetRevenue::empty());
            $days[] = $row;

            foreach (['revenue', 'received', 'refunds', 'payments'] as $group) {
                foreach ($row[$group] as $key => $value) {
                    $totals[$group][$key] += $value;
                }
            }
            $totals['taxable_base'] += $row['taxable_base'];
            $totals['write_offs'] += $row['write_offs'];
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'property_name' => $property->name,
            'currency_code' => $property->currency_code,
            'days' => $days,
            'totals' => $totals,
        ];
    }

    /**
     * Every payment, refund and reversal of a payment in the range, oldest first. amount_minor is
     * money in: positive for a payment, negative for a refund or a reversed payment.
     *
     * @return list<array<string, mixed>>
     */
    public function transactions(Property $property, CarbonImmutable $from, CarbonImmutable $to, ?string $method = null): array
    {
        $rows = DB::table('folio_entries as e')
            ->leftJoin('folio_entries as o', 'o.id', '=', 'e.reversed_entry_id')
            ->leftJoin('folios as f', 'f.id', '=', 'e.folio_id')
            ->leftJoin('reservations as r', 'r.id', '=', 'f.reservation_id')
            ->leftJoin('house_accounts as ha', 'ha.id', '=', 'f.house_account_id')
            ->leftJoin('guests as g', 'g.id', '=', 'r.primary_guest_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.posted_by_user_id')
            ->where('e.property_id', $property->id)
            ->whereBetween('e.business_date', [$from->toDateString(), $to->toDateString()])
            ->where(fn ($q) => $q->whereIn('e.entry_type', FolioEntry::receivedTypes())
                ->orWhere(fn ($r) => $r->where('e.entry_type', 'reversal')->whereIn('o.entry_type', FolioEntry::receivedTypes())))
            ->orderBy('e.business_date')->orderBy('e.created_at')->orderBy('e.id')
            ->get([
                'e.id', 'e.business_date', 'e.created_at', 'e.entry_type', 'o.entry_type as reversed_type', 'e.amount_minor',
                'e.description', 'f.id as folio_id', 'f.folio_number', 'r.id as reservation_id', 'r.confirmation_code',
                'g.first_name', 'g.last_name', 'ha.name as house_account', 'u.name as posted_by',
            ]);

        $list = [];
        foreach ($rows as $row) {
            $type = $row->entry_type === 'reversal' ? (string) $row->reversed_type : (string) $row->entry_type;
            $entryMethod = self::method($type);
            if ($method !== null && $entryMethod !== $method) {
                continue;
            }

            $list[] = [
                'id' => (int) $row->id,
                'business_date' => substr((string) $row->business_date, 0, 10),
                'posted_at' => $row->created_at === null ? null : LocalTime::format(Carbon::parse($row->created_at, 'UTC'), $property),
                'method' => $entryMethod,
                'kind' => $row->entry_type === 'reversal' ? 'reversal' : (str_starts_with($type, 'refund_') ? 'refund' : 'payment'),
                'amount_minor' => -(int) $row->amount_minor,
                'description' => (string) $row->description,
                'folio_id' => $row->folio_id === null ? null : (int) $row->folio_id,
                'folio_number' => $row->folio_number,
                'reservation_id' => $row->reservation_id === null ? null : (int) $row->reservation_id,
                'confirmation_code' => $row->confirmation_code,
                'guest_name' => trim(((string) $row->first_name) . ' ' . ((string) $row->last_name)) ?: null,
                'house_account' => $row->house_account,
                'posted_by' => $row->posted_by,
            ];
        }

        return $list;
    }

    /** Payment method of a payment or refund entry type. */
    private static function method(string $type): string
    {
        return match ($type) {
            'payment_cash', 'refund_cash' => 'cash',
            'payment_edc', 'refund_edc' => 'edc',
            'payment_online', 'refund_online' => 'online',
            'payment_ota' => 'ota',
            default => 'transfer',
        };
    }

    /**
     * @param array{revenue: array<string, int>, payments: array<string, int>, received: array<string, int>, refunds: array<string, int>, room_net: int, addon_net: int, write_offs: int} $money
     * @return array<string, mixed>
     */
    private function row(array $money): array
    {
        return [
            'revenue' => $money['revenue'],
            'taxable_base' => $money['room_net'] + $money['addon_net'],
            'received' => $money['received'],
            'refunds' => $money['refunds'],
            'payments' => $money['payments'],
            'write_offs' => $money['write_offs'],
        ];
    }
}
