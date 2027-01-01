<?php

namespace App\Notifications;

use App\NotificationTopic;

final class NotificationContent
{
    /** These three notices originally stored event data without display text or a topic. */
    public const EVENTS = [
        'subscription_activated' => [SubscriptionActivated::class, NotificationTopic::BillingActivity],
        'data_import_completed' => [DataImportCompleted::class, NotificationTopic::ImportCompleted],
        'account_accessed_by_support' => [AccountAccessedBySupport::class, NotificationTopic::SupportAccess],
    ];

    /**
     * Keep an event's original copy. Older unscoped events get a safe description
     * without a company name, amounts, support notes or identifiers.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function complete(string $class, array $data): array
    {
        foreach (self::EVENTS as $event => [$notification, $topic]) {
            if ($class !== $notification && ($data['type'] ?? null) !== $event) {
                continue;
            }

            [$title, $body, $tone] = match ($topic) {
                NotificationTopic::BillingActivity => ['Pagamento confirmado', 'Consulte o histórico em Plano e cobrança.', 'success'],
                NotificationTopic::ImportCompleted => ['Importação concluída', 'Consulte o resultado no histórico de importações.', 'success'],
                NotificationTopic::SupportAccess => ['A equipa de apoio acedeu à sua conta', 'Se não pediu ajuda, reveja a segurança da sua conta.', 'warning'],
            };
            $data['topic'] ??= $topic->value;
            $data['tone'] ??= $tone;
            $data['title'] = self::title($data) ?? $title;
            if (! is_string($data['body'] ?? null) || trim($data['body']) === '') {
                $data['body'] = $body;
            }

            break;
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function title(array $data): ?string
    {
        $title = is_string($data['title'] ?? null) ? trim($data['title']) : '';

        return $title === '' || $title === 'Notificação' ? null : $title;
    }
}
