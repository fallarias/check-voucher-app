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
 * Adds 5,000 sample vouchers with an exact split per group and per document type.
 *
 *                 SEF (1)  GENERAL (2)  TRUST (3)  total
 *   waiting         200        600         200     1,000
 *   received        200        600         200     1,000   (shown as "Processing")
 *   cancelled       200        600         200     1,000
 *   to be advise    200        600         200     1,000
 *   release         200        600         200     1,000   (shown as "Released and Paid")
 *
 * - "cancelled" is not a status in the app: it is is_cancelled = true, and the voucher keeps
 *   the status it had. The app only cancels Processing / To Be Advise / Released vouchers that
 *   already have a check number, so the cancelled rows are split between those three statuses
 *   and every one of them has a check number and a check date.
 * - Uses only existing document ids 1, 2 and 3, and existing offices and funds.
 *   Nothing is created. Offices and funds are each spread evenly, in a mixed order.
 * - dv_number: for each prefix the highest existing number is found, and numbering
 *   continues from the next one (0001, 0002, ... with leading zeros).
 * - check_number (7 digits, unique) and date_check are filled only for "to be advise",
 *   "release" and cancelled rows. date_check is a weekday, on or after date_voucher and not
 *   later than December 28, 2026. Check numbers go up with the check date.
 * - new_amount stays empty. date_voucher is filled on every row (the column is NOT NULL).
 * - Rows are inserted in bulk, in one transaction. No model events run and no email is sent.
 *   No audit log or security log rows are written.
 * - Every row whose dv_number already exists is skipped. Because numbering continues from the
 *   highest existing number, running the seeder again adds another 5,000 vouchers.
 *
 * Run:  php artisan db:seed --class=VouchersSeeder
 */
class VouchersSeeder extends Seeder
{
    private const SEED = 20261110;

    /** Document ids this seeder is allowed to use. */
    private const DOCUMENTS = [1 => 'SEF', 2 => 'GENERAL', 3 => 'TRUST'];

    /** group => [document_id => how many]. 5,000 in total. */
    private const PLAN = [
        'waiting'      => [1 => 200, 3 => 200, 2 => 600],
        'received'     => [1 => 200, 3 => 200, 2 => 600], // shown as "Processing" in the app
        'cancelled'    => [1 => 200, 3 => 200, 2 => 600], // is_cancelled = true
        'to be advise' => [1 => 200, 3 => 200, 2 => 600],
        'release'      => [1 => 200, 3 => 200, 2 => 600],
    ];

    /** Statuses a cancelled voucher can have (VoucherController::CANCELLABLE_STATUSES), used in turn. */
    private const CANCELLED_STATUSES = ['received', 'to be advise', 'release'];

    /** Not cancelled vouchers in these statuses have a check number and a check date. */
    private const CHECKED_STATUSES = ['to be advise', 'release'];

    /** Each prefix is numbered on its own. */
    private const DV_PREFIXES = ['200-2026-12', '123-2026-12', '150-2026-12'];

    /** First check number handed out; moves up if a number is already used. */
    private const FIRST_CHECK = 45101;

    /** No check date is later than this. */
    private const LAST_CHECK_DATE = '2026-12-28';

    /** Rows per INSERT statement. */
    private const CHUNK = 500;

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

    /**
     * Companies and offices that get paid, by key => [name, email slug].
     * Payee emails always end in example.com, so nothing real is ever emailed.
     */
    private const BUSINESSES = [
        'office'       => ['Mabuhay Office Supplies Trading',        'mabuhaysupplies'],
        'hardware'     => ['Cagayan Valley Hardware',                'cvhardware'],
        'fuel'         => ['Isabela Fuel and Lubricants Depot',      'isabelafuel'],
        'printing'     => ['Santiago Printing Press',                'santiagoprinting'],
        'catering'     => ['Golden Harvest Catering Services',       'goldenharvest'],
        'autoparts'    => ['Northern Luzon Auto Parts',              'nlautoparts'],
        'medical'      => ['Tuguegarao Medical Supply',              'tugmedsupply'],
        'computer'     => ['Prime Tech Computer Center',             'primetech'],
        'construction' => ['Sierra Madre Construction Supply',       'sierramadresupply'],
        'security'     => ['Alpha Security and Investigation Agency', 'alphasecurity'],
        'furniture'    => ['Isabela Furniture Center',               'isabelafurniture'],
        'school'       => ['Northern Luzon School Supplies',         'nlschoolsupplies'],
        'power'        => ['Isabela Electric Cooperative',           'isabelaelectric'],
        'water'        => ['Santiago Water District',                'santiagowater'],
        'telco'        => ['Northern Telecom Services',              'northerntelecom'],
        'gsis'         => ['Government Service Insurance System',    'gsis'],
        'philhealth'   => ['Philippine Health Insurance Corporation', 'philhealth'],
        'pagibig'      => ['Home Development Mutual Fund (Pag-IBIG)', 'pagibig'],
        'bir'          => ['Bureau of Internal Revenue',             'bir'],
        'union'        => ['Municipal Employees Association',        'mea'],
    ];

    private const MONTHS = ['August 2026', 'September 2026', 'October 2026', 'November 2026'];

    private const SCHOOLS = [
        'Santiago Central Elementary School', 'San Isidro Elementary School', 'Rizal National High School',
        'Mabini Integrated School', 'Bonifacio Elementary School', 'Burgos National High School',
        'Luna Elementary School', 'Quezon Memorial Elementary School',
    ];

    private const PROJECTS = [
        'barangay covered court rehabilitation', 'farm-to-market road', 'drainage canal improvement', 'public market repairs',
    ];

    /**
     * Particulars by document type. Each category has a peso range and items of
     * [template, payee keys from BUSINESSES (null = a person), options for {x} (null = none)].
     * {m} = a month, {x} = one of the item's options.
     */
    private const SETS = [
        // SEF: school-related payments
        1 => [
            ['range' => [60000, 400000], 'items' => [
                ['Payment for construction of additional classroom, {x}', ['construction'], self::SCHOOLS],
                ['Payment for repair of classrooms, {x}', ['construction', 'hardware'], self::SCHOOLS],
                ['Progress billing for rehabilitation of school building, {x}', ['construction'], self::SCHOOLS],
            ]],
            ['range' => [15000, 120000], 'items' => [
                ['Payment for purchase of armchairs for {x}', ['furniture'], self::SCHOOLS],
                ['Payment for purchase of school furniture, {x}', ['furniture'], self::SCHOOLS],
                ['Payment for purchase of computers for {x}', ['computer'], self::SCHOOLS],
            ]],
            ['range' => [5000, 60000], 'items' => [
                ['Payment for school supplies and learning materials, {x}', ['school', 'office'], self::SCHOOLS],
                ['Payment for printing of modules, {x}', ['printing'], self::SCHOOLS],
                ['Payment for sports equipment for the Municipal Schools Athletic Meet', ['school'], null],
            ]],
            ['range' => [3000, 30000], 'items' => [
                ['Payment of electric bill, {x}, for the month of {m}', ['power'], self::SCHOOLS],
                ['Payment of water bill, {x}, for the month of {m}', ['water'], self::SCHOOLS],
                ['Payment for internet subscription, {x}, for the month of {m}', ['telco'], self::SCHOOLS],
            ]],
            ['range' => [4000, 25000], 'items' => [
                ['Payment for catering services during Brigada Eskwela, {x}', ['catering'], self::SCHOOLS],
            ]],
        ],

        // GENERAL: day-to-day operating expenses
        2 => [
            ['range' => [3000, 60000], 'items' => [
                ['Payment of electric bill for the month of {m}', ['power'], null],
                ['Payment of water bill for the month of {m}', ['water'], null],
                ['Payment of telephone and internet charges for the month of {m}', ['telco'], null],
            ]],
            ['range' => [4000, 45000], 'items' => [
                ['Payment for office supplies and materials for {m}', ['office'], null],
                ['Payment for janitorial supplies for the month of {m}', ['office', 'hardware'], null],
                ['Payment for printing of {x}', ['printing'], ['forms and official receipts', 'barangay IDs and certificates', 'municipal ordinances']],
                ['Payment for medical supplies, {x}', ['medical'], ['rural health unit', 'municipal health office']],
            ]],
            ['range' => [2500, 25000], 'items' => [
                ['Reimbursement of travel expenses for official seminar, {x}, {m}', null, ['Tuguegarao City', 'Ilagan City', 'Cauayan City', 'Baguio City', 'Manila']],
                ['Reimbursement of representation expenses, {m}', null, null],
            ]],
            ['range' => [8000, 70000], 'items' => [
                ['Payment for repair and maintenance of {x}', ['autoparts'], ['service vehicle (Toyota Hilux)', 'municipal ambulance', 'dump truck', 'backhoe loader']],
                ['Payment for fuel and lubricants for the month of {m}', ['fuel'], null],
            ]],
            ['range' => [40000, 350000], 'items' => [
                ['Payment for construction materials, {x}', ['construction', 'hardware'], self::PROJECTS],
                ['Progress billing for {x}', ['construction'], self::PROJECTS],
            ]],
            ['range' => [5000, 80000], 'items' => [
                ['Payment for security services for the month of {m}', ['security'], null],
                ['Payment for catering services during the {x}', ['catering'], ['municipal employees\' general assembly', 'youth leadership seminar', 'foundation day celebration']],
                ['Payment of honoraria for resource speakers, {x}', null, ['livelihood training program', 'youth leadership seminar']],
            ]],
            ['range' => [20000, 150000], 'items' => [
                ['Payment for laptop and printer, {x}', ['computer'], ['MIS office', 'treasurer\'s office', 'assessor\'s office']],
                ['Payment for air-conditioning unit, {x}', ['hardware'], ['treasurer\'s office', 'municipal hall', 'public market office']],
                ['Payment for CCTV installation, {x}', ['computer'], ['municipal hall', 'public market']],
            ]],
            ['range' => [3000, 100000], 'items' => [
                ['Cash advance for {x}', null, ['municipal sports festival', 'foundation day celebration', 'disaster response operations', 'barangay assembly day']],
                ['Liquidation of cash advance for {x}', null, ['municipal sports festival', 'foundation day celebration', 'disaster response operations']],
            ]],
        ],

        // TRUST: remittances, bonds and other money held in trust
        3 => [
            ['range' => [60000, 300000], 'items' => [
                ['Remittance of GSIS premiums and loan amortizations for the month of {m}', ['gsis'], null],
            ]],
            ['range' => [20000, 120000], 'items' => [
                ['Remittance of PhilHealth premium contributions for the month of {m}', ['philhealth'], null],
            ]],
            ['range' => [15000, 100000], 'items' => [
                ['Remittance of Pag-IBIG contributions and loan payments for the month of {m}', ['pagibig'], null],
            ]],
            ['range' => [20000, 150000], 'items' => [
                ['Remittance of withholding tax on compensation for the month of {m}', ['bir'], null],
            ]],
            ['range' => [3000, 40000], 'items' => [
                ['Remittance of association dues withheld from employees for the month of {m}', ['union'], null],
            ]],
            ['range' => [10000, 200000], 'items' => [
                ['Refund of performance bond, {x}', ['construction', 'hardware'], self::PROJECTS],
                ['Release of retention money, {x}', ['construction'], self::PROJECTS],
            ]],
            ['range' => [2000, 30000], 'items' => [
                ['Refund of overpayment of real property tax', null, null],
                ['Refund of excess business permit fees', null, null],
            ]],
        ],
    ];

    public function run(): void
    {
        // 1. Document ids 1, 2, 3 must exist; offices and funds must have rows. Nothing is created here.
        $errors = [];

        $found   = Documents::whereIn('id', array_keys(self::DOCUMENTS))->pluck('name', 'id')->all();
        $missing = [];
        foreach (self::DOCUMENTS as $id => $label) {
            if (! array_key_exists($id, $found)) {
                $missing[] = "id {$id} ({$label})";
            }
        }
        if ($missing) {
            $errors[] = 'the documents table is missing ' . implode(', ', $missing);
        }
        if (! Offices::query()->exists()) {
            $errors[] = 'the offices table is empty';
        }
        if (! Fund::query()->exists()) {
            $errors[] = 'the funds table is empty';
        }

        if ($errors) {
            $this->command->error('VouchersSeeder stopped: ' . implode('; ', $errors) . '. Fix that, then run the seeder again.');

            return;
        }

        // The ids are what counts, but warn if a name is not what you described
        foreach (self::DOCUMENTS as $id => $label) {
            if (strtoupper(trim((string) $found[$id])) !== $label) {
                $this->command->warn("Document id {$id} is named \"{$found[$id]}\" in the table, not \"{$label}\". It is used anyway.");
            }
        }

        $officeIds = Offices::orderBy('id')->pluck('id')->all();
        $fundIds   = Fund::orderBy('id')->pluck('id')->all();

        // 2. One slot per voucher: [status, document_id, is_cancelled], in a mixed order.
        mt_srand(self::SEED);

        $slots = [];
        foreach (self::PLAN as $group => $perDocument) {
            foreach ($perDocument as $documentId => $count) {
                for ($n = 0; $n < $count; $n++) {
                    $slots[] = $group === 'cancelled'
                        ? [self::CANCELLED_STATUSES[$n % count(self::CANCELLED_STATUSES)], $documentId, true]
                        : [$group, $documentId, false];
                }
            }
        }
        shuffle($slots);

        $total     = count($slots);
        $officeSeq = $this->spread($officeIds, $total);
        $fundSeq   = $this->spread($fundIds, $total);

        // 3. dv_number: continue each prefix after its highest existing number.
        $counters = [];
        foreach (self::DV_PREFIXES as $prefix) {
            $max = 0;
            foreach (Vouchers::where('dv_number', 'like', $prefix . '-%')->pluck('dv_number') as $dv) {
                if (preg_match('/-(\d+)$/', (string) $dv, $m)) {
                    $max = max($max, (int) $m[1]);
                }
            }
            $counters[$prefix] = $max;
        }

        $base = Carbon::create(2026, 12, 1)->startOfDay(); // a Tuesday

        // Every weekday a check can be dated, as 'Y-m-d'
        $checkDays = [];
        $last      = Carbon::parse(self::LAST_CHECK_DATE)->startOfDay();
        for ($day = $base->copy(); $day->lte($last); $day->addDay()) {
            if ($day->isWeekday()) {
                $checkDays[] = $day->format('Y-m-d');
            }
        }

        $now  = now()->format('Y-m-d H:i:s'); // insert() does not fill the timestamps by itself
        $rows = [];

        foreach ($slots as $i => [$status, $documentId, $isCancelled]) {
            $prefix = self::DV_PREFIXES[$i % count(self::DV_PREFIXES)];
            $dv     = sprintf('%s-%04d', $prefix, ++$counters[$prefix]);

            $submitter = self::SUBMITTERS[mt_rand(0, count(self::SUBMITTERS) - 1)];
            [$amount, $particulars, $payeeKeys] = $this->expense($documentId);
            $payee = $this->payee($payeeKeys);

            $dateVoucher = $base->copy()->addWeekdays(mt_rand(0, 14))->format('Y-m-d');

            $dateCheck = null;
            if ($isCancelled || in_array($status, self::CHECKED_STATUSES, true)) {
                $allowed   = array_values(array_filter($checkDays, fn (string $d) => $d >= $dateVoucher));
                $dateCheck = $allowed[mt_rand(0, count($allowed) - 1)] . ' 00:00:00';
            }

            // Every row needs the same keys for a bulk insert
            $rows[] = [
                'id_number'    => $submitter['id_number'],
                'submitted_by' => $submitter['name'],
                'email'        => $submitter['email'],
                'office_id'    => $officeSeq[$i],
                'document_id'  => $documentId,
                'fund_id'      => $fundSeq[$i],
                'particulars'  => $particulars,
                'amount'       => number_format($amount, 2, '.', ''),
                'new_amount'   => null,
                'payee_name'   => $payee['name'],
                'payee_email'  => $payee['email'],
                'status'       => $status,
                'is_cancelled' => $isCancelled,
                'check_number' => null, // filled below, only for rows that have a check date
                'dv_number'    => $dv,
                'date_check'   => $dateCheck,
                'date_voucher' => $dateVoucher,
                'created_at'   => $now,
                'updated_at'   => $now,
            ];
        }

        mt_srand(); // back to a random seed for the rest of the app

        // 4. Skip dv_numbers that are already in the table (safety net).
        $existing = [];
        foreach (array_chunk(array_column($rows, 'dv_number'), 1000) as $chunk) {
            foreach (Vouchers::whereIn('dv_number', $chunk)->pluck('dv_number') as $dv) {
                $existing[$dv] = true;
            }
        }

        $toCreate = array_values(array_filter(
            $rows,
            fn (array $row) => ! isset($existing[$row['dv_number']])
        ));

        // 5. Check numbers: 7 digits, never one that is already used, handed out in check date order.
        //    Compared as numbers, so "45101" typed by hand also blocks "0045101".
        $taken = [];
        foreach (Vouchers::whereNotNull('check_number')->pluck('check_number') as $number) {
            $taken[(int) $number] = true;
        }

        $dates = array_filter(array_column($toCreate, 'date_check')); // row index => check date
        asort($dates);

        $next = self::FIRST_CHECK;

        foreach (array_keys($dates) as $index) {
            while (isset($taken[$next])) {
                $next++;
            }

            $toCreate[$index]['check_number'] = sprintf('%07d', $next++);
        }

        // 6. Bulk insert (no model events, no emails); all or nothing.
        DB::transaction(function () use ($toCreate) {
            foreach (array_chunk($toCreate, self::CHUNK) as $chunk) {
                Vouchers::insert($chunk);
            }
        });

        // 7. Report, so the split can be checked.
        $this->report($toCreate, count($existing));
    }

    /** Prints what was added, per group and per document type. */
    private function report(array $created, int $skipped): void
    {
        $this->command->info(
            'VouchersSeeder: added ' . number_format(count($created)) . ' voucher(s), skipped ' . $skipped
            . ' that already existed (same dv_number).'
        );

        $grid      = [];
        $cancelled = [];
        $withCheck = 0;

        foreach ($created as $row) {
            $group = $row['is_cancelled'] ? 'cancelled' : $row['status'];

            $grid[$group][$row['document_id']] = ($grid[$group][$row['document_id']] ?? 0) + 1;

            if ($row['is_cancelled']) {
                $cancelled[$row['status']] = ($cancelled[$row['status']] ?? 0) + 1;
            }
            if ($row['check_number'] !== null) {
                $withCheck++;
            }
        }

        $this->command->line('');
        $this->command->line('Per group:');
        foreach (array_keys(self::PLAN) as $group) {
            $parts = [];
            foreach (self::DOCUMENTS as $id => $label) {
                $parts[] = $label . ' ' . ($grid[$group][$id] ?? 0);
            }
            $this->command->line(sprintf('  %-13s %5d   (%s)', $group, array_sum($grid[$group] ?? []), implode(', ', $parts)));
        }

        $this->command->line('Cancelled rows by the status they keep:');
        foreach (self::CANCELLED_STATUSES as $status) {
            $this->command->line(sprintf('  %-13s %5d', $status, $cancelled[$status] ?? 0));
        }

        $this->command->line('Per document type:');
        foreach (self::DOCUMENTS as $id => $label) {
            $count = 0;
            foreach ($grid as $perDocument) {
                $count += $perDocument[$id] ?? 0;
            }
            $this->command->line(sprintf('  %-13s %5d   (document_id %d)', $label, $count, $id));
        }

        $this->command->line('With check number and check date: ' . number_format($withCheck));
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

    /** One of the given companies/offices, or a person when no keys are given. */
    private function payee(?array $keys): array
    {
        if ($keys) {
            [$name, $slug] = self::BUSINESSES[$keys[mt_rand(0, count($keys) - 1)]];

            return ['name' => $name, 'email' => "chrislfallaria@gmial.com"];
        }

        $first = self::FIRST_NAMES[mt_rand(0, count(self::FIRST_NAMES) - 1)];
        $last  = self::LAST_NAMES[mt_rand(0, count(self::LAST_NAMES) - 1)];
        $slug  = fn (string $s) => strtolower(preg_replace('/[^a-z]/i', '', $s));

        return [
            'name'  => "{$first} {$last}",
            'email' => 'chrislfallaria@gmial.com',
        ];
    }

    /** [amount, particulars, payee keys] for one random expense that fits the document type. */
    private function expense(int $documentId): array
    {
        $categories = self::SETS[$documentId];
        $category   = $categories[mt_rand(0, count($categories) - 1)];
        [$template, $payeeKeys, $options] = $category['items'][mt_rand(0, count($category['items']) - 1)];

        $particulars = str_replace(
            ['{m}', '{x}'],
            [
                self::MONTHS[mt_rand(0, count(self::MONTHS) - 1)],
                $options ? $options[mt_rand(0, count($options) - 1)] : '',
            ],
            $template
        );

        [$min, $max] = $category['range'];

        // Roughly half are round amounts (nearest 50), the rest have centavos
        $amount = mt_rand(1, 100) <= 50
            ? round(mt_rand($min, $max) / 50) * 50
            : mt_rand($min * 100, $max * 100) / 100;

        return [(float) $amount, $particulars, $payeeKeys];
    }
}
