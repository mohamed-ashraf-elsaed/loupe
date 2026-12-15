<?php

namespace Loupekit\Loupe\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Loupekit\Loupe\Http\Controllers\Concerns\ConditionalReads;
use Loupekit\Loupe\Loupe;
use Loupekit\Loupe\Models\Notification;

/**
 * The signed-in user's widget inbox. Always scoped to that user: the SDK also
 * sends a `recipient`, and it is ignored, so nobody can read another's inbox.
 */
class NotificationController extends Controller
{
    use ConditionalReads;

    /** GET /{path}/v1/notifications — newest 50. */
    public function index(Request $request, Loupe $loupe): JsonResponse
    {
        $mine = Notification::query()
            ->where('project_key', (string) config('loupe.project_key', 'app'))
            ->where('recipient_id', $this->me($loupe));

        // Polled with the comments: 304 while no notification arrived or was read. Notifications have no updated_at;
        // a read sets read_at, so the marker counts the read ones and takes the newest read_at.
        $marker = (clone $mine)->toBase()->selectRaw('count(*) as rows_count, max(created_at) as last_created, count(read_at) as read_count, max(read_at) as last_read')->first();

        return $this->conditionalJson($request, (array) $marker, fn () => ['notifications' => (clone $mine)
            ->latest('created_at')->latest('id')->limit(50)->get()
            ->map(fn (Notification $n) => $n->toLoupeArray())->all()]);
    }

    /** POST /{path}/v1/notifications/read — one (`id`) or all. */
    public function read(Request $request, Loupe $loupe): JsonResponse
    {
        $query = Notification::query()
            ->where('project_key', (string) config('loupe.project_key', 'app'))
            ->where('recipient_id', $this->me($loupe))
            ->whereNull('read_at');
        $id = $request->input('id');
        if (is_string($id) && $id !== '') {
            $query->whereKey($id);
        }

        return response()->json(['read' => $query->update(['read_at' => Carbon::now()])]);
    }

    private function me(Loupe $loupe): string
    {
        return (string) ($loupe->describeUser($loupe->resolveUser())['id'] ?? '');
    }
}
