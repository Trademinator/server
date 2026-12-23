<?php

namespace App\Http\Requests\Owner;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CommercialPlanRequest extends FormRequest
{
    public function attributes(): array
    {
        return ['market_slots' => 'market limit'];
    }

    public function authorize(): bool
    {
        return $this->user()?->can('manage-server') ?? false;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        $price = ['nullable', 'string', 'regex:/^(0|[1-9][0-9]{0,8})\.[0-9]{2}$/D'];
        $currencies = DB::table('commercial_currencies')->where('enabled', true)->pluck('code');

        return [
            'revision' => ['required', 'integer', 'min:0'],
            'slug' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'status' => ['required', Rule::in(['draft', 'active', 'discontinued', 'archived'])],
            'sort_order' => ['required', 'integer', 'between:0,65535'],
            'is_public' => ['required', 'boolean'],
            'purchasable' => ['required', 'boolean'],
            'market_slots' => ['required', 'integer', 'between:1,1000000'],
            'monthly_onboardings' => ['required', 'integer', 'between:0,1000000'],
            'paper_trading' => ['required', 'boolean'],
            'live_trading' => ['required', 'boolean'],
            'grandfather_existing' => ['required', 'boolean'],
            'prices' => ['required', 'array:'.$currencies->implode(',')],
            'prices.*' => ['array:monthly,annual'],
            'prices.*.monthly' => ['required_with:prices.*.annual', ...$price],
            'prices.*.annual' => ['required_with:prices.*.monthly', ...$price],
            'translations' => ['required', 'array:en,fr,es'],
            'translations.*' => ['array:name,description,features'],
            'translations.en.name' => ['required', 'string', 'max:100'],
            'translations.en.description' => ['required', 'string', 'max:500'],
            'translations.*.name' => ['nullable', 'string', 'max:100'],
            'translations.*.description' => ['nullable', 'string', 'max:500'],
            'translations.*.features' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, array{name?:string, description?:string, features?:list<string>}> */
    public function translations(): array
    {
        $translations = [];
        foreach ($this->validated('translations') as $locale => $copy) {
            $features = preg_split('/\R/u', $copy['features'] ?? '');
            $copy['features'] = array_values(array_filter(array_map('trim', $features), fn (string $line): bool => $line !== ''));
            $translations[$locale] = array_filter($copy, fn (mixed $item): bool => $item !== null && $item !== []);
        }

        return array_filter($translations);
    }

    /** @return array<string, array{monthly:string,annual:string}> */
    public function prices(string $defaultCurrency): array
    {
        $prices = array_filter($this->validated('prices'), fn (array $pair): bool => isset($pair['monthly'], $pair['annual']));
        if ($this->validated('status') === 'active' && ! isset($prices[$defaultCurrency])) {
            throw ValidationException::withMessages(['prices' => "Active plans require monthly and annual prices in {$defaultCurrency}."]);
        }

        $free = $this->validated('slug') === 'free';
        if ($free && ($this->validated('status') !== 'active' || ! $this->boolean('is_public') || $this->boolean('purchasable') || $this->boolean('live_trading'))) {
            throw ValidationException::withMessages(['status' => 'Keep Free active and public, with paid checkout and live trading disabled.']);
        }

        foreach ($prices as $code => $pair) {
            foreach ($pair as $period => $amount) {
                if (($amount === '0.00') !== $free) {
                    throw ValidationException::withMessages(["prices.{$code}.{$period}" => 'Use zero for Free and a positive amount for every paid plan.']);
                }
            }
        }

        return $prices;
    }
}
