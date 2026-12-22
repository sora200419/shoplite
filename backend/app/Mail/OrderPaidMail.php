<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * "Your order is paid", queued by App\Support\OrderPayment after the payment commits and sent by
 * Horizon's worker through SMTP (Mailpit in development; its timeout is in config/mail.php).
 * The job keeps only the order id (SerializesModels) and loads the order again when it runs.
 */
class OrderPaidMail extends Mailable
{
    use Queueable, SerializesModels;

    /** Attempts in all; after the last, the job goes to failed_jobs (visible in Horizon). */
    public int $tries = 3;

    /** @var list<int> seconds to wait before the 2nd and the 3rd attempt */
    public array $backoff = [10, 60];

    /** Seconds one attempt may take (the SMTP connection itself times out after 5). */
    public int $timeout = 30;

    public function __construct(public Order $order) {}

    /**
     * Text for one line or table cell of the Markdown email, shown exactly as written: every ASCII
     * punctuation character becomes a numeric HTML entity, so the text can add no HTML, link,
     * image, emphasis, code or table cell (Markdown does not parse entities as syntax); control
     * characters and line breaks become spaces. The plain-text part decodes the entities again.
     */
    public static function literal(string $text): string
    {
        $flat = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '';

        return preg_replace_callback(
            '/[!-\/:-@\[-`{-~]/',
            fn (array $char): string => '&#'.ord($char[0]).';',
            $flat,
        ) ?? '';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "ShopLite order #{$this->order->id} is paid");
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.order-paid',
            with: [
                'order' => $this->order->loadMissing('items'),
                'url' => rtrim((string) config('shoplite.spa_url'), '/')."/orders/{$this->order->id}",
            ],
        );
    }
}
