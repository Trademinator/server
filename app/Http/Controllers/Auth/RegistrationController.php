<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\DocumentAcceptance;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegistrationRequest;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class RegistrationController extends Controller
{
    public function create(): View
    {
        return view('auth.register');
    }

    public function store(RegistrationRequest $request, CommercialAccounts $accounts): RedirectResponse
    {
        $validated = $request->validated();
        $validated['password'] = Hash::make($validated['password']);
        $user = DB::transaction(function () use ($accounts, $validated, $request): User {
            $user = User::create($validated);
            DocumentAcceptance::record($request, $user, ['terms', 'privacy']);
            $accounts->current($user);

            return $user;
        });

        event(new Registered($user));

        Auth::login($user);

        return redirect(route('dashboard', absolute: false));
    }
}
