<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Products;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RegisterLabelPrintEventsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('registerLabelPrintEvents') ?? false;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_barcode' => ['required', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $items = $this->input('items', []);

            if (! is_array($items) || empty($items)) {
                return;
            }

            $productIds = collect($items)->pluck('product_id')->filter()->unique()->values()->all();

            if (empty($productIds)) {
                return;
            }

            $products = Products::query()
                ->whereIn('id', $productIds)
                ->get(['id', 'product_barcode'])
                ->keyBy('id');

            foreach ($items as $index => $item) {
                $productId = isset($item['product_id']) ? (int) $item['product_id'] : null;
                $sentBarcode = isset($item['product_barcode']) ? trim((string) $item['product_barcode']) : '';

                if (! $productId || $sentBarcode === '') {
                    continue;
                }

                $product = $products->get($productId);

                if (! $product) {
                    continue;
                }

                if ((string) $product->product_barcode !== $sentBarcode) {
                    $validator->errors()->add(
                        "items.{$index}.product_barcode",
                        'Barcode divergente para o produto informado.'
                    );
                }
            }
        });
    }
}

