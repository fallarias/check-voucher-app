<?php

namespace Database\Seeders;

use App\Models\Documents;
use App\Models\Fund;
use App\Models\Offices;
use App\Models\Vouchers;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Adds 100 sample vouchers, all with status "received" (shown as Processing).
 *
 * - Uses only offices, documents and funds that already exist (nothing is created).
 *   Funds, document types and offices are each spread evenly over the vouchers, in a mixed order.
 * - Safe to run more than once: vouchers whose dv_number already exists are skipped.
 * - check_number and new_amount stay empty (check numbers are only given to "release" rows,
 *   and none are created now). To change the status mix, edit STATUS_COUNTS.
 * - date_check is filled on every row because the column is NOT NULL in the migration.
 * - The data is generated from a fixed seed, so every run builds the same 100 vouchers.
 *
 * Run:  php artisan db:seed --class=VouchersSeeder
 */
class VouchersSeeder extends Seeder
{
    private const TOTAL = 100;
    private const SEED  = 20261109;

    /** How many vouchers per stored status (must add up to TOTAL). */
    private const STATUS_COUNTS = [
        'received' => 100, // shown as "Processing" in the app
    ];

    /** Each prefix is numbered 0001, 0002, ... on its own. */
    private const DV_PREFIXES = ['200-2026-12', '123-2026-12', '150-2026-12'];

    /** First check number handed out; moves up if a number is already used. */
    private const FIRST_CHECK = 45101;

    /** Same shape as the app's id_number (e.g. 200-2026-10-0066). One name per ID number. */
    private const SUBMITTERS = [
        ['id_number' => '200-2023-05-0008', 'name' => 'Maria Lourdes Santos',  'email' => 'maria.santos@example.com'],
        ['id_number' => '200-2024-06-0012', 'name' => 'Roberto Villanueva',    'email' => 'roberto.villanueva@example.com'],
        ['id_number' => '200-2025-01-0034', 'name' => 'Angelica Ramos',        'email' => 'angelica.ramos@example.com'],
        ['id_number' => '200-2026-10-0066', 'name' => 'Catherine Mendoza',     'email' => 'catherine.mendoza@example.com'],
        ['id_number' => '123-2022-03-0019', 'name' => 'Eduardo Manalo',        'email' => 'eduardo.manalo@example.com'],
        ['id_number' => '123-2025-08-0021', 'name' => 'Rosalinda Tolentino',   'email' => 'rosalinda.tolentino@example.com'],
        ['id_number' => '123-2026-01-0003', 'name' => 'Marvin Agbayani',       'email' => 'marvin.agbayani@example.com'],
        ['id_number' => '150-2024-09-0027', 'name' => 'Jocelyn Pagulayan',     'email' => 'jocelyn.pagulayan@example.com'],
        ['id_number' => '150-2025-04-0015', 'name' => 'Dennis Macaraeg',       'email' => 'dennis.macaraeg@example.com'],
        ['id_number' => '300-2025-11-0001', 'name' => 'Imelda Dumlao',         'email' => 'imelda.dumlao@example.com'],
        ['id_number' => '300-2026-02-0007', 'name' => 'Jerome Bautista',       'email' => 'jerome.bautista@example.com'],
        ['id_number' => '300-2026-05-0011', 'name' => 'Cristina Taguiam',      'email' => 'cristina.taguiam@example.com'],
    ];

    private const FIRST_NAMES = [
        'Juan', 'Maria', 'Jose', 'Ana', 'Pedro', 'Luz', 'Ramon', 'Teresita', 'Antonio', 'Josefina',
        'Benjamin', 'Elena', 'Rodrigo', 'Marites', 'Fernando', 'Cristina', 'Eduardo', 'Rosario', 'Alberto', 'Lourdes',
        'Mario', 'Gloria', 'Domingo', 'Corazon', 'Rolando', 'Imelda', 'Arnel', 'Jocelyn', 'Dennis', 'Maricel',
    ];

    private const LAST_NAMES = [
        'Dela Cruz', 'Reyes', 'Garcia', 'Aquino', 'Bautista', 'Navarro', 'Castillo', 'Ocampo', 'Pascual', 'Villareal',
        'Santos', 'Ramos', 'Mendoza', 'Domingo', 'Salazar', 'Flores', 'Torres', 'Lopez', 'Gonzales', 'Cabrera',
        'Soriano', 'Tolentino', 'Valdez', 'Mercado', 'Macaraeg', 'Agbayani', 'Pagulayan', 'Dumlao', 'Taguiam', 'Binuya',
    ];

    /** [name, email slug]. Payee emails always end in example.com, so nothing real is ever emailed. */
    private const BUSINESSES = [
        ['Mabuhay Office Supplies Trading',     'mabuhaysupplies'],
        ['Cagayan Valley Hardware',             'cvhardware'],
        ['Isabela Fuel and Lubricants Depot',   'isabelafuel'],
        ['Santiago Printing Press',             'santiagoprinting'],
        ['Golden Harvest Catering Services',    'goldenharvest'],
        ['Northern Luzon Auto Parts',           'nlautoparts'],
        ['Tuguegarao Medical Supply',           'tugmedsupply'],
        ['Prime Tech Computer Center',          'primetech'],
        ['Sierra Madre Construction Supply',    'sierramadresupply'],
        ['Alpha Security and Investigation Agency', 'alphasecurity'],
    ];

    private const MONTHS = ['August 2026', 'September 2026', 'October 2026', 'November 2026'];

    /**
     * Particulars templates. {m} = a month, {x} = one of the category's options.
     * 'range' is the peso range for that kind of expense.
     */
    private const CATEGORIES = [
        [
            'range'     => [3000, 60000],
            'templates' => [
                'Payment of electric bill for the month of {m}',
                'Payment of water bill for the month of {m}',
                'Payment of telephone and internet charges for the month of {m}',
            ],
        ],
        [
            'range'     => [4000, 45000],
            'templates' => [
                'Payment for office supplies and materials for {m}',
                'Payment for janitorial supplies for the month of {m}',
                'Payment for printing of {x}',
                'Payment for medical supplies, {x}',
            ],
            'options'   => ['forms and official receipts', 'barangay IDs and certificates', 'rural health unit', 'municipal health office'],
        ],
        [
            'range'     => [2500, 25000],
            'templates' => [
                'Reimbursement of travel expenses for official seminar, {x}, {m}',
                'Reimbursement of representation expenses, {m}',
            ],
            'options'   => ['Tuguegarao City', 'Ilagan City', 'Cauayan City', 'Baguio City', 'Manila'],
        ],
        [
            'range'     => [8000, 70000],
            'templates' => [
                'Payment for repair and maintenance of {x}',
                'Payment for fuel and lubricants for the month of {m}',
            ],
            'options'   => ['service vehicle (Toyota Hilux)', 'municipal ambulance', 'dump truck', 'backhoe loader'],
        ],
        [
            'range'     => [40000, 350000],
            'templates' => [
                'Payment for construction materials, {x}',
                'Progress billing for {x}',
            ],
            'options'   => ['barangay covered court rehabilitation', 'farm-to-market road', 'drainage canal improvement', 'public market repairs', 'school building repair'],
        ],
        [
            'range'     => [5000, 80000],
            'templates' => [
                'Payment for security services for the month of {m}',
                'Payment for catering services during the {x}',
                'Payment of honoraria for resource speakers, {x}',
            ],
            'options'   => ['livelihood training program', 'municipal employees\' general assembly', 'youth leadership seminar', 'foundation day celebration'],
        ],
        [
            'range'     => [20000, 150000],
            'templates' => [
                'Payment for laptop and printer, {x}',
                'Payment for air-conditioning unit, {x}',
                'Payment for CCTV installation, {x}',
            ],
            'options'   => ['MIS office', 'treasurer\'s office', 'municipal hall', 'public market'],
        ],
        [
            'range'     => [3000, 100000],
            'templates' => [
                'Cash advance for {x}',
                'Liquidation of cash advance for {x}',
            ],
            'options'   => ['municipal sports festival', 'foundation day celebration', 'disaster response operations', 'barangay assembly day'],
        ],
    ];

    public function run(): void
    {
        // 1. All three lookup tables must have rows. Nothing is created here.
        $empty = [];
        if (! Offices::query()->exists()) {
            $empty[] = 'offices';
        }
        if (! Documents::query()->exists()) {
            $empty[] = 'documents';
        }
        if (! Fund::query()->exists()) {
            $empty[] = 'funds';
        }

        if ($empty) {
            $this->command->error(
                'VouchersSeeder stopped: the ' . implode(', ', $empty) . ' table'
                . (count($empty) > 1 ? 's are' : ' is') . ' empty. '
                . 'Add at least one row to ' . (count($empty) > 1 ? 'each' : 'it') . ', then run the seeder again.'
            );

            return;
        }

        $officeIds   = Offices::orderBy('id')->pluck('id')->all();
        $documentIds = Documents::orderBy('id')->pluck('id')->all();
        $fundIds     = Fund::orderBy('id')->pluck('id')->all();

        // 2. Build the 100 rows. Fixed seed = the same input always gives the same dv_numbers.
        mt_srand(self::SEED);

        $officeSeq   = $this->spread($officeIds, self::TOTAL);
        $documentSeq = $this->spread($documentIds, self::TOTAL);
        $fundSeq     = $this->spread($fundIds, self::TOTAL);

        $statusSeq = [];
        foreach (self::STATUS_COUNTS as $status => $count) {
            $statusSeq = array_merge($statusSeq, array_fill(0, $count, $status));
        }
        shuffle($statusSeq);

        $counters = array_fill_keys(self::DV_PREFIXES, 0);
        $base     = Carbon::create(2026, 12, 1)->startOfDay(); // a Tuesday
        $rows     = [];

        for ($i = 0; $i < self::TOTAL; $i++) {
            $prefix = self::DV_PREFIXES[$i % count(self::DV_PREFIXES)];
            $dv     = sprintf('%s-%04d', $prefix, ++$counters[$prefix]);

            $submitter = self::SUBMITTERS[mt_rand(0, count(self::SUBMITTERS) - 1)];
            $payee     = $this->payee();
            [$amount, $particulars] = $this->expense();

            $rows[] = [
                'id_number'    => $submitter['id_number'],
                'submitted_by' => $submitter['name'],
                'email'        => $submitter['email'],
                'office_id'    => $officeSeq[$i],
                'document_id'  => $documentSeq[$i],
                'fund_id'      => $fundSeq[$i],
                'particulars'  => $particulars,
                'amount'       => number_format($amount, 2, '.', ''),
                'new_amount'   => null,
                'payee_name'   => $payee['name'],
                'payee_email'  => $payee['email'],
                'status'       => $statusSeq[$i],
                'check_number' => null, // filled below, release only
                'dv_number'    => $dv,
                // NOT NULL column, so every status gets a date
                'date_check'   => $base->copy()->addWeekdays(mt_rand(0, 14))->format('Y-m-d H:i:s'),
            ];
        }

        mt_srand(); // back to a random seed for the rest of the app

        // 3. Skip dv_numbers that are already in the table.
        $existing = Vouchers::whereIn('dv_number', array_column($rows, 'dv_number'))
            ->pluck('dv_number')
            ->all();

        $toCreate = array_values(array_filter(
            $rows,
            fn (array $row) => ! in_array($row['dv_number'], $existing, true)
        ));

        // 4. Check numbers: release only, 7 digits, never one that is already used.
        $taken = array_flip(
            Vouchers::whereNotNull('check_number')->pluck('check_number')->map(fn ($n) => (string) $n)->all()
        );
        $next = self::FIRST_CHECK;

        foreach ($toCreate as &$row) {
            if ($row['status'] !== 'release') {
                continue;
            }

            do {
                $check = sprintf('%07d', $next++);
            } while (isset($taken[$check]));

            $taken[$check]       = true;
            $row['check_number'] = $check;
        }
        unset($row);

        // 5. Save with Eloquent (respects $fillable); all or nothing.
        DB::transaction(function () use ($toCreate) {
            foreach ($toCreate as $row) {
                Vouchers::create($row);
            }
        });

        $byStatus = array_count_values(array_column($toCreate, 'status'));

        $this->command->info(
            'VouchersSeeder: added ' . count($toCreate) . ' voucher(s), skipped ' . count($existing)
            . ' that already existed (same dv_number).'
        );

        foreach (array_keys(self::STATUS_COUNTS) as $status) {
            $this->command->line(sprintf('  %-13s %d', $status, $byStatus[$status] ?? 0));
        }
    }

    /**
     * $n values taken from $ids in turn (every id used about the same number of times),
     * then shuffled so the order looks mixed.
     */
    private function spread(array $ids, int $n): array
    {
        $list = [];
        for ($i = 0; $i < $n; $i++) {
            $list[] = $ids[$i % count($ids)];
        }

        shuffle($list);

        return $list;
    }

    /** A person (most of the time) or a business. */
    private function payee(): array
    {
        if (mt_rand(1, 100) <= 20) {
            [$name, $slug] = self::BUSINESSES[mt_rand(0, count(self::BUSINESSES) - 1)];

            return ['name' => $name, 'email' => "accounting@{$slug}.example.com"];
        }

        $first = self::FIRST_NAMES[mt_rand(0, count(self::FIRST_NAMES) - 1)];
        $last  = self::LAST_NAMES[mt_rand(0, count(self::LAST_NAMES) - 1)];
        $slug  = fn (string $s) => strtolower(preg_replace('/[^a-z]/i', '', $s));

        return [
            'name'  => "{$first} {$last}",
            'email' => $slug($first) . '.' . $slug($last) . '@example.com',
        ];
    }

    /** [amount, particulars] for one random kind of expense. */
    private function expense(): array
    {
        $cat      = self::CATEGORIES[mt_rand(0, count(self::CATEGORIES) - 1)];
        $template = $cat['templates'][mt_rand(0, count($cat['templates']) - 1)];
        $options  = $cat['options'] ?? [''];

        $particulars = str_replace(
            ['{m}', '{x}'],
            [self::MONTHS[mt_rand(0, count(self::MONTHS) - 1)], $options[mt_rand(0, count($options) - 1)]],
            $template
        );

        [$min, $max] = $cat['range'];

        // Roughly half are round amounts (nearest 50), the rest have centavos
        $amount = mt_rand(1, 100) <= 50
            ? round(mt_rand($min, $max) / 50) * 50
            : mt_rand($min * 100, $max * 100) / 100;

        return [(float) $amount, $particulars];
    }
}
