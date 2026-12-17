<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\CreditPackages;
use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\CreditPackageRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

final class CreditPackageController extends Controller
{
    public function edit(string $package, CreditPackages $packages, CommercialSettings $settings): View
    {
        abort_unless(isset(CreditPackages::QUANTITIES[$package]), 404);
        $price = $packages->current($package, false);

        return view('owner.commercial.package', [
            'package' => $package, 'price' => $price, 'settings' => $settings->current(),
            'prices' => json_decode($price->prices, true, flags: JSON_THROW_ON_ERROR),
            'currencies' => DB::table('commercial_currencies')->where('enabled', true)->orderBy('code')->pluck('code'),
            'versions' => DB::table('commercial_credit_prices')->where('package_slug', $package)->orderByDesc('version')->limit(20)->get(),
        ]);
    }

    public function update(string $package, CreditPackageRequest $request, CreditPackages $packages): RedirectResponse
    {
        abort_unless(isset(CreditPackages::QUANTITIES[$package]), 404);
        try {
            $packages->update($package, $request->user()->getKey(), $request->validated());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['prices' => $exception->getMessage()]);
        }

        return to_route('owner.commercial.index')->with('status', 'Credit package saved.');
    }
}
