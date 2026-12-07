<?php

namespace App\Http\Requests\Dispatches;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RespondDispatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('respond', $this->route('dispatch'));
    }

    /**
     * The popup sends no visible rejection date: it means "today", or the dispatch
     * date when the dispatch is dated in the future.
     */
    protected function prepareForValidation(): void
    {
        $sent = $this->route('dispatch')->dispatch_date->format('Y-m-d');
        if ($this->input('status') === 'rejected') {
            $date = (string) $this->input('rejection_date', '');
            // Only the automatic "today" of the popup is moved; a date someone chose is checked as given.
            if ($date === '' || ($date === now()->toDateString() && $date < $sent)) {
                $this->merge(['rejection_date' => max(now()->toDateString(), $sent)]);
            }
        }
    }

    public function rules(): array
    {
        $dispatchDate = $this->route('dispatch')->dispatch_date->format('Y-m-d');
        $confirmed = fn () => $this->input('status') === 'confirmed';

        return [
            'status' => ['required', Rule::in(['confirmed', 'rejected'])],

            'confirmed_quantity' => [Rule::requiredIf($confirmed), 'nullable', 'numeric', 'gt:0', 'max:9999999999'],
            // Always maund / per maund now; the fields are only sent by changes saved on a phone before that.
            'confirmed_quantity_unit' => ['nullable', Rule::in(array_keys(config('rice.quantity_units')))],
            'rate' => [Rule::requiredIf($confirmed), 'nullable', 'numeric', 'gt:0', 'max:9999999999'],
            'rate_unit' => ['nullable', Rule::in(array_keys(config('rice.rate_units')))],
            'packing_type' => [Rule::requiredIf($confirmed), 'nullable', Rule::in(array_keys(config('rice.packing_types')))],
            'packing_details' => ['nullable', 'string', 'max:2000'],
            'confirmation_date' => [Rule::requiredIf($confirmed), 'nullable', 'date', 'after_or_equal:'.$dispatchDate],

            // No reason is asked for a rejection; the date defaults to today (offline: the day it was recorded).
            'rejection_date' => ['exclude_unless:status,rejected', 'nullable', 'date', 'after_or_equal:'.$dispatchDate],
        ];
    }

    public function messages(): array
    {
        return [
            'status.required' => 'Choose whether the buyer confirmed or rejected the sample.',
            'confirmation_date.after_or_equal' => 'The confirmation date cannot be before the dispatch date.',
            'rejection_date.after_or_equal' => 'The rejection date cannot be before the dispatch date.',
        ];
    }

    public function attributes(): array
    {
        return [
            'confirmed_quantity' => 'quantity (maund)', 'rate' => 'rate per maund',
            'packing_type' => 'packing',
        ];
    }
}
