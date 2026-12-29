<?php

namespace App\Http\Controllers;

use App\Models\AuditLogs;
use App\Support\ExcelColumnFit;
use App\Support\SecurityLogger;
use App\Support\VoucherLogSearch;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Excel export of the Voucher Logs page: ONE row per log, in the same order as the table (newest first).
 *
 *   prepare   POST (useForm). The page sends the search text it is showing (the page itself only holds
 *             one page of rows, so it cannot send ids). The text is kept in the session under a
 *             one-time token, and the reply is Inertia::location(download url), so the browser starts
 *             a normal download.
 *   download  GET. Takes the search text out of the session (once), reads every matching log on the
 *             server (App\Support\VoucherLogSearch, the same rule the page uses), builds the .xlsx,
 *             writes the security log entry and sends the file.
 *
 * Columns: DV No. | Check Number | Particulars | Message | Date. DV No., Check Number and
 * Particulars come from the log's voucher and are blank when there is none. DV No. and Check Number
 * are stored as text (leading zeros stay); Date is a real Excel date (Manila time).
 *
 * Sheet: row 1 title, row 2 export date and who exported, row 3 header (frozen, repeated on every
 * printed page, with filter buttons), then the data. Printed landscape, one page wide, with
 * "Page X of Y" in the footer.
 */
class VoucherLogExportController extends Controller
{
    /** Exact column labels, in this order. */
    private const HEADERS = ['DV No.', 'Check Number', 'Particulars', 'Message', 'Date'];

    /** Fixed column widths (chosen so the five columns print well on one landscape page). */
    private const WIDTHS = ['A' => 22, 'B' => 18, 'C' => 50, 'D' => 50, 'E' => 24];

    /** Columns whose long text wraps. */
    private const WRAPPED = ['C', 'D'];

    private const HEADER_ROW     = 3;
    private const FIRST_DATA_ROW = 4;

    /** How the Date cell looks, e.g. "Dec 29, 2026 01:12 PM". */
    private const EXCEL_DATE_FORMAT = 'mmm dd, yyyy hh:mm AM/PM';

    /** Font of the report (title, header and data rows). */
    private const FONT_NAME = 'Times New Roman';

    /** Text sizes in points. */
    private const TITLE_FONT_SIZE  = 18;
    private const HEADER_FONT_SIZE = 13;
    private const DATA_FONT_SIZE   = 12;

    /** ExcelColumnFit measures at this size (11 pt); widths are scaled from it. */
    private const MEASURED_FONT_SIZE = 11;

    /** Row heights in points. */
    private const HEADER_ROW_HEIGHT = 32;
    private const DATA_ROW_HEIGHT   = 24;

    /** Height of one extra wrapped line, and the padding above and below, for 12 pt text. */
    private const WRAP_LINE_HEIGHT = 16.5;
    private const WRAP_PADDING     = 7.5;

    /** Default font of the workbook (column width units are based on it, so it stays 11). */
    private const DEFAULT_FONT_NAME = 'Aptos Narrow';
    private const DEFAULT_FONT_SIZE = 11;

    /** Colors (RGB, no #). */
    private const BORDER_COLOR = '6B6B6B';
    private const HEADER_FILL  = '14274E';
    private const STRIPE_FILL  = 'DCE4F2';
    private const BLACK        = '000000';
    private const WHITE        = 'FFFFFF';

    /** Logs read from the database per query. */
    private const CHUNK = 2000;

    public function prepare(Request $request)
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $search = trim((string) ($data['search'] ?? ''));

        // Refuse right away when nothing matches, so the page can show the message
        if (! VoucherLogSearch::query($search)->exists()) {
            throw ValidationException::withMessages([
                'search' => 'There are no logs to export.',
            ]);
        }

        $token = Str::random(40);

        // Only the latest pending export is kept for this login
        $request->session()->put('voucher_log_export', ['token' => $token, 'search' => $search]);

        return Inertia::location(route('admin.voucher_logs.download', ['token' => $token]));
    }

    public function download(Request $request, string $token): BinaryFileResponse
    {
        $pending = $request->session()->pull('voucher_log_export');

        abort_unless(
            is_array($pending) && hash_equals((string) ($pending['token'] ?? ''), $token),
            410,
            'This export link has expired. Please click Export Excel again.'
        );

        // A large export takes longer than XAMPP's default time limit
        set_time_limit(300);

        $records = $this->records((string) ($pending['search'] ?? ''));

        abort_if(count($records) === 0, 404, 'No logs found for this export.');

        $user       = $request->user();
        $exportedAt = now('Asia/Manila');
        $path       = tempnam(sys_get_temp_dir(), 'vle_');

        try {
            $spreadsheet = $this->build($records, (string) $user->name, $exportedAt);
            IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
            $spreadsheet->disconnectWorksheets();

            // Only a file that was built successfully is logged (same as the Report of Checks Issued)
            SecurityLogger::record(
                $user->id,
                'export_voucher_logs',
                null,
                sprintf('Exported Voucher Logs to Excel (%d rows).', count($records)),
                [
                    'rows'        => count($records),
                    'exported_by' => $user->name,
                    'exported_at' => $exportedAt->toDateTimeString(),
                ]
            );
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }

        return response()
            ->download($path, 'Voucher_Logs_' . $exportedAt->format('Y-m-d_Hi') . '.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * Every log matching the search, newest first (highest log id first, like the table).
     *
     * @return array<int, array{0: string, 1: string, 2: string, 3: string, 4: ?Carbon}>
     *         DV No., Check Number, Particulars, Message, Date
     */
    private function records(string $search): array
    {
        $logs = VoucherLogSearch::query($search)
            ->select('audit_logs.id', 'audit_logs.voucher_id', 'audit_logs.message', 'audit_logs.created_at')
            ->with('voucher:id,dv_number,check_number,particulars')
            ->lazyByIdDesc(self::CHUNK, 'audit_logs.id', 'id');

        $records = [];

        foreach ($logs as $log) {
            // created_at is filled by the database; read as Manila time, like the logs page does
            $created = $log->getRawOriginal('created_at');

            $records[] = [
                (string) $log->voucher?->dv_number,
                (string) $log->voucher?->check_number,
                (string) $log->voucher?->particulars,
                (string) $log->message,
                $created ? Carbon::parse($created, 'Asia/Manila') : null,
            ];
        }

        return $records;
    }

    /** @param array<int, array> $records already in table order */
    private function build(array $records, string $exportedBy, Carbon $exportedAt): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName(self::DEFAULT_FONT_NAME)->setSize(self::DEFAULT_FONT_SIZE);

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Voucher Logs');

        foreach (self::WIDTHS as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $headerRow = self::HEADER_ROW;
        $first     = self::FIRST_DATA_ROW;
        $lastRow   = $first + count($records) - 1;

        // Title and "who / when" lines
        $sheet->setCellValueExplicit('A1', 'Voucher Logs', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit(
            'A2',
            'Exported ' . $exportedAt->format('M d, Y h:i A') . ' by ' . $exportedBy,
            DataType::TYPE_STRING
        );
        $sheet->mergeCells('A1:E1');
        $sheet->mergeCells('A2:E2');
        $sheet->getStyle('A1:E2')->applyFromArray([
            'font'      => ['name' => self::FONT_NAME, 'size' => self::DATA_FONT_SIZE, 'color' => ['rgb' => self::BLACK]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle('A1')->getFont()->setSize(self::TITLE_FONT_SIZE)->setBold(true);
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->getRowDimension(2)->setRowHeight(20);

        // Header row
        $sheet->fromArray(self::HEADERS, null, 'A' . $headerRow);

        // One row per log. Text is always written as text (never as a formula), so a value that
        // starts with "=" or "+" stays plain text, and DV / check numbers keep their leading zeros.
        foreach ($records as $n => [$dv, $check, $particulars, $message, $date]) {
            $row = $first + $n;

            $sheet->setCellValueExplicit("A{$row}", $dv, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B{$row}", $check, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$row}", $particulars, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D{$row}", $message, DataType::TYPE_STRING);

            if ($date) {
                $sheet->setCellValueExplicit("E{$row}", ExcelDate::PHPToExcel($date), DataType::TYPE_NUMERIC);
            }

            // A fixed row height does not grow by itself, so give wrapped rows the height of their lines
            $lines = max(
                $this->lineCount($particulars, self::WIDTHS['C']),
                $this->lineCount($message, self::WIDTHS['D'])
            );

            $sheet->getRowDimension($row)->setRowHeight(
                max(self::DATA_ROW_HEIGHT, $lines * self::WRAP_LINE_HEIGHT + self::WRAP_PADDING)
            );
        }

        // Whole table: borders and centering
        $sheet->getStyle("A{$headerRow}:E{$lastRow}")->applyFromArray([
            'font'      => ['name' => self::FONT_NAME, 'size' => self::DATA_FONT_SIZE, 'color' => ['rgb' => self::BLACK]],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_COLOR]]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);

        foreach (self::WRAPPED as $col) {
            $sheet->getStyle("{$col}{$first}:{$col}{$lastRow}")->getAlignment()->setWrapText(true);
        }

        $sheet->getStyle("A{$first}:B{$lastRow}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->getStyle("E{$first}:E{$lastRow}")->getNumberFormat()->setFormatCode(self::EXCEL_DATE_FORMAT);

        // Stripe on every second data row (the first one stays white)
        for ($row = $first + 1; $row <= $lastRow; $row += 2) {
            $sheet->getStyle("A{$row}:E{$row}")->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB(self::STRIPE_FILL);
        }

        // Header style: 13 pt bold white on navy
        $sheet->getStyle("A{$headerRow}:E{$headerRow}")->applyFromArray([
            'font'      => ['size' => self::HEADER_FONT_SIZE, 'bold' => true, 'color' => ['rgb' => self::WHITE]],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::HEADER_FILL]],
            'alignment' => ['wrapText' => true],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(self::HEADER_ROW_HEIGHT);

        $sheet->freezePane('A' . $first);
        $sheet->setAutoFilter("A{$headerRow}:E{$lastRow}");

        // Printing: landscape, one page wide, header row on every page, "Page X of Y"
        $setup = $sheet->getPageSetup();
        $setup->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $setup->setFitToPage(true);
        $setup->setFitToWidth(1);
        $setup->setFitToHeight(0); // as many pages tall as needed
        $setup->setPrintArea("A1:E{$lastRow}");
        $setup->setRowsToRepeatAtTopByStartAndEnd($headerRow, $headerRow);
        $setup->setHorizontalCentered(true);

        $sheet->getPageMargins()
            ->setLeft(0.4)
            ->setRight(0.4)
            ->setTop(0.6)
            ->setBottom(0.7)
            ->setHeader(0.3)
            ->setFooter(0.3);

        $sheet->getHeaderFooter()->setOddFooter('&CPage &P of &N');

        $sheet->setSelectedCell('A1');

        return $spreadsheet;
    }

    /** How many lines this text takes when Excel wraps it word by word in a column of this width. */
    private function lineCount(string $text, float $width): int
    {
        $scale = self::DATA_FONT_SIZE / self::MEASURED_FONT_SIZE;
        $fits  = fn (string $line) => ExcelColumnFit::units($line) * $scale <= $width;
        $lines = 0;

        foreach (preg_split('/\R/u', $text) ?: [''] as $paragraph) {
            $lines++;

            if ($fits($paragraph)) {
                continue;
            }

            $line = '';

            foreach (explode(' ', $paragraph) as $word) {
                $try = $line === '' ? $word : "{$line} {$word}";

                if ($fits($try)) {
                    $line = $try;
                    continue;
                }

                if ($line !== '') {
                    $lines++;
                }

                // a single word wider than the column is broken over several lines
                $lines += max(0, (int) ceil(ExcelColumnFit::units($word) * $scale / $width) - 1);
                $line = $word;
            }
        }

        return $lines;
    }
}
