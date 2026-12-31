<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Commercial\AccountClosure;
use App\Domain\Commercial\DocumentAcceptance;
use App\Http\Controllers\Controller;
use App\Models\User;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        return view('settings.profile', [
            'user' => $request->user(),
            'disclosuresCurrent' => DocumentAcceptance::current($request->user(), DocumentAcceptance::LIVE),
            'preferences' => DB::table('commercial_notice_preferences')->where('user_id', $request->user()->getKey())->first(),
            'timezones' => DateTimeZone::listIdentifiers(DateTimeZone::ALL),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'timezone' => ['sometimes', 'nullable', 'string', 'timezone:all'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($user),
            ],
        ]);

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        DB::transaction(function () use ($request, $user): void {
            if ($request->has('accept') && ! DocumentAcceptance::current($user, DocumentAcceptance::LIVE)) {
                DocumentAcceptance::record($request, $user, DocumentAcceptance::LIVE);
            }
            $user->save();
        });

        return to_route('settings.profile.edit')->with('status', 'profile-updated');
    }

    public function notices(Request $request): RedirectResponse
    {
        $values = [];
        foreach (['grants', 'compensation', 'monthly', 'marketing'] as $key) {
            $values[$key] = $request->boolean($key);
        }
        if ($request->boolean('coverage_preferences')) {
            foreach (['credit_advisory', 'credit_warning', 'credit_restored'] as $key) {
                $values[$key] = $request->boolean($key);
            }
            $values['coverage_revision'] = random_int(1, PHP_INT_MAX);
        }
        DB::table('commercial_notice_preferences')->updateOrInsert(
            ['user_id' => $request->user()->getKey()], $values + ['updated_at' => now('UTC')]);

        return back()->with('status', 'Notification preferences saved.');
    }

    public function accept(Request $request): RedirectResponse
    {
        DocumentAcceptance::record($request, $request->user(), DocumentAcceptance::LIVE);

        return back()->with('status', 'Trading disclosures accepted.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
            'orders_acknowledged' => ['accepted'],
        ]);

        $user = $request->user();

        app(AccountClosure::class)->close($user, $user->getKey(), 'User requested deletion', true);
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('home');
    }
}
