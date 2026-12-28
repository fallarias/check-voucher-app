<?php

namespace App\Mail;

use App\Models\Vouchers;
use App\Support\Names;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\HtmlString;

class VoucherReleased extends Mailable
{
    use Queueable, SerializesModels;

    /** Colors and wording for each status (from voucherEmailHtml). */
    private const THEMES = [
        'received' => [
            'tone'     => '#2563b8',
            'soft'     => '#e6effb',
            'badge'    => 'Received',
            'subject'  => 'Received',
            'headline' => 'Your voucher has been received',
            'message'  => 'Your voucher has been received and is currently being processed. You will be notified once the processing is complete.',
        ],
        'release' => [
            'tone'     => '#c27a12',
            'soft'     => '#fdf3e0',
            'badge'    => 'Released',
            'subject'  => 'Ready for Release',
            'headline' => 'Your check is ready for release',
            'message'  => 'Your voucher has been processed and your check is now ready for release. Kindly claim it at the Municipal Treasurer’s Office at your earliest convenience. Thank you for your patience and understanding.',
        ],
        'to be advise' => [
            'tone'     => '#2563b8',
            'soft'     => '#e3f4ec',
            'badge'    => 'To Be Advise',
            'subject'  => 'Proceeding to be advise',
            'headline' => 'Your voucher has been proceeding to be advise',
            'message'  => 'Your voucher has been proceed to be advised. You will be notified again once the check is ready to be release.',
        ],
        'completed' => [
            'tone'     => '#23805a',
            'soft'     => '#e3f4ec',
            'badge'    => 'Completed',
            'subject'  => 'Completed',
            'headline' => 'Your voucher has been completed',
            'message'  => 'Your voucher has been released and the transaction is now complete. Thank you for your patience and understanding.',
        ],
    ];

    /** $status is 'received', 'release' or 'completed' */
    public function __construct(public Vouchers $voucher, public string $status = 'release')
    {
    }

    private function theme(): array
    {
        return self::THEMES[$this->status] ?? self::THEMES['completed'];
    }

    /**
     * No new_amount saved: one "Amount" row with the voucher's amount (as before).
     * new_amount saved: "Original Amount" (amount) and "Updated Amount" (new_amount).
     */
    private function amountRows(): array
    {
        $peso = fn ($n) => new HtmlString('&#8369; ' . number_format((float) $n, 2));

        $new = $this->voucher->new_amount;

        if ($new === null || trim((string) $new) === '') {
            return ['Amount' => $peso($this->voucher->amount)];
        }

        return [
            'Original Amount' => $peso($this->voucher->amount),
            'Updated Amount'  => $peso($new),
        ];
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Voucher #{$this->voucher->id} {$this->theme()['subject']}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.release',
            text: 'emails.release-text',
            with: [
                't'    => $this->theme(),
                'name' => Names::title($this->voucher->payee_name),
                // Plain strings are escaped by Blade; HtmlString is output as-is (already escaped here)
                'rows' => [
                    'Check No.' => '#' . $this->voucher->check_number,
                    'Particulars' => new HtmlString(nl2br(e($this->voucher->particulars))),
                    ...$this->amountRows(),
                ],
            ],
        );
    }
}
