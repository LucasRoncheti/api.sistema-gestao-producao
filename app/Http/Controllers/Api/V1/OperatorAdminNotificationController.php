<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\OperatorAdminNotification;
use App\Models\User;
use Illuminate\Http\Request;

class OperatorAdminNotificationController extends Controller
{
    public function admins(): mixed
    {
        return User::query()->where('role', 'admin')->where('status', true)
            ->orderBy('name')->get(['id', 'name', 'login']);
    }

    public function index(Request $request): mixed
    {
        $user = $request->user();
        $query = OperatorAdminNotification::query()->with([
            'sender:id,name,login', 'recipient:id,name,login',
        ])->latest();

        if ($user->role === 'admin') $query->where('recipient_id', $user->id);
        else $query->where('sender_id', $user->id);

        return $query->paginate(30);
    }

    public function pending(Request $request): mixed
    {
        $notifications = OperatorAdminNotification::query()
            ->with('sender:id,name,login')
            ->where('recipient_id', $request->user()->id)
            ->whereNull('acknowledged_at')
            ->latest()->get();

        OperatorAdminNotification::query()->whereKey($notifications->modelKeys())
            ->whereNull('viewed_at')->update(['viewed_at' => now()]);

        return $notifications;
    }

    public function store(Request $request): mixed
    {
        $data = $request->validate([
            'recipient_id' => ['required', 'integer', 'exists:users,id'],
            'message' => ['required', 'string', 'min:1', 'max:5000'],
        ]);

        $recipient = User::query()->whereKey($data['recipient_id'])->where('role', 'admin')->where('status', true)->first();
        if (! $recipient) return response()->json(['message' => 'Administrador inválido.'], 422);

        $notification = OperatorAdminNotification::create([
            'sender_id' => $request->user()->id,
            'recipient_id' => $recipient->id,
            'message' => trim($data['message']),
        ]);

        return response()->json($notification->load(['sender:id,name,login', 'recipient:id,name,login']), 201);
    }

    public function acknowledge(Request $request, OperatorAdminNotification $notification): mixed
    {
        abort_unless((int) $notification->recipient_id === (int) $request->user()->id, 403);
        $notification->forceFill([
            'viewed_at' => $notification->viewed_at ?? now(),
            'acknowledged_at' => now(),
        ])->save();

        return response()->json($notification->fresh()->load('sender:id,name,login'));
    }
}
