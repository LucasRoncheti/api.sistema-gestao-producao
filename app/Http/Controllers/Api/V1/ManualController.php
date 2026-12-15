<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;

class ManualController
{
    public function __invoke(string $area): JsonResponse
    {
        $directory = match ($area) {
            'administracao' => 'manual/administracao',
            'operacao' => 'manual/operacao',
            'painel' => 'manual/painel',
        };

        $topics = [];

        foreach (File::glob(resource_path($directory).'/*.php') as $file) {
            $content = require $file;
            $topics = array_merge($topics, json_decode($content, true, flags: JSON_THROW_ON_ERROR));
        }

        return response()->json(['data' => $topics], headers: ['Cache-Control' => 'private, no-store']);
    }
}
