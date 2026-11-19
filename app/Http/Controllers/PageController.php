<?php

namespace App\Http\Controllers;

use App\Models\AuditLogs;
use App\Models\Documents;
use App\Models\Offices;
use App\Models\Fund;
use App\Models\User;
use App\Models\Vouchers;
use App\Support\Names;
use App\Support\VoucherLogDurations;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PageController extends Controller
{
    //Unauthenticated Page
    public function check_login_display(){

        return Inertia::render('CheckLogin/CheckLoginPage', [
            'offices'  => Offices::orderBy('name')->pluck('name'),
            'docTypes' => Documents::orderBy('name')->pluck('name'),
            'fund'     => Fund::orderBy('name')->pluck('name'),

            // Most recent name saved for each ID number, used to auto-fill the form
            'submitters' => Vouchers::with('office:id,name')->whereIn(
                'id',
                Vouchers::selectRaw('MAX(id)')->groupBy('id_number')
            )->orderBy('id_number')->get(['id', 'id_number', 'submitted_by', 'email', 'office_id'])
                ->map(fn ($v) => [
                    'id_number'    => $v->id_number,
                    'submitted_by' => $v->submitted_by,
                    'email'        => $v->email,
                    'office'       => $v->office?->name,
                ]),
        ]);

    }


    //Authenticated Employee Pages
    public function employee_homepage_display(Request $request)
    {
        // Admins have their own page. A middleware would be cleaner, but this mirrors main.php.
        if (strtolower((string) $request->user()->role) === 'admin') {
            return redirect()->route('display.admin_voucher_logs'); // change to your admin route name
        }

        $groups = array_fill_keys(self::STATUSES, []);

        $vouchers = Vouchers::with(['office:id,name', 'document:id,name'])
            ->whereIn('status', self::STATUSES)
            ->orderByDesc('id')
            ->get();

        // voucher id => the time it entered its current tab (see enteredAt below)
        $stamps = $this->statusTimes();
        $when   = [];

        foreach ($vouchers as $v) {
            $cancelled = (bool) $v->is_cancelled;

            // Cancelled vouchers always go to the "Released and Cancelled" list (key 'release'),
            // whatever status they were cancelled in. They never show in the other lists.
            $key = $cancelled ? 'release' : $v->status;

            // Time the voucher entered its current tab: the latest audit log of that step,
            // or created_at when it has no such log. Editing a check number or amount
            // writes other log types, so it never changes this time.
            $type        = $cancelled ? 'Cancelled' : self::ENTRY_LOG[$v->status];
            $when[$v->id] = $stamps[$v->id][$type] ?? (string) $v->getRawOriginal('created_at');

            $groups[$key][] = [
                'id'            => $v->id,
                'id_number'     => $v->id_number,
                'submitted_by' =>  $v->submitted_by,   // was $this->nameCase(...)
                'email'         => $v->email,
                'particulars'   => $v->particulars,
                'document_type' => $v->document?->name,
                'office_name'   => $v->office?->name,
                // new_amount if it has a value, otherwise the original amount
                'amount'        => (float) ($v->new_amount ?? $v->amount),
                'payee_name'    => $v->payee_name,     // was $this->nameCase(...)
                'payee_email'   => $v->payee_email,
                'date_check'    => Carbon::parse($v->date_check)->format('m/d/Y'),
                'dv_number'     => $v->dv_number,
                // the release dialog asks for a check number only when this is empty
                'check_number'  => $v->check_number,
                // display only: the page shows "Cancelled" in most columns of a cancelled row
                'is_cancelled'  => $cancelled,
            ];
        }

        // Newest first in every tab; same time -> highest voucher id first.
        // Released and Cancelled rows are one list, ordered only by this time.
        foreach ($groups as $key => $rows) {
            usort($rows, fn (array $a, array $b) => [$when[$b['id']], $b['id']] <=> [$when[$a['id']], $a['id']]);
            $groups[$key] = $rows;
        }

        return Inertia::render('Employee/EmployeeHomePage', [
            'groups' => $groups,
            'today'  => now('Asia/Manila')->format('l, F j, Y'),

            // options of the Document type dropdown in the Excel export dialog (Released and Cancelled tab):
            // every document type with the number of its exportable (Released or Cancelled) vouchers, e.g. "GENERAL (90)"
            'docTypes' => $this->releasedDocTypeCounts(),

            // Only built when the page asks for it (router.reload({ only: ['checkables'] })),
            // so the 3-second auto-refresh never pays for it.
            'checkables' => Inertia::optional(fn () => $this->checkables()),

            // Same idea for the "Amount" dialog
            'amountables' => Inertia::optional(fn () => $this->amountables()),
        ]);
    }

    /**
     * Audit log type written when a voucher ENTERS each status (see AuditLogs).
     * Check Number and Amount logs are not listed on purpose: they are edits, not moves.
     * A cancelled voucher uses 'Cancelled' instead (handled where this is read).
     */
    private const ENTRY_LOG = [
        'waiting'      => 'New Voucher',
        'received'     => 'Processing Voucher',
        'to be advise' => 'For Advice',
        'release'      => 'Releasing',
    ];

    /**
     * Latest time of every "entered a step" log, per voucher: [voucher id][log type] => created_at.
     * One grouped query; created_at is kept as the raw database text so it compares
     * the same way as the voucher's own created_at.
     *
     * @return array<int, array<string, string>>
     */
    private function statusTimes(): array
    {
        $out = [];

        AuditLogs::query()
            ->whereIn('type', [...array_values(self::ENTRY_LOG), 'Cancelled'])
            ->groupBy('voucher_id', 'type')
            ->selectRaw('voucher_id, type, MAX(created_at) AS at')
            ->get()
            ->each(function ($row) use (&$out) {
                $out[(int) $row->voucher_id][$row->type] = (string) $row->at;
            });

        return $out;
    }

    /** where() closure: only vouchers that are not cancelled (is_cancelled = 0 or NULL). */
    private function notCancelled(): Closure
    {
        return fn ($q) => $q->where('is_cancelled', 0)->orWhereNull('is_cancelled');
    }

    /**
     * Vouchers that can still get a check number: Processing or To Be Advise, no check number yet.
     * Cancelled vouchers are left out.
     * The dialog groups them by document type / fund name in the browser.
     */
    private function checkables(): array
    {
        return Vouchers::with(['document:id,name', 'fund:id,name'])
            ->whereIn('status', ['received', 'to be advise'])
            ->where($this->notCancelled())
            ->where(function ($q) {
                $q->whereNull('check_number')->orWhere('check_number', '');
            })
            ->orderBy('dv_number')
            ->get()
            ->map(fn (Vouchers $v) => [
                'id'          => $v->id,
                'dv_number'   => $v->dv_number,
                'particulars' => $v->particulars,
                'document'    => $v->document?->name,
                // the placeholder fund is not an option in the dialog
                'fund'        => strtolower(trim((string) $v->fund?->name)) === 'no fund name'
                    ? null
                    : $v->fund?->name,
            ])
            ->values()
            ->all();
    }

    /**
     * Vouchers whose amount can be changed: Processing or To Be Advise (cancelled ones are left out).
     * `amount` is what the tables show now (new_amount if set, else the original);
     * `original` is the untouched amount column.
     */
    private function amountables(): array
    {
        return Vouchers::with(['document:id,name', 'fund:id,name'])
            ->whereIn('status', ['received', 'to be advise'])
            ->where($this->notCancelled())
            ->orderBy('dv_number')
            ->get()
            ->map(fn (Vouchers $v) => [
                'id'          => $v->id,
                'dv_number'   => $v->dv_number,
                'particulars' => $v->particulars,
                'document'    => $v->document?->name,
                // the placeholder fund is not an option in the dialog
                'fund'        => strtolower(trim((string) $v->fund?->name)) === 'no fund name'
                    ? null
                    : $v->fund?->name,
                'amount'      => (float) ($v->new_amount ?? $v->amount),
                'original'    => (float) $v->amount,
                'changed'     => $v->new_amount !== null,
            ])
            ->values()
            ->all();
    }

    //Authenticated Admin Pages
    public function admin_manage_accounts_display(Request $request){
        $me = $request->user()->id;

        $users = User::orderByDesc('id')
            ->get(['id', 'name', 'email', 'role', 'status'])
            ->map(fn (User $u) => [
                'id'     => $u->id,
                'name'   => $u->name,
                'email'  => $u->email,
                'role'   => $u->role,
                'status' => $u->status,
                'is_me'  => $u->id === $me,
            ])
            ->values();

        return Inertia::render('Admin/ManageAccounts', [
            'users' => $users,
            'done'  => session('done'),
            'today' => now('Asia/Manila')->format('l, F j, Y'),
        ]);
    }

    public function admin_voucher_logs_display(Request $request){
        // Counts and peso totals, one row per status (cancelled vouchers are not counted)
        $stats = Vouchers::query()
            ->whereIn('status', array_keys(self::STAGES))
            ->where($this->notCancelled())
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) as cnt, COALESCE(SUM(amount), 0) as total')
            ->get()
            ->keyBy('status');

        $pipeline = collect(self::STAGES)->map(fn ($stage, $key) => [
            'key'   => $key,
            'label' => $stage['label'],
            'hint'  => $stage['hint'],
            'count' => (int) ($stats[$key]->cnt ?? 0),
            'total' => (float) ($stats[$key]->total ?? 0),
        ])->values();

        // Oldest first (only the page order is reversed at the end)
        $all = AuditLogs::with(['voucher:id,particulars,submitted_by', 'user:id,name'])
            ->orderBy('id')
            ->get();

        // created_at is filled by the database; read as Manila time like the old page did
        // (shared with the Excel export: App\Support\VoucherLogDurations)
        $times = VoucherLogDurations::times($all);

        // log id => "32 mins", only for steps that the next step has already closed
        $durations = VoucherLogDurations::forLogs($all, $times);

        $logs = $all
            ->map(function (AuditLogs $log) use ($times, $durations) {
                $date = $times[$log->id];

                return [
                    'id'          => $log->id,
                    // used by the Export Excel button to know which vouchers match the search
                    'voucher_id'  => $log->voucher_id,
                    'name'        => $log->user?->name ?: $log->voucher?->submitted_by,
                    'role'        => $log->user?->name ? 'Employee' : 'Client',
                    'message'     => $log->message,
                    'type'        => $log->type,
                    'particulars' => $log->voucher?->particulars,
                    'date'        => $date->format('M d, Y · h:i A'),
                    'ago'         => $date->diffForHumans(),
                    // null (shown as a dash) while the step is still open
                    'duration'    => $durations[$log->id] ?? null,
                ];
            })
            ->reverse()   // back to newest first
            ->values();

        return Inertia::render('Admin/VoucherLogsPage', [
            'pipeline' => $pipeline,
            'logs'     => $logs,
            'today'    => now('Asia/Manila')->format('l, F j, Y'),
        ]);
    }


    /** Pipeline stages, in the order a voucher moves through them (key = voucher status) */
    private const STAGES = [
        'waiting'      => ['label' => 'Waiting',      'hint' => 'Submitted, not yet received'],
        'received'     => ['label' => 'Processing',   'hint' => 'Received, being processed'],
        'to be advise' => ['label' => 'To Be Advice', 'hint' => 'Being advised'],
        'release'      => ['label' => 'Released',     'hint' => 'Released and notified'],
    ];

    /** The four lists shown on the page, keyed by the status stored in the database. */
    private const STATUSES = ['waiting', 'received', 'to be advise', 'release'];

    /**
     * Document types for the Excel export dialog. Per type, exportable vouchers only
     * (status "release", plus cancelled vouchers in any status, the same rule as ReportController):
     * the count, the lowest / highest check number (compared as numbers, the same CAST the
     * export uses) and the earliest / latest check date. Done in one grouped query; nothing
     * is loaded per voucher. A value is null when the type has none.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function releasedDocTypeCounts()
    {
        $stats = Vouchers::where(fn ($q) => $q->where('status', 'release')->orWhere('is_cancelled', 1))
            ->selectRaw("document_id,
                COUNT(*) AS total,
                MIN(CASE WHEN check_number REGEXP '^[0-9]+$' THEN CAST(check_number AS UNSIGNED) END) AS min_check,
                MAX(CASE WHEN check_number REGEXP '^[0-9]+$' THEN CAST(check_number AS UNSIGNED) END) AS max_check,
                MIN(DATE(date_check)) AS min_date,
                MAX(DATE(date_check)) AS max_date")
            ->groupBy('document_id')
            ->get()
            ->keyBy('document_id');

        return Documents::orderBy('name')->get(['id', 'name'])->map(function ($d) use ($stats) {
            $s = $stats[$d->id] ?? null;

            return [
                'name'      => $d->name,
                'count'     => (int) ($s->total ?? 0),
                'min_check' => isset($s->min_check) ? (string) $s->min_check : null,
                'max_check' => isset($s->max_check) ? (string) $s->max_check : null,
                'min_date'  => $s->min_date ?? null, // 'Y-m-d'
                'max_date'  => $s->max_date ?? null,
            ];
        })->values();
    }
}
