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

        $guide = config('user-guide.quick_start');
        $path = public_path(ltrim($guide, '/'));

        $message = (new MailMessage)
            ->subject('Boas-vindas ao facturac.ao')
            ->greeting($firstName === '' ? 'Olá,' : "Olá, {$firstName}.")
            ->line('O seu email está confirmado. Prepare a empresa para emitir a primeira factura em três passos.')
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
     * The steps as one Markdown list, so they read as a sequence rather than
     * three loose paragraphs. A plain line would have its line breaks folded
     * into spaces.
     */
    private function steps(): HtmlString
    {
        return new HtmlString(implode("\n", [
            '1. **Dados da empresa.** Confirme o NIF, a actividade, o regime de IVA e a morada da sede.',
            '2. **Segurança da conta.** Active a autenticação em dois passos em [Definições → Segurança]('.route('settings.security').').',
            '3. **[Ligação à AGT]('.route('agt.connection.show').').** Verifique a chave do representante e confirme a série de facturas (FT) para o ano actual.',
        ]));
    }
}
