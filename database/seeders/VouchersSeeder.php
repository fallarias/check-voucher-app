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
 * Adds 20 sample vouchers, all with status "waiting".
 *
 * - Uses only offices, documents and funds that already exist (nothing is created).
 * - Safe to run more than once: vouchers whose dv_number already exists are skipped.
 * - check_number and new_amount stay empty; date_check is filled (the column is NOT NULL).
 *
 * Run:  php artisan db:seed --class=VouchersSeeder
 */
class VouchersSeeder extends Seeder
{
    /** Same shape as the app's id_number (e.g. 200-2026-10-0066). One name per ID number. */
    private const SUBMITTERS = [
        ['id_number' => '200-2024-06-0012', 'name' => 'Maria Lourdes Santos',  'email' => 'maria.santos@example.com'],
        ['id_number' => '200-2025-01-0034', 'name' => 'Roberto Villanueva',    'email' => 'roberto.villanueva@example.com'],
        ['id_number' => '300-2025-11-0001', 'name' => 'Angelica Ramos',        'email' => 'angelica.ramos@example.com'],
        ['id_number' => '300-2026-02-0007', 'name' => 'Jerome Bautista',       'email' => 'jerome.bautista@example.com'],
        ['id_number' => '200-2026-10-0066', 'name' => 'Catherine Mendoza',     'email' => 'catherine.mendoza@example.com'],
        ['id_number' => '123-2025-08-0021', 'name' => 'Eduardo Manalo',        'email' => 'eduardo.manalo@example.com'],
    ];

    /** example.com addresses, so nothing real is emailed if a seeded voucher is released later. */
    private const PAYEES = [
        ['name' => 'Juan Dela Cruz',                  'email' => 'juan.delacruz@example.com'],
        ['name' => 'Maria Clara Reyes',               'email' => 'maria.reyes@example.com'],
        ['name' => 'Antonio Garcia',                  'email' => 'antonio.garcia@example.com'],
        ['name' => 'Luzviminda Aquino',               'email' => 'luz.aquino@example.com'],
        ['name' => 'Ramon Bautista',                  'email' => 'ramon.bautista@example.com'],
        ['name' => 'Josefina Navarro',                'email' => 'josefina.navarro@example.com'],
        ['name' => 'Benjamin Castillo',               'email' => 'ben.castillo@example.com'],
        ['name' => 'Teresita Ocampo',                 'email' => 'tess.ocampo@example.com'],
        ['name' => 'Rodrigo Pascual',                 'email' => 'rodrigo.pascual@example.com'],
        ['name' => 'Elena Villareal',                 'email' => 'elena.villareal@example.com'],
        ['name' => 'Mabuhay Office Supplies Trading', 'email' => 'accounting@mabuhaysupplies.example.com'],
        ['name' => 'Cagayan Valley Hardware',         'email' => 'sales@cvhardware.example.com'],
    ];

    /** [amount, particulars] */
    private const VOUCHERS = [
        [15250.00,  'Payment for office supplies and materials for the month of October 2026'],
        [48730.55,  'Payment of electric bill for the month of October 2026'],
        [6800.00,   'Reimbursement of travel expenses for official seminar, Tuguegarao City, October 20-22, 2026'],
        [22450.00,  'Payment for repair and maintenance of service vehicle (Toyota Hilux)'],
        [9125.40,   'Payment of water bill for the month of October 2026'],
        [18600.00,  'Payment for printing of forms and official receipts'],
        [35000.00,  'Payment for catering services during the municipal employees\' general assembly'],
        [126400.75, 'Payment for construction materials, barangay covered court rehabilitation'],
        [8500.00,   'Payment of honoraria for resource speakers, livelihood training program'],
        [7340.25,   'Payment for janitorial supplies for the month of October 2026'],
        [50000.00,  'Cash advance for municipal sports festival expenses'],
        [5990.00,   'Payment for internet subscription for the month of October 2026'],
        [41275.90,  'Payment for fuel and lubricants for the month of October 2026'],
        [27860.00,  'Payment for medical supplies, rural health unit'],
        [3450.60,   'Payment of telephone bills for the month of October 2026'],
        [64900.00,  'Payment for laptop and printer, MIS office'],
        [4200.00,   'Reimbursement of representation expenses, October 2026'],
        [19875.50,  'Payment for road signage and traffic cones'],
        [58300.00,  'Payment for security services for the month of October 2026'],
        [31500.00,  'Payment for school supplies, scholarship program beneficiaries'],
    ];

    /** Each prefix is numbered 0001, 0002, ... on its own. */
    private const DV_PREFIXES = ['200-2026-11', '123-2026-11', '300-2026-11'];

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

        // Prefer real funds over the "no fund name" placeholder the voucher form creates
        $fundIds = Fund::whereRaw('LOWER(TRIM(name)) <> ?', ['no fund name'])->orderBy('id')->pluck('id')->all()
            ?: Fund::orderBy('id')->pluck('id')->all();

        // 2. Build the 20 rows. The same input always gives the same dv_numbers.
        $counters = array_fill_keys(self::DV_PREFIXES, 0);
        $base     = Carbon::create(2026, 11, 2)->startOfDay(); // a Monday
        $rows     = [];

        foreach (self::VOUCHERS as $i => [$amount, $particulars]) {
            $prefix = self::DV_PREFIXES[$i % count(self::DV_PREFIXES)];
            $dv     = sprintf('%s-%04d', $prefix, ++$counters[$prefix]);

            $submitter = self::SUBMITTERS[$i % count(self::SUBMITTERS)];
            $payee     = self::PAYEES[($i * 5 + 1) % count(self::PAYEES)];

            $rows[] = [
                'id_number'    => $submitter['id_number'],
                'submitted_by' => $submitter['name'],
                'email'        => $submitter['email'],
                'office_id'    => $officeIds[$i % count($officeIds)],
                'document_id'  => $documentIds[($i * 3) % count($documentIds)],
                'fund_id'      => $fundIds[($i * 2) % count($fundIds)],
                'particulars'  => $particulars,
                'amount'       => number_format($amount, 2, '.', ''),
                'new_amount'   => null,
                'payee_name'   => $payee['name'],
                'payee_email'  => $payee['email'],
                'status'       => 'waiting',
                'check_number' => null,
                'dv_number'    => $dv,
                'date_check'   => $base->copy()->addWeekdays($i % 6)->format('Y-m-d H:i:s'),
            ];
        }

        // 3. Skip dv_numbers that are already in the table.
        $existing = Vouchers::whereIn('dv_number', array_column($rows, 'dv_number'))
            ->pluck('dv_number')
            ->all();

        $toCreate = array_values(array_filter(
            $rows,
            fn (array $row) => ! in_array($row['dv_number'], $existing, true)
        ));

        // 4. Save with Eloquent (respects $fillable); all or nothing.
        DB::transaction(function () use ($toCreate) {
            foreach ($toCreate as $row) {
                Vouchers::create($row);
            }
        });

        $this->command->info(
            'VouchersSeeder: added ' . count($toCreate) . ' voucher(s), skipped ' . count($existing)
            . ' that already existed (same dv_number).'
        );
    }
}
