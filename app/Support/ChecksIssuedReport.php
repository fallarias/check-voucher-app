<?php

namespace App\Support;

use Carbon\CarbonInterface;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Builds the "Report of Checks Issued" workbook from the template
 * resources/templates/Report_of_Checks_Issued.xlsx (Sheet1, A1:G38 = one page).
 *
 * Page 1 is the template itself. Every further page is a copy of rows 1-38
 * (same merges, borders, fonts, number formats, row heights) placed directly
 * below the previous one: page 2 starts at row 39, page 3 at row 77, and so on.
 *
 * Each record is a plain array:
 *   date       string 'Y-m-d'   check date
 *   check_no   string
 *   dv_number  string
 *   payee      string
 *   nature     string           nature of payment (the voucher's particulars)
 *   amount     float            new_amount if set, otherwise amount
 *   cancelled  bool             the DV No., Payee, Nature of Payment and Amount columns read
 *                               "Cancelled"; Date and Check No. keep their real values;
 *                               a cancelled row adds nothing to the page total
 */
class ChecksIssuedReport
{
    public const TEMPLATE = 'resources/templates/Report_of_Checks_Issued.xlsx';

    public const PAGE_ROWS      = 38; // rows of one page, exactly like the template
    public const FIRST_DATA_ROW = 10;
    public const DATA_ROWS      = 21; // rows 10-30 of every page
    public const TOTAL_ROW      = 31;

    /** Text written in the 4 columns of a cancelled row. */
    private const CANCELLED_TEXT = 'Cancelled';

    /**
     * Print scale in percent, landscape. The template is about 10-12 inches wide at 100%
     * (its default font is Aptos Narrow), so it is scaled to fit the width of a landscape
     * Letter page. "Fit to" is not used on purpose: Excel ignores manual page breaks when
     * it is on. Change this number (or the orientation below) for another paper size.
     */
    public const PRINT_SCALE = 75;

    private const COLUMNS = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];

    /** Excel's largest column width. */
    private const MAX_COLUMN_WIDTH = 255;

    /**
     * Column widths are in "characters" of the workbook's default font (Aptos Narrow 11 in the
     * template). One character is taken as 6 pixels, the narrowest case, so the columns are
     * never calculated too small. The text is Times New Roman 11 pt = 14.67 px per em.
     */
    private const PX_PER_CHAR = 6.0;
    private const FONT_PX     = 14.667;
    private const PAD_PX      = 14.0; // cell margins + a small safety gap, so text never touches the border
    private const SAFETY      = 1.04; // 4% on top of the measured text width

    /** Times New Roman advance widths per 1000 em, ASCII 32-126 (the Times-Roman metrics). */
    private const TNR = [
        32 => 250, 33 => 333, 34 => 408, 35 => 500, 36 => 500, 37 => 833, 38 => 778, 39 => 333, 40 => 333, 41 => 333,
        42 => 500, 43 => 564, 44 => 250, 45 => 333, 46 => 250, 47 => 278, 48 => 500, 49 => 500, 50 => 500, 51 => 500,
        52 => 500, 53 => 500, 54 => 500, 55 => 500, 56 => 500, 57 => 500, 58 => 278, 59 => 278, 60 => 564, 61 => 564,
        62 => 564, 63 => 444, 64 => 921, 65 => 722, 66 => 667, 67 => 667, 68 => 722, 69 => 611, 70 => 556, 71 => 722,
        72 => 722, 73 => 333, 74 => 389, 75 => 722, 76 => 611, 77 => 889, 78 => 722, 79 => 722, 80 => 556, 81 => 722,
        82 => 667, 83 => 556, 84 => 611, 85 => 722, 86 => 722, 87 => 944, 88 => 722, 89 => 722, 90 => 611, 91 => 333,
        92 => 278, 93 => 333, 94 => 469, 95 => 500, 96 => 333, 97 => 444, 98 => 500, 99 => 444, 100 => 500, 101 => 444,
        102 => 333, 103 => 500, 104 => 500, 105 => 278, 106 => 278, 107 => 500, 108 => 278, 109 => 778, 110 => 500,
        111 => 500, 112 => 500, 113 => 500, 114 => 333, 115 => 389, 116 => 278, 117 => 500, 118 => 500, 119 => 722,
        120 => 500, 121 => 500, 122 => 444, 123 => 480, 124 => 200, 125 => 480, 126 => 541,
    ];

    /** @param array<int, array<string, mixed>> $records already sorted */
    public static function build(array $records, string $fundName, CarbonInterface $from, CarbonInterface $to): Spreadsheet
    {
        $spreadsheet = IOFactory::load(base_path(self::TEMPLATE));
        $ws          = $spreadsheet->getSheet(0);

        $chunks = array_chunk(array_values($records), self::DATA_ROWS);
        $pages  = max(1, count($chunks));

        $blueprint = self::blueprint($ws);

        // Widths are shared by every page: widen once, for the longest Payee and Nature of Payment
        $scale = self::fitColumns($ws, $records);

        // 1. Stack the extra pages (copies of rows 1-38 of the template)
        for ($p = 1; $p < $pages; $p++) {
            self::copyPage($ws, $blueprint, $p * self::PAGE_ROWS);
        }

        // 2. Fill every page
        $period = self::period($from, $to);

        for ($p = 0; $p < $pages; $p++) {
            self::fillPage($ws, $blueprint, $p, $pages, $chunks[$p] ?? [], $fundName, $period);
        }

        // 3. Printing: one page = one 38-row block
        $lastRow = $pages * self::PAGE_ROWS;

        for ($p = 1; $p < $pages; $p++) {
            $ws->setBreak('A' . ($p * self::PAGE_ROWS), Worksheet::BREAK_ROW);
        }

        $setup = $ws->getPageSetup();
        $setup->setPrintArea('A1:G' . $lastRow);
        $setup->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $setup->setFitToPage(false);
        $setup->setScale($scale);
        $setup->setHorizontalCentered(true);

        $ws->setSelectedCell('A1');

        return $spreadsheet;
    }

    /**
     * Widens column D (Payee) and column F (Nature of Payment is E:F merged) so the longest
     * text of the whole export fits on one line, in full. Template widths are the minimum.
     * Returns the print scale: 75% (PRINT_SCALE) for the template widths, lower when the
     * sheet got wider, so all columns still fit one page width.
     *
     * @throws \DomainException when a text needs more than Excel's largest column width
     */
    private static function fitColumns(Worksheet $ws, array $records): float|int
    {
        $width = fn (string $col) => max(0.0, (float) $ws->getColumnDimension($col)->getWidth());

        $templateTotal = 0.0;
        foreach (self::COLUMNS as $col) {
            $templateTotal += $width($col) > 0 ? $width($col) : 8.43;
        }

        $longest = [
            'payee'  => ['text' => '', 'units' => 0.0],
            'nature' => ['text' => '', 'units' => 0.0],
        ];

        foreach ($records as $rec) {
            if (! empty($rec['cancelled'])) {
                continue; // a cancelled row only shows the word "Cancelled" in these columns
            }

            foreach (['payee', 'nature'] as $key) {
                $units = self::textUnits((string) $rec[$key]);

                if ($units > $longest[$key]['units']) {
                    $longest[$key] = ['text' => (string) $rec[$key], 'units' => $units];
                }
            }
        }

        $payee  = $longest['payee'];
        $nature = $longest['nature'];

        // Payee: column D
        $d = max($width('D'), $payee['units']);

        if ($d > self::MAX_COLUMN_WIDTH) {
            throw new \DomainException(sprintf(
                'The Payee "%s" is too long for an Excel column (needs width %.0f, the most is %d).',
                mb_strimwidth($payee['text'], 0, 60, '...'), $d, self::MAX_COLUMN_WIDTH
            ));
        }

        // Nature of Payment: E:F merged, so widen F until E + F fits the text
        $e = $width('E');
        $f = $width('F');

        if ($nature['units'] > $e + $f) {
            $f = $nature['units'] - $e;
        }

        if ($f > self::MAX_COLUMN_WIDTH) {
            throw new \DomainException(sprintf(
                'The Nature of Payment "%s" is too long for an Excel column (needs width %.0f, the most is %d).',
                mb_strimwidth($nature['text'], 0, 60, '...'), $e + $f, self::MAX_COLUMN_WIDTH + $e
            ));
        }

        // Nothing to widen: the template stays exactly as it is, at the normal print scale
        if ($d <= $width('D') && $f <= $width('F')) {
            return self::PRINT_SCALE;
        }

        $ws->getColumnDimension('D')->setWidth(round($d, 2));
        $ws->getColumnDimension('F')->setWidth(round($f, 2));

        $newTotal = 0.0;
        foreach (self::COLUMNS as $col) {
            $w = $ws->getColumnDimension($col)->getWidth();
            $newTotal += $w > 0 ? $w : 8.43;
        }

        // 75% fits the template; every extra bit of width lowers it in proportion (Excel's minimum is 10%)
        return (int) max(10, min(self::PRINT_SCALE, floor(self::PRINT_SCALE * $templateTotal / $newTotal)));
    }

    /** Width in Excel column units that one line of this text needs (Times New Roman 11). */
    private static function textUnits(string $text): float
    {
        $em = 0.0;

        foreach (mb_str_split($text) as $ch) {
            $em += self::charWidth($ch);
        }

        return round((($em / 1000) * self::FONT_PX * self::SAFETY + self::PAD_PX) / self::PX_PER_CHAR, 2);
    }

    private static function charWidth(string $ch): int
    {
        $code = mb_ord($ch);

        if (isset(self::TNR[$code])) {
            return self::TNR[$code];
        }

        // accented letters (ñ, Ñ, é ...): use the width of the plain letter
        if (class_exists(\Normalizer::class)) {
            $base = \Normalizer::normalize($ch, \Normalizer::FORM_D);

            if ($base !== false && $base !== '' && isset(self::TNR[mb_ord($base)])) {
                return self::TNR[mb_ord($base)];
            }
        }

        return 944; // anything else: as wide as the widest letter (W), so it can only err on the safe side
    }

    /** "October 23-30, 2026" / "October 23 - November 25, 2026" (days padded like the template: 07) */
    public static function period(CarbonInterface $from, CarbonInterface $to): string
    {
        if ($from->isSameDay($to)) {
            return $from->format('F d, Y');
        }

        if ($from->year === $to->year && $from->month === $to->month) {
            return $from->format('F d') . '-' . $to->format('d, Y');
        }

        if ($from->year === $to->year) {
            return $from->format('F d') . ' - ' . $to->format('F d, Y');
        }

        return $from->format('F d, Y') . ' - ' . $to->format('F d, Y');
    }

    public static function sheetCount(int $records): int
    {
        return max(1, (int) ceil($records / self::DATA_ROWS));
    }

    /* ------------------------------------------------------------------ */

    /**
     * Everything one page of the template holds: per cell the style index and text,
     * the merged ranges and the row heights.
     */
    private static function blueprint(Worksheet $ws): array
    {
        $cells = [];

        for ($r = 1; $r <= self::PAGE_ROWS; $r++) {
            foreach (self::COLUMNS as $col) {
                $cell = $ws->getCell($col . $r);

                $cells[$col . $r] = [
                    'col'   => $col,
                    'row'   => $r,
                    'xf'    => $cell->getXfIndex(),
                    'value' => $cell->getValue(),
                ];
            }
        }

        $merges = [];
        foreach (array_keys($ws->getMergeCells()) as $range) {
            if (preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d+)$/', $range, $m) && (int) $m[4] <= self::PAGE_ROWS) {
                $merges[] = [$m[1], (int) $m[2], $m[3], (int) $m[4]];
            }
        }

        $heights = [];
        for ($r = 1; $r <= self::PAGE_ROWS; $r++) {
            $h = $ws->getRowDimension($r)->getRowHeight();
            if ($h !== null && $h > 0) {
                $heights[$r] = $h;
            }
        }

        return compact('cells', 'merges', 'heights');
    }

    /** Is this template cell part of the changing area (data rows and the total)? */
    private static function isDataCell(string $col, int $row): bool
    {
        $inRows = $row >= self::FIRST_DATA_ROW && $row < self::FIRST_DATA_ROW + self::DATA_ROWS;

        return ($inRows && in_array($col, ['A', 'B', 'C', 'D', 'E', 'G'], true))
            || ($row === self::TOTAL_ROW && $col === 'G');
    }

    private static function copyPage(Worksheet $ws, array $blueprint, int $offset): void
    {
        foreach ($blueprint['cells'] as $c) {
            $target = $ws->getCell($c['col'] . ($c['row'] + $offset));
            $target->setXfIndex($c['xf']);

            if ($c['value'] !== null && $c['value'] !== '' && ! self::isDataCell($c['col'], $c['row'])) {
                $target->setValueExplicit((string) $c['value'], DataType::TYPE_STRING);
            }
        }

        foreach ($blueprint['merges'] as [$c1, $r1, $c2, $r2]) {
            $ws->mergeCells($c1 . ($r1 + $offset) . ':' . $c2 . ($r2 + $offset));
        }

        foreach ($blueprint['heights'] as $r => $h) {
            $ws->getRowDimension($r + $offset)->setRowHeight($h);
        }
    }

    private static function fillPage(
        Worksheet $ws,
        array $blueprint,
        int $page,
        int $pages,
        array $records,
        string $fundName,
        string $period
    ): void {
        $o = $page * self::PAGE_ROWS;

        $text = fn (string $coord, string $value) => $ws->getCell($coord)->setValueExplicit($value, DataType::TYPE_STRING);

        // Header: period, fund (exactly as typed; the template keeps it bold), certification, page number
        $text('A' . (2 + $o), $period);
        $text('B' . (5 + $o), $fundName);

        $certification = (string) $blueprint['cells']['A33']['value'];
        $text('A' . (33 + $o), str_replace('______', (string) $pages, $certification));

        $pageLabel = (string) $blueprint['cells']['E37']['value'];
        $text('E' . (37 + $o), preg_replace('/Page\s*\d+/', sprintf('Page %02d', $page + 1), $pageLabel));

        // Data rows: empty first (page 1 still holds the template's sample rows)
        for ($i = 0; $i < self::DATA_ROWS; $i++) {
            $row = self::FIRST_DATA_ROW + $i + $o;

            foreach (['A', 'B', 'C', 'D', 'E', 'G'] as $col) {
                $ws->getCell($col . $row)->setValueExplicit(null, DataType::TYPE_NULL);
            }
        }

        // This page's own total: only its amounts, nothing from earlier pages, cancelled adds nothing
        $total = 0.0;

        foreach ($records as $i => $rec) {
            $row       = self::FIRST_DATA_ROW + $i + $o;
            $cancelled = ! empty($rec['cancelled']);

            [$y, $m, $d] = array_map('intval', explode('-', substr((string) $rec['date'], 0, 10)));
            $ws->getCell('A' . $row)->setValueExplicit(Date::formattedPHPToExcel($y, $m, $d), DataType::TYPE_NUMERIC);

            $ws->getCell('B' . $row)->setValueExplicit((string) $rec['check_no'], DataType::TYPE_STRING);

            if ($cancelled) {
                // DV No., Payee, Nature of Payment and Amount read "Cancelled" (text only, not summed)
                foreach (['C', 'D', 'E', 'G'] as $col) {
                    $ws->getCell($col . $row)->setValueExplicit(self::CANCELLED_TEXT, DataType::TYPE_STRING);
                }
                continue;
            }

            $ws->getCell('C' . $row)->setValueExplicit((string) $rec['dv_number'], DataType::TYPE_STRING);
            $ws->getCell('D' . $row)->setValueExplicit((string) $rec['payee'], DataType::TYPE_STRING);
            $ws->getCell('E' . $row)->setValueExplicit((string) $rec['nature'], DataType::TYPE_STRING);
            $ws->getCell('G' . $row)->setValueExplicit(round((float) $rec['amount'], 2), DataType::TYPE_NUMERIC);

            $total += round((float) $rec['amount'], 2);
        }

        $ws->getCell('G' . (self::TOTAL_ROW + $o))
            ->setValueExplicit(round($total, 2), DataType::TYPE_NUMERIC);
    }
}
