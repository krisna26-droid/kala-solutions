<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CashShift;
use App\Models\CatalogItem;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\HouseAccount;
use App\Models\Property;
use App\Services\Finance\FolioService;
use App\Services\Finance\HouseAccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * House accounts: running bills that belong to no stay. Owner and finance open and close them;
 * the front desk sells catalog items onto an open account and takes payment there.
 */
class HouseAccountController extends Controller
{
    public function index(Request $request): Response
    {
        $property = Property::activeOrFail();
        $accounts = HouseAccount::query()->where('property_id', $property->id)
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();
        $folios = Folio::query()->whereIn('house_account_id', $accounts->pluck('id'))->get()->keyBy('house_account_id');
        $balances = FolioEntry::query()->whereIn('folio_id', $folios->pluck('id'))
            ->groupBy('folio_id')->selectRaw('folio_id, SUM(amount_minor) AS balance')->pluck('balance', 'folio_id');

        return Inertia::render('HouseAccounts/Index', [
            'currencyCode' => $property->currency_code ?? 'IDR',
            'can_manage' => $this->canManage($request),
            'accounts' => $accounts->map(function (HouseAccount $account) use ($folios, $balances): array {
                $folio = $folios->get($account->id);

                return [
                    'id' => $account->id,
                    'name' => $account->name,
                    'notes' => $account->notes,
                    'status' => $account->status,
                    'folio_number' => $folio?->folio_number,
                    'balance_minor' => (int) ($folio ? ($balances[$folio->id] ?? 0) : 0),
                    'closed_at' => $account->closed_at?->toDateString(),
                ];
            })->values(),
        ]);
    }

    public function store(Request $request, HouseAccountService $accounts): RedirectResponse
    {
        $property = Property::activeOrFail();
        $data = $request->validate([
            'name' => [
                'required', 'string', 'min:2', 'max:100',
                // One open account per name; a closed one frees the name.
                Rule::unique('house_accounts', 'name')->where('property_id', $property->id)->where('status', HouseAccount::STATUS_OPEN),
            ],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $account = $accounts->open($property, trim($data['name']), isset($data['notes']) ? trim($data['notes']) : null, (int) $request->user()->id);

        return redirect()->route('house-accounts.show', $account->id)->with('success', __('flash.house_account_opened', ['name' => $account->name]));
    }

    public function show(int $account, Request $request): Response
    {
        $model = $this->activeAccount($account);
        $folio = $this->folioOf($model);
        $folio->load('entries');
        $openShift = CashShift::query()->where('property_id', $model->property_id)
            ->where('user_id', $request->user()->id)->where('status', 'open')->exists();

        return Inertia::render('HouseAccounts/Show', [
            'currencyCode' => $folio->currency_code,
            'account' => [
                'id' => $model->id,
                'name' => $model->name,
                'notes' => $model->notes,
                'status' => $model->status,
                'folio_id' => $folio->id,
                'folio_number' => $folio->folio_number,
                'balance_minor' => $folio->balanceMinor(),
                'can_post' => $model->isOpen() && $folio->status !== 'closed',
                'closed_at' => $model->closed_at?->toDateString(),
            ],
            'entries' => $folio->entries->sortBy([['business_date', 'asc'], ['id', 'asc']])->values()->map(fn (FolioEntry $e): array => [
                'id' => $e->id,
                'business_date' => $e->business_date->toDateString(),
                'entry_type' => $e->entry_type,
                'description' => $e->description,
                'amount_minor' => (int) $e->amount_minor,
            ]),
            'catalogItems' => CatalogItem::query()->where('property_id', $model->property_id)->where('is_active', true)
                ->orderBy('group_name')->orderBy('category')->orderBy('name')
                ->get(['id', 'name', 'category', 'group_name', 'price_minor'])
                ->map(fn (CatalogItem $item): array => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'category' => $item->category,
                    'group_name' => $item->group_name,
                    'price_minor' => (int) $item->price_minor,
                ])->values(),
            'hasOpenShift' => $openShift,
            'can_manage' => $this->canManage($request),
        ]);
    }

    public function sellItem(int $account, Request $request, FolioService $folioService): RedirectResponse
    {
        $model = $this->activeAccount($account);
        $data = $request->validate([
            'catalog_item_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ]);
        $item = CatalogItem::query()->where('property_id', $model->property_id)->where('is_active', true)->find((int) $data['catalog_item_id']);
        if ($item === null) {
            return back()->withErrors(['catalog_item_id' => __('errors.catalog_item_unavailable')]);
        }
        if (! $model->isOpen()) {
            return back()->with('error', __('errors.house_account_closed'));
        }
        $property = Property::query()->findOrFail($model->property_id);

        try {
            $line = $folioService->sellCatalogItem($this->folioOf($model), $item, (int) $data['quantity'],
                $property->current_business_date->toDateString(), (int) $request->user()->id)[0];
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('flash.item_added', ['item' => $line->description]));
    }

    /** Takes a payment on the account, never more than it owes. */
    public function recordPayment(int $account, Request $request, FolioService $folioService): RedirectResponse
    {
        $model = $this->activeAccount($account);
        $data = $request->validate([
            'method' => ['required', Rule::in(FolioEntry::PAYMENT_METHODS)],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:180'],
        ]);
        if (! $model->isOpen()) {
            return back()->with('error', __('errors.house_account_closed'));
        }
        $folio = $this->folioOf($model);
        if ((int) $data['amount_minor'] > $folio->balanceMinor()) {
            return back()->withErrors(['amount_minor' => __('errors.amount_over_balance')]);
        }
        $property = Property::query()->findOrFail($model->property_id);
        $shift = $data['method'] === 'cash'
            ? CashShift::query()->where('property_id', $property->id)->where('user_id', $request->user()->id)->where('status', 'open')->first()
            : null;

        try {
            $folioService->recordPayment($folio, $data['method'], (int) $data['amount_minor'],
                $property->current_business_date->toDateString(), $shift, (int) $request->user()->id, $data['note'] ?? null);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return back()->withErrors(['payment' => $data['method'] === 'cash' && $shift === null ? __('errors.cash_needs_shift') : $e->getMessage()]);
        }

        return back()->with('success', __('flash.payment_recorded'));
    }

    /** Writes off what the account owes (complimentary, staff meals), with a reason. */
    public function writeOff(int $account, Request $request, FolioService $folioService): RedirectResponse
    {
        $model = $this->activeAccount($account);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ]);
        if (! $model->isOpen()) {
            return back()->with('error', __('errors.house_account_closed'));
        }
        $folio = $this->folioOf($model);
        if ((int) $data['amount_minor'] > $folio->balanceMinor()) {
            return back()->withErrors(['amount_minor' => __('errors.amount_over_balance')]);
        }
        $property = Property::query()->findOrFail($model->property_id);

        try {
            $folioService->writeOff($folio, (int) $data['amount_minor'], $data['reason'],
                $property->current_business_date->toDateString(), (int) $request->user()->id);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return back()->withErrors(['amount_minor' => $e->getMessage()]);
        }

        return back()->with('success', __('flash.written_off'));
    }

    public function close(int $account, Request $request, HouseAccountService $accounts): RedirectResponse
    {
        $model = $this->activeAccount($account);

        try {
            $accounts->close($model, (int) $request->user()->id);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['account' => $e->getMessage()]);
        }

        return back()->with('success', __('flash.house_account_closed', ['name' => $model->name]));
    }

    private function activeAccount(int $id): HouseAccount
    {
        return HouseAccount::query()->where('property_id', Property::activeOrFail()->id)->findOrFail($id);
    }

    private function folioOf(HouseAccount $account): Folio
    {
        return Folio::query()->where('house_account_id', $account->id)->firstOrFail();
    }

    private function canManage(Request $request): bool
    {
        $user = $request->user();

        return (bool) $user?->is_platform_admin || (bool) $user?->can('manage_finance');
    }
}
