<?php

namespace App\Notifications;

use App\Models\CatalogueItem;
use App\Models\Establishment;
use App\Models\StockLevel;
use App\Models\User;
use App\Models\Workspace;
use App\NotificationTopic;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;

class StockRanLow extends WorkspaceNotification
{
    public function __construct(
        public readonly string $itemCode,
        public readonly string $itemName,
        public readonly string $establishmentName,
        public readonly string $quantity,
        public readonly string $reorderLevel,
        public readonly string $unitOfMeasure,
        public readonly int $workspace,
        public readonly ?string $place = null,
        public readonly ?string $article = null,
    ) {
        parent::__construct();
    }

    public static function fromLevel(
        CatalogueItem $item,
        Establishment $establishment,
        int $quantityUnits,
        int $reorderUnits,
    ): self {
        $scale = 10 ** $item->stock_scale;

        return new self(
            itemCode: $item->code,
            itemName: $item->name,
            establishmentName: $establishment->name,
            quantity: number_format($quantityUnits / $scale, $item->stock_scale, ',', ' '),
            reorderLevel: number_format($reorderUnits / $scale, $item->stock_scale, ',', ' '),
            unitOfMeasure: $item->unit_of_measure,
            workspace: $item->workspace_id,
            place: $establishment->public_id,
            article: $item->public_id,
        );
    }

    public function sendToWorkspace(Workspace $workspace, ?User $except = null): void
    {
        if ($workspace->id !== $this->workspace) {
            return;
        }

        $recipients = $workspace->users()->wherePivot('is_active', true)
            ->when($except, fn ($query) => $query->where('users.id', '!=', $except->id))->get();
        Notification::send($recipients, $this);
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof User || ! in_array($channel, $notifiable->notificationChannels($this->topic()), true)) {
            return false;
        }
        $membership = $notifiable->workspaceMemberships()->where('workspace_id', $this->workspace)->where('is_active', true)->first();

        return $membership && $this->topic()->isFor($membership->role)
            && StockLevel::query()->where('workspace_id', $this->workspace)
                ->whereHas('establishment', fn ($query) => $query->where('public_id', $this->place)->where('is_active', true))
                ->whereHas('catalogueItem', fn ($query) => $query->where('public_id', $this->article)
                    ->where('is_active', true)->where('tracks_stock', true)
                    ->whereColumn('stock_levels.quantity_units', '<=', 'catalogue_items.reorder_level_units'))
                ->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Artigo no nível de reposição')
            ->line('Um artigo atingiu o mínimo definido para reposição.')
            ->line('Consulte a quantidade disponível no estabelecimento e reveja as compras anteriores antes de encomendar.')
            ->action('Ver stock', (string) $this->url());
    }

    public function topic(): NotificationTopic
    {
        return NotificationTopic::StockLow;
    }

    public function title(): string
    {
        return "{$this->itemName} no nível de reposição";
    }

    public function body(): string
    {
        return "{$this->establishmentName}: restam {$this->quantity} {$this->unitOfMeasure} "
            ."(mínimo {$this->reorderLevel}).";
    }

    public function url(): ?string
    {
        return route('stock.index', ['search' => $this->itemCode, 'establishment' => $this->place]);
    }

    public function workspaceId(): ?int
    {
        return $this->workspace;
    }

    /**
     * One notice per article and place until it is restocked.
     *
     * Selling five more of something already below the line is not five pieces
     * of news.
     */
    public function dedupeKey(): ?string
    {
        return 'stock_low:'.($this->article ?? $this->itemCode).':'.($this->place ?? $this->establishmentName);
    }
}
