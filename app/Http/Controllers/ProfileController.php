<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        $departmentsQuery = \App\Models\Department::query()->with('property');
        $rolesQuery = \App\Models\Role::query()->with('property');
        if (! Auth::user()->isSuperAdmin()) {
            $departmentsQuery->where('property_id', Auth::user()->property_id);
            $rolesQuery->where('property_id', Auth::user()->property_id);
        }

        return view('profile.edit', [
            'user'        => $request->user(),
            'departments' => $departmentsQuery->get(),
            'roles'       => $rolesQuery->get(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Update the user's notification preferences.
     */
    public function updateNotifications(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'notify_department' => 'nullable|boolean',
            'notify_all_properties' => 'nullable|boolean',
            'notify_email' => 'nullable|boolean',
            'email_frequency' => 'nullable|in:immediate,hourly,daily',
            'notify_eol' => 'nullable|boolean',
            'eol_reminder_days' => 'nullable|integer|min:1|max:365',
        ]);

        $user = $request->user();
        $canNotifyAllProperties = $user->isSuperAdmin()
            || $user->isRole('admin')
            || $user->hasExecutiveOversight();

        $notifyAllProperties = $canNotifyAllProperties && $request->boolean('notify_all_properties');
        $notifyDepartment = $request->boolean('notify_department');
        $hasScope = $notifyDepartment || $notifyAllProperties;

        $notifyEmail = $hasScope && $request->boolean('notify_email');
        $notifyEol = $hasScope && $request->boolean('notify_eol');

        $emailFrequency = $validated['email_frequency'] ?? $user->email_frequency ?? 'immediate';
        $eolReminderDays = isset($validated['eol_reminder_days'])
            ? max(1, min(365, (int) $validated['eol_reminder_days']))
            : ($user->eol_reminder_days ?? 30);

        $user->update([
            'notify_department' => $notifyDepartment,
            'notify_all_properties' => $notifyAllProperties,
            'notify_email' => $notifyEmail,
            'email_frequency' => $emailFrequency,
            'notify_eol' => $notifyEol,
            'eol_reminder_days' => $eolReminderDays,
        ]);

        return Redirect::back()->with('status', 'notifications-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
