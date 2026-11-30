<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;

it('resolves the brevo mailer to the Brevo API transport', function (): void {
    config(['services.brevo.key' => 'xkeysib-test']);

    $transport = Mail::mailer('brevo')->getSymfonyTransport();

    expect($transport)->toBeInstanceOf(BrevoApiTransport::class);
});

it('does not use brevo unless MAIL_MAILER selects it', function (): void {
    expect(config('mail.default'))->not->toBe('brevo');
});
