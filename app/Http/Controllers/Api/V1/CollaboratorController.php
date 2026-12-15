<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Collaborator;
use App\Models\CollaboratorFunction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class CollaboratorController extends Controller
{
    public function index()
    {
        return Collaborator::query()->with('functionRef:id,name,active')->latest()->get();
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request, true);
        $this->ensurePatternIsUnique($data['pattern']);

        $function = CollaboratorFunction::query()->findOrFail($data['function_id']);
        $collaborator = Collaborator::create([
            'name' => $data['name'], 'function_id' => $function->id, 'function' => $function->name,
            'pattern_hash' => Hash::make($data['pattern']), 'active' => $data['active'] ?? true,
        ]);

        return response()->json($collaborator->load('functionRef:id,name,active'), 201);
    }

    public function update(Request $request, Collaborator $collaborator)
    {
        $data = $this->validateData($request, false);
        if (! empty($data['pattern'])) {
            $this->ensurePatternIsUnique($data['pattern'], $collaborator->id);
            $data['pattern_hash'] = Hash::make($data['pattern']);
        }
        if (isset($data['function_id'])) {
            $data['function'] = CollaboratorFunction::query()->findOrFail($data['function_id'])->name;
        }
        unset($data['pattern']);
        $collaborator->update($data);

        return $collaborator->fresh()->load('functionRef:id,name,active');
    }

    private function validateData(Request $request, bool $creating): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'],
            'function_id' => [$creating ? 'required' : 'sometimes', 'integer', 'exists:collaborator_functions,id,active,1'],
            'pattern' => [$creating ? 'required' : 'nullable', 'string', 'regex:/^(?!.*(.).*\\1)[1-9]{4,9}$/'],
            'active' => ['sometimes', 'boolean'],
        ], ['pattern.regex' => 'O padrão deve ligar de 4 a 9 pontos, sem repetir pontos.']);
    }

    private function ensurePatternIsUnique(string $pattern, ?int $exceptId = null): void
    {
        $used = Collaborator::query()->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->get(['pattern_hash'])->contains(fn ($item) => Hash::check($pattern, $item->pattern_hash));
        if ($used) {
            throw ValidationException::withMessages(['pattern' => 'Este padrão já pertence a outro colaborador.']);
        }
    }
}
