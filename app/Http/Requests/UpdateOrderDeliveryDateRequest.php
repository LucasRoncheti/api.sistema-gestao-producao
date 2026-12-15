<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOrderDeliveryDateRequest extends FormRequest
{
    public static function dateRules(): array
    {
        return ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'];
    }

    public function rules(): array
    {
        return ['expected_delivery_date' => ['present', ...self::dateRules()]];
    }
}
