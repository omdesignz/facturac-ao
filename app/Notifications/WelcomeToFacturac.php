<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class WelcomeToFacturac extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $firstName = Str::of((string) ($notifiable->name ?? ''))->trim()->before(' ')->toString();

        $guide = config()->string('user-guide.quick_start');
        $path = public_path(ltrim($guide, '/'));

        $message = (new MailMessage)
            ->subject('Boas-vindas ao facturac.ao')
            ->greeting($firstName === '' ? 'Olá,' : "Olá, {$firstName}.")
            ->line('O seu email está confirmado. Prepare a empresa para emitir a primeira factura em cinco etapas.')
            ->line($this->steps())
            ->action('Preparar a minha empresa', route('onboarding'))
            ->line(new HtmlString('Acompanhe a configuração passo a passo no [guia ilustrado em PDF]('.url($guide).').'))
            ->line('Tem dúvidas? Responda a este email para falar com a nossa equipa.');

        if (is_file($path) && is_readable($path)) {
            $message->attach($path, ['as' => 'facturac-primeiros-passos.pdf', 'mime' => 'application/pdf']);
        }

        return $message;
    }

    /**
     * Keep the checklist in one Markdown block so the numbering survives rendering.
     */
    private function steps(): HtmlString
    {
        return new HtmlString(implode("\n", [
            '1. **Dados fiscais da empresa.** Confirme o NIF, a actividade e o regime de IVA.',
            '2. **Estabelecimento.** Confira a morada da sede e guarde o perfil da empresa.',
            '3. **Autenticação em dois passos.** Proteja a conta em [Definições → Segurança]('.route('settings.security').').',
            '4. **Chave do representante.** Abra [Ligação AGT]('.route('agt.connection.show').') e verifique a chave no seu dispositivo.',
            '5. **Série de facturas.** Escolha FT e o ano em que vai emitir. Confira os dados antes de aprovar o pedido.',
        ]));
    }
}
