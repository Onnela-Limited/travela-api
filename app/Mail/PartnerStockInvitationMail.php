<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class PartnerStockInvitationMail extends Mailable
{
    public function __construct(public readonly string $bundle, public readonly string $checkoutUrl) {}

    public function build(): static
    {
        return $this->subject('Claim your Travela eSIM')
            ->html('<p>A Travela partner reserved a prepaid '.e($this->bundle).' eSIM for you.</p>'
                .'<p>Complete checkout to link the eSIM to your Travela account. Your partner has covered the cost.</p>'
                .'<p><a href="'.e($this->checkoutUrl).'">Claim your eSIM</a></p><p>This link expires in 7 days.</p>');
    }
}
