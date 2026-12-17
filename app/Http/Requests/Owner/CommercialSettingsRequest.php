<?php

namespace App\Http\Requests\Owner;

use App\Domain\Commercial\CommercialSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CommercialSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-server') ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_array($this->input('country_mappings'))) {
            $this->merge(['country_mappings' => array_map(static fn ($countries) => is_string($countries)
                ? preg_split('/[\s,]+/', strtoupper($countries), -1, PREG_SPLIT_NO_EMPTY) : $countries, $this->input('country_mappings'))]);
        }
        if (is_string($this->input('currencies'))) {
            $this->merge(['currencies' => preg_split('/[\s,]+/', strtoupper($this->input('currencies')), -1, PREG_SPLIT_NO_EMPTY)]);
        }
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'recurring_discount_bps' => ['sometimes', 'integer', 'between:0,9999'],
            'paused_price_days' => ['sometimes', 'integer', 'between:0,365'],
            'country_mappings' => ['sometimes', 'array'],
            'country_mappings.*' => ['array', 'list', 'max:250'],
            'country_mappings.*.*' => ['string', 'regex:/^[A-Z]{2}$/D'],
            'revision' => ['required', 'integer', 'min:1'],
            'mode' => ['required', 'string', Rule::in(array_keys(CommercialSettings::MODES))],
            'confirm_mode' => ['nullable', 'string', 'max:20'],
            'currencies' => ['required', 'array', 'list', 'min:1', 'max:32'],
            'currencies.*' => ['required', 'string', 'distinct', 'regex:/^[A-Z]{3}$/D'],
            'default_currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'tax_inclusive' => ['required', 'boolean', 'declined'],
            'confirmation_days' => ['required', 'integer', 'between:1,365'],
            'grace_days' => ['required', 'integer', 'between:0,365'],
            'recovery_days' => ['required', 'integer', 'between:0,365'],
            'transition_days' => ['required', 'integer', 'between:0,365'],
            'grandfather_existing' => ['required', 'boolean'],
            'promotion_stacking' => ['required', 'boolean'],
            'public_api_enabled' => ['required', 'boolean'],
        ];
    }
}
