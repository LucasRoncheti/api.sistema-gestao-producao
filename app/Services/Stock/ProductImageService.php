<?php

namespace App\Services\Stock;

use App\Helpers\LogHelper;
use App\Models\ProdutoVhsys;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProductImageService
{
    public function replace(ProdutoVhsys $product, ?UploadedFile $image): ProdutoVhsys
    {
        $newPath = $image?->store('stock/products', 'public');
        if ($image && ! $newPath) {
            throw new \RuntimeException('Não foi possível armazenar a imagem do produto.');
        }

        try {
            [$updated, $oldPath] = DB::transaction(function () use ($product, $newPath) {
                $locked = ProdutoVhsys::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                abort_if($locked->stock_type !== 'product', 422, 'Este registro não é mais um produto do estoque.');
                $oldPath = $locked->thumbnail_path;
                $locked->update(['thumbnail_path' => $newPath]);
                LogHelper::log('update', null, $newPath
                    ? "Atualizou a imagem local do produto {$locked->nome}."
                    : "Removeu a imagem local do produto {$locked->nome}.");

                return [$locked, $oldPath];
            });
        } catch (\Throwable $exception) {
            if ($newPath) {
                Storage::disk('public')->delete($newPath);
            }
            throw $exception;
        }

        if ($oldPath && $oldPath !== $newPath) {
            Storage::disk('public')->delete($oldPath);
        }

        return $updated->fresh();
    }
}
