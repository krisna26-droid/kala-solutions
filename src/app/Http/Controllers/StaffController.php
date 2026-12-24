<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\User;
use App\Services\Security\StaffAccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Owner actions on existing staff accounts: correct details, switch off or on, set a new password. */
class StaffController extends Controller
{
    public function __construct(private readonly StaffAccountService $accounts) {}

    public function update(Request $request, int $staff): RedirectResponse
    {
        $user = $this->find($staff);
        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'email' => strtolower(trim((string) $request->input('email', ''))),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        $this->accounts->update($request->user(), $user, $data);

        return back()->with('success', __('flash.staff_updated', ['name' => $user->name]));
    }

    public function deactivate(Request $request, int $staff): RedirectResponse
    {
        $user = $this->find($staff);
        $this->accounts->deactivate($request->user(), $user);

        return back()->with('success', __('flash.staff_deactivated', ['name' => $user->name]));
    }

    public function reactivate(Request $request, int $staff): RedirectResponse
    {
        $user = $this->find($staff);
        $this->accounts->reactivate($request->user(), $user);

        return back()->with('success', __('flash.staff_reactivated', ['name' => $user->name]));
    }

    public function resetPassword(Request $request, int $staff): RedirectResponse
    {
        $user = $this->find($staff);
        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:200'],
        ]);

        $this->accounts->resetPassword($request->user(), $user, $data['password']);

        return back()->with('success', __('flash.staff_password_reset', ['name' => $user->name]));
    }

    private function find(int $staff): User
    {
        $property = Property::activeOrFail();

        return User::query()->where('tenant_id', $property->tenant_id)->findOrFail($staff);
    }
}
