<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Code à usage unique envoyé par e-mail (canal configuré ; SMS BLOQUÉ). Le code n'est jamais journalisé côté application. */
class VerificationCodeMail extends Mailable
{
    public function __construct(public string $code, public string $purpose) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Votre code de vérification — '.config('donigo.brand_name'));
    }

    public function content(): Content
    {
        $why = $this->purpose === 'payout_account' ? 'confirmer la modification de votre compte de versement' : 'vérifier votre adresse e-mail';

        return new Content(htmlString: '<p>Bonjour,</p><p>Votre code pour '.e($why).' est : <strong style="font-size:20px;letter-spacing:4px">'.e($this->code).'</strong></p><p>Il expire dans 10 minutes et ne peut servir qu\'une fois. Si vous n\'êtes pas à l\'origine de cette demande, ignorez ce message.</p>');
    }
}
