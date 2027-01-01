<?php

namespace App\Http\Controllers;

use App\Models\DataImport;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Notifications\AccountAccessedBySupport;
use App\Notifications\DataImportCompleted;
use App\Notifications\NotificationFeed;
use App\Notifications\SubscriptionActivated;
use App\NotificationTopic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The notifications centre.
 */
class NotificationController extends Controller
{
    public function __construct(private NotificationFeed $feed) {}

    /** A visible tab may have outlived the company or account that opened it. */
    public function recent(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $workspace = $request->attributes->get('currentWorkspace');
        abort_if($request->session()->has((string) config('impersonation.session.impersonator')), 403);
        abort_unless($workspace instanceof Workspace
            && $request->header('X-Facturac-Context') === $user->id.':'.$workspace->public_id, 409);

        $response = response()->json([
            'unread' => $this->feed->unreadCount($user, $workspace->id),
            'recent' => $this->feed->recent($user, $workspace->id),
        ]);
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $workspaceId = $this->workspaceId($request);

        $filter = $request->string('estado')->toString();
        $topic = NotificationTopic::tryFrom($request->string('tema')->toString());

        $rows = $this->feed
            ->forUser($user, $workspaceId, $topic)
            ->when(
                $filter === 'nao-lidas',
                fn (Builder $query) => $query->whereNull('read_at'),
            )
            ->paginate(25)
            ->withQueryString();

        $entries = array_values($rows->getCollection()
            ->map(fn (DatabaseNotification $row): array => $this->feed->present($row))
            ->all());
        $unread = $this->feed->unreadCount($user, $workspaceId);

        return Inertia::render('Notifications/Index', [
            'notifications' => [
                'data' => $entries,
                'unread' => $unread,
                'recent' => $rows->onFirstPage() && $topic === null && $filter !== 'nao-lidas'
                    ? array_slice($entries, 0, 8)
                    : $this->feed->recent($user, $workspaceId),
                'links' => $rows->linkCollection()->all(),
                'total' => $rows->total(),
                'from' => $rows->firstItem(),
                'to' => $rows->lastItem(),
            ],
            'filters' => [
                'estado' => $filter === 'nao-lidas' ? 'nao-lidas' : 'todas',
                'tema' => $topic->value ?? '',
            ],
            'topics' => array_map(
                fn (NotificationTopic $value): array => [
                    'value' => $value->value,
                    'label' => $value->label(),
                ],
                NotificationTopic::cases(),
            ),
            'unread' => $unread,
        ]);
    }

    /** Marks one notification read, then follows it wherever it points. */
    public function read(Request $request, string $notification): RedirectResponse
    {
        $user = $this->user($request);
        $workspaceId = $this->workspaceId($request);

        $row = $this->feed
            ->forUser($user, $workspaceId)
            ->whereKey($notification)
            ->firstOrFail();

        $row->markAsRead();

        /** @var array<string, mixed> $data */
        $data = $row->data;
        $url = $data['url'] ?? $this->legacyDestination($row, $workspaceId);

        return is_string($url) && $url !== ''
            ? redirect()->to($url)
            : back();
    }

    /** Resolve old, unscoped references only on an explicit click. */
    private function legacyDestination(DatabaseNotification $row, ?int $workspaceId): ?string
    {
        if ($row->type === AccountAccessedBySupport::class) {
            return route('settings.security');
        }
        if ($workspaceId === null) {
            return null;
        }

        $subscriptionId = $row->data['subscription_public_id'] ?? null;
        if ($row->type === SubscriptionActivated::class && is_string($subscriptionId)
            && WorkspaceSubscription::query()->where('workspace_id', $workspaceId)->where('public_id', $subscriptionId)->exists()) {
            return route('billing.show');
        }

        $importId = $row->data['import_public_id'] ?? null;
        if ($row->type === DataImportCompleted::class && is_string($importId)
            && DataImport::query()->where('workspace_id', $workspaceId)->where('public_id', $importId)->exists()) {
            return route('imports.index', ['import' => $importId]);
        }

        return null;
    }

    public function readAll(Request $request): RedirectResponse
    {
        $this->feed
            ->forUser($this->user($request), $this->workspaceId($request))
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return back()->with('success', 'Notificações marcadas como lidas.');
    }

    /**
     * Clears what has been read.
     *
     * Deliberately leaves the unread ones: "limpar" is for tidying what you
     * have already dealt with, and taking the rest with it would quietly
     * discard things nobody has seen.
     */
    public function destroyRead(Request $request): RedirectResponse
    {
        $this->feed
            ->forUser($this->user($request), $this->workspaceId($request))
            ->whereNotNull('read_at')
            ->delete();

        return back()->with('success', 'Notificações lidas removidas.');
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function workspaceId(Request $request): ?int
    {
        $workspace = $request->attributes->get('currentWorkspace');

        return $workspace instanceof Workspace ? $workspace->id : null;
    }
}
