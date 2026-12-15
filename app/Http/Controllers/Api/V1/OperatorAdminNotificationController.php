<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\RespondOperatorNotificationRequest;
use App\Http\Requests\SendOperatorNotificationRequest;
use App\Http\Requests\StoreNotificationTemplateRequest;
use App\Models\NotificationTemplate;
use App\Models\OperatorAdminNotification;
use App\Models\User;
use App\Services\Audit\OperatorActivityLogger;
use App\Services\Notifications\InternalNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OperatorAdminNotificationController extends Controller
{
    public function admins(Request $request): mixed
    {
        $query = User::query()->where('role', 'admin');
        if ($request->user()->role === 'operator') {
            $query->where('status', true);
        }

        return $query->orderBy('name')->get(['id', 'name', 'login']);
    }

    public function operators(): mixed
    {
        return User::query()->where('role', 'operator')->where('status', true)
            ->orderBy('name')->get(['id', 'name', 'login']);
    }

    public function index(Request $request): mixed
    {
        $user = $request->user();
        $query = OperatorAdminNotification::query()->with([
            'sender:id,name,login',
            'recipient:id,name,login',
            'stage:id,stage_name',
        ])->where('direction', 'operator_to_admin')->latest();

        if ($user->role === 'admin') {
            $validated = $request->validate([
                'admin_id' => ['nullable', 'integer', 'exists:users,id'],
            ]);
            $adminId = (int) ($validated['admin_id'] ?? $user->id);
            abort_unless(
                User::query()->whereKey($adminId)->where('role', 'admin')->exists(),
                422,
                'Administrador inválido.',
            );
            $query->where('recipient_id', $adminId);
        } else {
            $query->where('sender_id', $user->id);
        }

        return $query->paginate(50);
    }

    public function pending(Request $request): mixed
    {
        $notifications = OperatorAdminNotification::query()
            ->with(['sender:id,name,login', 'stage:id,stage_name'])
            ->where('direction', 'operator_to_admin')
            ->where('recipient_id', $request->user()->id)
            ->whereNull('acknowledged_at')
            ->latest()->get();

        OperatorAdminNotification::query()->whereKey($notifications->modelKeys())
            ->whereNull('viewed_at')->update(['viewed_at' => now()]);

        return $notifications;
    }

    public function store(Request $request): mixed
    {
        abort_unless($request->user()->role === 'operator', 403);
        $data = $request->validate([
            'recipient_id' => ['required', 'integer', 'exists:users,id'],
            'message' => ['required', 'string', 'min:1', 'max:5000'],
            'stage_id' => ['nullable', 'integer', 'exists:stages,id'],
        ]);

        $recipient = User::query()->whereKey($data['recipient_id'])->where('role', 'admin')->where('status', true)->first();
        if (! $recipient) {
            return response()->json(['message' => 'Administrador inválido.'], 422);
        }

        $stage = isset($data['stage_id'])
            ? $request->user()->stages()->whereKey((int) $data['stage_id'])->first()
            : null;
        if (isset($data['stage_id']) && ! $stage) {
            return response()->json(['message' => 'A etapa informada não pertence ao operador autenticado.'], 403);
        }

        $notification = DB::transaction(function () use ($request, $recipient, $data, $stage) {
            $notification = OperatorAdminNotification::create([
                'sender_id' => $request->user()->id,
                'recipient_id' => $recipient->id,
                'direction' => 'operator_to_admin',
                'message' => trim($data['message']),
                'response_type' => 'ok',
                'stage_id' => $stage?->id,
                'stage_name' => $stage?->stage_name,
            ]);

            app(OperatorActivityLogger::class)->record(
                $request->user(),
                'admin_message_sent',
                sprintf('Enviou uma mensagem para %s: %s', $recipient->name, trim($data['message'])),
                stage: $stage,
            );

            return $notification;
        });

        return response()->json($notification->load(['sender:id,name,login', 'recipient:id,name,login']), 201);
    }

    public function acknowledge(Request $request, OperatorAdminNotification $notification): mixed
    {
        abort_unless($notification->direction === 'operator_to_admin', 404);
        abort_unless((int) $notification->recipient_id === (int) $request->user()->id, 403);
        $notification->forceFill([
            'viewed_at' => $notification->viewed_at ?? now(),
            'acknowledged_at' => now(),
            'response_value' => 'ok',
        ])->save();

        return response()->json($notification->fresh()->load('sender:id,name,login'));
    }

    public function operatorInbox(Request $request): mixed
    {
        abort_unless($request->user()->role === 'operator', 403);

        $query = OperatorAdminNotification::query()
            ->with(['sender:id,name,login', 'template:id,name'])
            ->where('direction', 'admin_to_operator')
            ->where('recipient_id', $request->user()->id)
            ->latest();

        $page = $query->paginate(50);
        OperatorAdminNotification::query()
            ->whereKey(collect($page->items())->pluck('id'))
            ->whereNull('viewed_at')
            ->update(['viewed_at' => now()]);

        return $page;
    }

    public function sentToOperators(Request $request): mixed
    {
        $data = $request->validate([
            'delivery_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $deliveryDate = $data['delivery_date'] ?? now()->toDateString();

        return OperatorAdminNotification::query()
            ->with([
                'sender:id,name,login',
                'recipient:id,name,login',
                'template:id,name',
            ])
            ->where('direction', 'admin_to_operator')
            ->whereDate('created_at', $deliveryDate)
            ->latest()
            ->paginate(250);
    }

    public function sendToOperators(
        SendOperatorNotificationRequest $request,
        InternalNotificationService $service,
    ): mixed {
        $data = $request->validated();
        $notifications = $service->sendFromAdmin(
            $request->user(),
            $data['audience'],
            isset($data['recipient_id']) ? (int) $data['recipient_id'] : null,
            $data['message'],
            $data['response_type'],
        );

        return response()->json([
            'message' => 'Comunicado enviado aos operadores.',
            'sent_count' => $notifications->count(),
        ], 201);
    }

    public function respond(
        RespondOperatorNotificationRequest $request,
        OperatorAdminNotification $notification,
        OperatorActivityLogger $activityLogger,
    ): mixed {
        $user = $request->user();
        abort_unless($notification->direction === 'admin_to_operator', 404);
        abort_unless((int) $notification->recipient_id === (int) $user->id, 403);

        $data = $request->validated();
        $allowedResponses = $notification->response_type === 'yes_no' ? ['yes', 'no'] : ['ok'];
        if (! in_array($data['response'], $allowedResponses, true)) {
            return response()->json(['message' => 'Resposta inválida para este comunicado.'], 422);
        }

        $stage = $user->stages()->whereKey((int) $data['stage_id'])->first();
        if (! $stage) {
            return response()->json(['message' => 'A etapa informada não pertence ao operador autenticado.'], 403);
        }

        $collaborator = $request->attributes->get('collaborator');
        if (! $collaborator) {
            return response()->json([
                'message' => 'Identifique o colaborador que está respondendo ao comunicado.',
                'code' => 'collaborator_session_required',
            ], 423);
        }

        $updated = DB::transaction(function () use ($notification, $data, $collaborator, $user, $stage, $activityLogger) {
            $locked = OperatorAdminNotification::query()->lockForUpdate()->findOrFail($notification->id);
            if ($locked->acknowledged_at) {
                return $locked;
            }

            $locked->update([
                'viewed_at' => $locked->viewed_at ?? now(),
                'acknowledged_at' => now(),
                'response_value' => $data['response'],
                'stage_id' => $stage->id,
                'stage_name' => $stage->stage_name,
                'responded_by_collaborator_id' => $collaborator->id,
                'responded_by_collaborator_name' => $collaborator->name,
            ]);

            $responseLabel = match ($data['response']) {
                'yes' => 'Sim',
                'no' => 'Não',
                default => 'OK',
            };
            $activityLogger->record(
                $user,
                'admin_notification_responded',
                "Respondeu '{$responseLabel}' ao comunicado: {$locked->message}",
                stage: $stage,
                collaborator: $collaborator,
                type: 'update',
            );

            return $locked;
        });

        return response()->json($updated->fresh()->load(['sender:id,name,login', 'template:id,name']));
    }

    public function templates(): mixed
    {
        return NotificationTemplate::query()
            ->with(['creator:id,name,login', 'recipients:id,name,login'])
            ->withCount([
                'notifications as deliveries_count',
                'notifications as responses_count' => fn ($query) => $query->whereNotNull('acknowledged_at'),
            ])
            ->latest()
            ->get();
    }

    public function storeTemplate(StoreNotificationTemplateRequest $request): mixed
    {
        $data = $request->validated();
        $template = DB::transaction(function () use ($request, $data) {
            if ($data['audience'] === 'operator') {
                abort_unless(
                    User::query()->whereKey($data['recipient_id'])->where('role', 'operator')->where('status', true)->exists(),
                    422,
                    'Operador inválido.',
                );
            }

            $template = NotificationTemplate::query()->create([
                'created_by' => $request->user()->id,
                'name' => trim($data['name']),
                'message' => trim($data['message']),
                'audience' => $data['audience'],
                'response_type' => $data['response_type'],
                'weekdays' => array_values(array_map('intval', $data['weekdays'])),
                'send_time' => $data['send_time'],
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'] ?? null,
                'active' => true,
            ]);

            if ($data['audience'] === 'operator') {
                $template->recipients()->attach((int) $data['recipient_id']);
            }

            return $template;
        });

        return response()->json($template->load(['creator:id,name,login', 'recipients:id,name,login']), 201);
    }

    public function toggleTemplate(Request $request, NotificationTemplate $template): mixed
    {
        abort_unless((int) $template->created_by === (int) $request->user()->id, 403);
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $template->update(['active' => (bool) $data['active']]);

        return response()->json($template->fresh()->load(['creator:id,name,login', 'recipients:id,name,login']));
    }
}
