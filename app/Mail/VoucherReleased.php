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
                    'Voucher no.' => '#' . $this->voucher->id,
                    'Particulars' => new HtmlString(nl2br(e($this->voucher->particulars))),
                    'Amount'      => new HtmlString('&#8369; ' . number_format((float) $this->voucher->amount, 2)),
                ],
            ],
        );
    }
}
