<?php

namespace App\Http\Requests\Owner;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

final class CreditPackageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-server') ?? false;
    }

    /** @return array<string,array<mixed>> */
    public function rules(): array
    {
        $currencies = DB::table('commercial_currencies')->where('enabled', true)->pluck('code');
        $price = ['nullable', 'string', 'regex:/^(0|[1-9][0-9]{0,8})\.[0-9]{2}$/D'];

        return [
            'revision' => ['required', 'integer', 'min:1'],
            'purchasable' => ['required', 'boolean'],
            'grandfather_existing' => ['sometimes', 'boolean'],
            'prices' => ['required', 'array:'.$currencies->implode(',')],
            'prices.*' => ['array:one_time,recurring'],
            'prices.*.one_time' => ['required_with:prices.*.recurring', ...$price],
            'prices.*.recurring' => $price,
            'credits' => ['prohibited'], 'slug' => ['prohibited'],
        ];
    }
}
