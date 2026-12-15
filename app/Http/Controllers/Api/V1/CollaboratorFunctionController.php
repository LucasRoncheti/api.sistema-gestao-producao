<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CollaboratorFunction;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CollaboratorFunctionController extends Controller
{
    public function index()
    {
        return CollaboratorFunction::query()->withCount('collaborators')->orderBy('name')->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60', 'unique:collaborator_functions,name']]);
        $function = CollaboratorFunction::create(['name' => trim($data['name']), 'active' => true]);

        return response()->json($function, 201);
    }

    public function update(Request $request, CollaboratorFunction $collaboratorFunction)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:60', Rule::unique('collaborator_functions', 'name')->ignore($collaboratorFunction->id)],
            'active' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        if (($data['active'] ?? null) === false && $collaboratorFunction->collaborators()->exists()) {
            throw ValidationException::withMessages(['active' => 'Reatribua os colaboradores antes de desativar esta função.']);
        }

        $collaboratorFunction->update($data);

        if (isset($data['name'])) {
            $collaboratorFunction->collaborators()->update(['function' => $data['name']]);
        }

        return $collaboratorFunction->fresh()->loadCount('collaborators');
    }
}
