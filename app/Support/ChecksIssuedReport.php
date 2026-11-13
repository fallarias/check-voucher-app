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
 *   cancelled  bool             writes "Cancelled" in the DV No. column, adds nothing to the total
 */
class ChecksIssuedReport
{
    public const TEMPLATE = 'resources/templates/Report_of_Checks_Issued.xlsx';

    public const PAGE_ROWS      = 38; // rows of one page, exactly like the template
    public const FIRST_DATA_ROW = 10;
    public const DATA_ROWS      = 21; // rows 10-30 of every page
    public const TOTAL_ROW      = 31;

    /**
     * Print scale in percent, landscape. The template is about 10-12 inches wide at 100%
     * (its default font is Aptos Narrow), so it is scaled to fit the width of a landscape
     * Letter page. "Fit to" is not used on purpose: Excel ignores manual page breaks when
     * it is on. Change this number (or the orientation below) for another paper size.
     */
    public const PRINT_SCALE = 75;

    private const COLUMNS = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];

    /** @param array<int, array<string, mixed>> $records already sorted */
    public static function build(array $records, string $fundName, CarbonInterface $from, CarbonInterface $to): Spreadsheet
    {
        $spreadsheet = IOFactory::load(base_path(self::TEMPLATE));
        $ws          = $spreadsheet->getSheet(0);

        $chunks = array_chunk(array_values($records), self::DATA_ROWS);
        $pages  = max(1, count($chunks));

        $blueprint = self::blueprint($ws);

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
        $setup->setScale(self::PRINT_SCALE);
        $setup->setHorizontalCentered(true);

        $ws->setSelectedCell('A1');

        return $spreadsheet;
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
                $ws->getCell('C' . $row)->setValueExplicit('Cancelled', DataType::TYPE_STRING);
                continue; // payee, nature of payment and amount stay empty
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
