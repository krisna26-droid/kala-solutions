<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Models\CatalogItem;
use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Brings a catalog over from a CSV (the Cloudbeds "Items and Services" list or one typed by hand):
 * name, price, the hotel's group and SKU. Staff choose which tax category each group falls under.
 * An item whose name or SKU is already in the catalog is left alone, so the same file can be
 * imported again safely.
 */
final class CatalogItemImport
{
    public const MAX_ROWS = 2000;

    /** Header names each field is read from, compared without case, spaces or punctuation. */
    public const FIELDS = [
        'name' => ['name', 'itemname', 'productname', 'nama', 'namaitem', 'namaproduk'],
        'price' => ['price', 'unitprice', 'harga', 'hargasatuan'],
        'group' => ['category', 'itemcategory', 'group', 'kelompok', 'kategori'],
        'sku' => ['sku', 'itemcode', 'kode', 'kodeitem'],
        'taxed' => ['taxes', 'taxed', 'applytaxes', 'pajak', 'kenapajak'],
    ];

    /** A first guess of the tax category for a group, by words in its name. */
    private const GUESSES = [
        'food_beverage' => ['meal', 'food', 'beverage', 'drink', 'resto', 'restaurant', 'breakfast', 'lunch', 'dinner', 'cafe', 'bar', 'makan', 'minum'],
        'minibar' => ['minibar'],
        'laundry' => ['laundry', 'cuci'],
        'transport' => ['transport', 'airport', 'pickup', 'shuttle', 'transfer', 'antar'],
        'spa' => ['spa', 'massage', 'pijat'],
        'activity' => ['surf', 'skate', 'yoga', 'class', 'session', 'trip', 'activity', 'gym', 'mobility', 'diving', 'fishing', 'boat', 'lesson', 'tour', 'kelas', 'aktivitas'],
    ];

    /**
     * @return array{headers: list<string>, rows: list<array<string, string>>}
     */
    public function read(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw ValidationException::withMessages(['file' => __('errors.import_unreadable')]);
        }

        try {
            $first = (string) fgets($handle);
            $first = preg_replace('/^\xEF\xBB\xBF/', '', $first) ?? $first;
            $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
            $headers = array_map(fn ($h): string => trim((string) $h), str_getcsv(rtrim($first, "\r\n"), $delimiter));

            $rows = [];
            while (($values = fgetcsv($handle, 0, $delimiter)) !== false) {
                if ($values === [null] || implode('', array_map('strval', $values)) === '') {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => __('errors.import_too_many_rows', ['max' => self::MAX_ROWS])]);
                }
                $row = [];
                foreach ($headers as $i => $header) {
                    $row[$header] = trim((string) ($values[$i] ?? ''));
                }
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Which header each field comes from; name and price are needed.
     *
     * @param list<string> $headers
     * @return array<string, string|null>
     */
    public function mapping(array $headers): array
    {
        $byKey = [];
        foreach ($headers as $header) {
            $byKey[self::key($header)] ??= $header;
        }
        $mapping = [];
        foreach (self::FIELDS as $field => $names) {
            $mapping[$field] = null;
            foreach ($names as $name) {
                if (isset($byKey[$name])) {
                    $mapping[$field] = $byKey[$name];
                    break;
                }
            }
        }
        if ($mapping['name'] === null || $mapping['price'] === null) {
            throw ValidationException::withMessages(['file' => __('errors.item_import_missing_columns')]);
        }

        return $mapping;
    }

    /**
     * What each row will do: import, skip (already in the catalog or twice in the file) or error.
     *
     * @param list<array<string, string>> $rows
     * @param array<string, string|null> $mapping
     * @return list<array<string, mixed>>
     */
    public function plan(Property $property, array $rows, array $mapping): array
    {
        $existing = CatalogItem::query()->where('property_id', $property->id)->get(['code', 'sku', 'name']);
        $names = $existing->map(fn (CatalogItem $i): string => mb_strtolower(trim($i->name)))->flip();
        $skus = $existing->pluck('sku')->filter()->map(fn ($s): string => strtoupper((string) $s))->flip();
        $codes = $existing->pluck('code')->map(fn ($c): string => strtoupper((string) $c))->flip()->all();
        $seen = [];

        $plans = [];
        foreach ($rows as $index => $row) {
            $name = mb_substr($this->value($row, $mapping['name']), 0, 100);
            $group = mb_substr($this->value($row, $mapping['group']), 0, 60);
            $sku = self::sku($this->value($row, $mapping['sku']));
            $price = CloudbedsReservationImport::money($this->value($row, $mapping['price']));
            $plan = [
                'row' => $index + 2,
                'name' => $name,
                'group' => $group === '' ? null : $group,
                'sku' => $sku,
                'price_minor' => $price,
                'apply_taxes' => self::taxed($this->value($row, $mapping['taxed'])),
                'code' => null,
                'action' => 'import',
                'reason' => null,
            ];

            $fileKey = mb_strtolower($name) . '|' . mb_strtolower((string) $group);
            if ($name === '') {
                [$plan['action'], $plan['reason']] = ['error', 'no_name'];
            } elseif ($price === null || $price < 1) {
                [$plan['action'], $plan['reason']] = ['error', 'no_price'];
            } elseif ($sku !== null && isset($skus[$sku])) {
                [$plan['action'], $plan['reason']] = ['skip', 'sku_exists'];
            } elseif (isset($names[mb_strtolower($name)])) {
                [$plan['action'], $plan['reason']] = ['skip', 'name_exists'];
            } elseif (isset($seen[$fileKey])) {
                [$plan['action'], $plan['reason']] = ['skip', 'twice_in_file'];
            } else {
                $seen[$fileKey] = true;
                if ($sku !== null) {
                    $skus[$sku] = true;
                }
                $plan['code'] = self::code($sku, $name, $codes);
                $codes[$plan['code']] = true;
            }
            $plans[] = $plan;
        }

        return $plans;
    }

    /**
     * The groups of the rows to import, each with a first guess of its tax category.
     *
     * @param list<array<string, mixed>> $plans
     * @return list<array{name: string, category: string}>
     */
    public function groups(array $plans): array
    {
        $names = [];
        foreach ($plans as $plan) {
            if ($plan['action'] === 'import' && $plan['group'] !== null) {
                $names[$plan['group']] = true;
            }
        }
        $names = array_keys($names);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return array_map(fn (string $name): array => ['name' => $name, 'category' => self::guess($name)], $names);
    }

    /**
     * @param list<array<string, mixed>> $plans
     * @param array<string, string> $categories tax category chosen per group
     * @return int items created
     */
    public function run(Property $property, array $plans, array $categories): int
    {
        return DB::transaction(function () use ($property, $plans, $categories): int {
            $created = 0;
            foreach ($plans as $plan) {
                if ($plan['action'] !== 'import') {
                    continue;
                }
                $group = $plan['group'];
                CatalogItem::create([
                    'tenant_id' => $property->tenant_id,
                    'property_id' => $property->id,
                    'code' => $plan['code'],
                    'sku' => $plan['sku'],
                    'name' => $plan['name'],
                    'group_name' => $group,
                    'category' => $group !== null ? ($categories[$group] ?? self::guess($group)) : 'other',
                    'price_minor' => $plan['price_minor'],
                    'apply_taxes' => $plan['apply_taxes'],
                    'is_active' => true,
                ]);
                $created++;
            }

            return $created;
        });
    }

    public static function guess(string $group): string
    {
        $words = preg_split('/[^a-z0-9]+/', mb_strtolower($group)) ?: [];
        foreach (self::GUESSES as $category => $keywords) {
            foreach ($words as $word) {
                if ($word !== '' && in_array($word, $keywords, true)) {
                    return $category;
                }
            }
        }

        return 'other';
    }

    /** @param array<string, string> $row */
    private function value(array $row, ?string $header): string
    {
        return $header === null ? '' : trim((string) ($row[$header] ?? ''));
    }

    private static function key(string $header): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower($header)) ?? '';
    }

    /** "N/A" and blanks mean no SKU. */
    private static function sku(string $value): ?string
    {
        $value = strtoupper(trim($value));
        if ($value === '' || in_array($value, ['N/A', 'NA', '-', 'NONE'], true)) {
            return null;
        }

        return mb_substr($value, 0, 40);
    }

    /** Taxed unless the file says otherwise. */
    private static function taxed(string $value): bool
    {
        return ! in_array(mb_strtolower(trim($value)), ['0', 'no', 'false', 'tidak', 'n'], true);
    }

    /**
     * The item code: the SKU when it is a valid code, else the name in capitals; "-2", "-3" ... when
     * already taken.
     *
     * @param array<string, bool> $taken
     */
    private static function code(?string $sku, string $name, array $taken): string
    {
        $base = $sku !== null && preg_match('/^[A-Z0-9_\-]{1,30}$/', $sku) ? $sku : '';
        if ($base === '') {
            $ascii = strtoupper((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name));
            $base = trim(preg_replace('/[^A-Z0-9]+/', '-', $ascii) ?? '', '-');
            if (strlen($base) > 26) {
                $base = rtrim(substr($base, 0, 26), '-');
            }
            $base = $base === '' ? 'ITEM' : $base;
        }
        $code = $base;
        for ($n = 2; isset($taken[$code]); $n++) {
            $code = substr($base, 0, 26) . '-' . $n;
        }

        return $code;
    }
}
