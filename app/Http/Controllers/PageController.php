<?php

namespace App\Http\Controllers;

use App\Models\AuditLogs;
use App\Models\Documents;
use App\Models\Offices;
use App\Models\Fund;
use App\Models\User;
use App\Models\Vouchers;
use Illuminate\Database\Eloquent\Builder;
use App\Support\VoucherLogDurations;
use App\Support\VoucherLogSearch;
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
            'submitters' => $this->submitters(),
        ]);

    }

    /** Most recent details saved for each ID number (voucher login form and Edit voucher dialog). */
    private function submitters()
    {
        return Vouchers::with('office:id,name')->whereIn(
            'id',
            Vouchers::selectRaw('MAX(id)')->groupBy('id_number')
        )->orderBy('id_number')->get(['id', 'id_number', 'submitted_by', 'email', 'office_id'])
            ->map(fn ($v) => [
                'id_number'    => $v->id_number,
                'submitted_by' => $v->submitted_by,
                'email'        => $v->email,
                'office'       => $v->office?->name,
            ]);
    }


    //Authenticated Employee Pages
    public function employee_homepage_display(Request $request)
    {
        // Admins have their own page. A middleware would be cleaner, but this mirrors main.php.
        if (strtolower((string) $request->user()->role) === 'admin') {
            return redirect()->route('display.admin_voucher_logs');
        }

        // tab / cancelled / page / per_page / search come from the query string. A plain URL (for example
        // the redirect after Receive, Release, Cancel or a dialog save) reuses the last view of this login.
        $saved = (array) $request->session()->get('employee_view', []);
        $src   = $request->query->has('tab') ? $request->query->all() : $saved;
        $get   = fn (string $k, string $d = '') => is_scalar($src[$k] ?? null) ? (string) $src[$k] : $d;

        $tab = $get('tab', 'waiting');
        if (! in_array($tab, self::STATUSES, true)) {
            $tab = 'waiting';
        }

        // The Processing tab has a second view with the cancelled vouchers
        $cancelled = $tab === 'received' && $get('cancelled') === '1';
        $view      = $cancelled ? 'cancelled' : $tab;

        $perPage = (int) $get('per_page', (string) self::PER_PAGE_OPTIONS[0]);
        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::PER_PAGE_OPTIONS[0];
        }

        $search = mb_substr(trim($get('search')), 0, 255);
        $page   = max(1, (int) $get('page', '1'));

        // One page of the current view, newest first by the time the voucher entered it
        // (latest audit log of that step, else created_at), then highest id first.
        $paginator = $this->inTab($this->voucherList($search), $view)
            ->select('vouchers.*')
            ->selectRaw('documents.name AS document_name, offices.name AS office_name')
            ->orderByRaw($this->enteredSql($view) . ' DESC')
            ->orderByDesc('vouchers.id')
            ->paginate($perPage, ['*'], 'page', $page);

        // A page past the end (rows moved away, bookmarked link): go to the last page instead of showing nothing
        if ($paginator->isEmpty() && $paginator->currentPage() > 1) {
            // keep the Edit dialog's answer for the next request
            \Illuminate\Support\Facades\Session::reflash();

            return redirect()->route('display.employee_homepage', array_merge(
                ['tab' => $tab, 'page' => $paginator->lastPage(), 'per_page' => $perPage],
                $cancelled ? ['cancelled' => 1] : [],
                $search !== '' ? ['search' => $search] : []
            ));
        }

        $request->session()->put('employee_view', [
            'tab'       => $tab,
            'cancelled' => $cancelled ? '1' : '0',
            'page'      => $paginator->currentPage(),
            'per_page'  => $perPage,
            'search'    => $search,
        ]);

        $rows = $paginator->getCollection()
            ->map(fn (Vouchers $v) => [
                'id'            => $v->id,
                'id_number'     => $v->id_number,
                'submitted_by'  => $v->submitted_by,
                'email'         => $v->email,
                'particulars'   => $v->particulars,
                'document_type' => $v->document_name,
                'office_name'   => $v->office_name,
                // new_amount if it has a value, otherwise the original amount
                'amount'        => (float) ($v->new_amount ?? $v->amount),
                'payee_name'    => $v->payee_name,
                'payee_email'   => $v->payee_email,
                'date_check'    => $v->date_check ? Carbon::parse($v->date_check)->format('m/d/Y') : '',
                // 'Y-m-d' for the date input of the Edit dialog
                'date_voucher'  => $v->date_voucher ? Carbon::parse($v->date_voucher)->format('Y-m-d') : '',
                'dv_number'     => $v->dv_number,
                // the release dialog asks for a check number only when this is empty
                'check_number'  => $v->check_number,
                // display only: the page shows "Cancelled" in most columns of a cancelled row
                'is_cancelled'  => (bool) $v->is_cancelled,
            ])
            ->values();

        // Tab cards: total = every voucher of the tab, found = the same with the search applied
        // ("cancelled" is the second view of the Processing tab and has no card of its own)
        $totals = $this->tabCounts('');
        $found  = $search === '' ? $totals : $this->tabCounts($search);

        $counts = [];
        foreach ([...self::STATUSES, 'cancelled'] as $key) {
            $counts[$key] = ['total' => $totals[$key], 'found' => $found[$key]];
        }

        return Inertia::render('Employee/EmployeeHomePage', [
            // ONE prop for the table and the tab cards (the dialogs reload only: ['groups'])
            'groups' => [
                'rows'    => $rows,
                'counts'  => $counts,
                'meta'    => [
                    'total'        => $paginator->total(),   // rows matching the search, in this view
                    'current_page' => $paginator->currentPage(),
                    'per_page'     => $paginator->perPage(),
                    'last_page'    => $paginator->lastPage(),
                    'from'         => $paginator->firstItem(),
                    'to'           => $paginator->lastItem(),
                ],
                'applied' => ['tab' => $tab, 'cancelled' => $cancelled, 'search' => $search, 'per_page' => $perPage, 'page' => $paginator->currentPage()],
            ],
            'today'  => now('Asia/Manila')->format('l, F j, Y'),

            // options of the Document type dropdown in the Excel export dialog (Released tab):
            // lazy, so the 3-second auto-refresh does not build it (the dialog reloads it when it opens)
            'docTypes' => fn () => $this->releasedDocTypeCounts(),

            // Only built when the page asks for it (router.reload({ only: ['checkables'] })),
            // so the 3-second auto-refresh never pays for it.
            'checkables' => Inertia::optional(fn () => $this->checkables()),

            // Same idea for the "Amount" dialog
            'amountables' => Inertia::optional(fn () => $this->amountables()),

            // 'batchGroups' => added in Part 2
            'batchGroups' => Inertia::optional(fn () => $this->batchGroups($tab)),

            // Dropdowns and auto-fill of the Edit voucher dialog (same lists as voucher login)
            'editOptions' => Inertia::optional(fn () => [
                'offices'    => Offices::orderBy('name')->pluck('name'),
                'docTypes'   => Documents::orderBy('name')->pluck('name'),
                'submitters' => $this->submitters(),
            ]),

            // 'saved' | 'unchanged' | null, set by VoucherEditController
            'editResult' => fn () => $request->session()->get('edit_result'),
        ]);
    }

    /**
     * where(): the vouchers of one view. "cancelled" = cancelled vouchers in any status;
     * every other view = vouchers of that status that are not cancelled.
     */
    private function inTab(Builder $query, string $view): Builder
    {
        if ($view === 'cancelled') {
            return $query->where('vouchers.is_cancelled', 1);
        }

        return $query->where('vouchers.status', $view)
            ->where(fn ($w) => $w->where('vouchers.is_cancelled', 0)->orWhereNull('vouchers.is_cancelled'));
    }

    /** vouchers + document and office names, with the search applied (no select, no order). */
    private function voucherList(string $search): Builder
    {
        $query = Vouchers::query()
            ->leftJoin('documents', 'documents.id', '=', 'vouchers.document_id')
            ->leftJoin('offices', 'offices.id', '=', 'vouchers.office_id');

        $this->applyListSearch($query, $search);

        return $query;
    }

    /**
     * Same rule the page had in the browser: split into words (App\Support\VoucherLogSearch::terms),
     * EVERY word must match at least one field.
     *   normal row    : particulars, document type, office, amount "1,234.00" (new_amount, else amount),
     *                   payee name, date "m/d/Y", DV No., payee email, check number
     *   cancelled row : check number, document type, office and the word "cancelled" only
     */
    private function applyListSearch(Builder $query, string $search): void
    {
        foreach (VoucherLogSearch::terms($search) as $term) {
            // the typed % and _ are plain characters, not wildcards
            $like = '%' . addcslashes($term, '\\%_') . '%';

            $query->where(function ($any) use ($like) {
                $any->where(function ($cancelled) use ($like) {
                    $cancelled->where('vouchers.is_cancelled', 1)
                        ->where(function ($m) use ($like) {
                            $m->where('vouchers.check_number', 'like', $like)
                                ->orWhere('documents.name', 'like', $like)
                                ->orWhere('offices.name', 'like', $like)
                                ->orWhereRaw("'cancelled' LIKE ?", [$like]);
                        });
                })->orWhere(function ($normal) use ($like) {
                    $normal->where(fn ($w) => $w->where('vouchers.is_cancelled', 0)->orWhereNull('vouchers.is_cancelled'))
                        ->where(function ($m) use ($like) {
                            $m->where('vouchers.particulars', 'like', $like)
                                ->orWhere('documents.name', 'like', $like)
                                ->orWhere('offices.name', 'like', $like)
                                ->orWhereRaw('FORMAT(COALESCE(vouchers.new_amount, vouchers.amount), 2) LIKE ?', [$like])
                                ->orWhere('vouchers.payee_name', 'like', $like)
                                ->orWhereRaw("DATE_FORMAT(vouchers.date_check, '%m/%d/%Y') LIKE ?", [$like])
                                ->orWhere('vouchers.dv_number', 'like', $like)
                                ->orWhere('vouchers.payee_email', 'like', $like)
                                ->orWhere('vouchers.check_number', 'like', $like);
                        });
                });
            });
        }
    }

    /**
     * Number of vouchers per view in ONE query (cancelled vouchers count only under "cancelled").
     * $search '' = every voucher; otherwise only the vouchers that match the search.
     *
     * @return array<string, int>  view key => count
     */
    private function tabCounts(string $search): array
    {
        $query = $search === '' ? Vouchers::query() : $this->voucherList($search);

        $row = $query->whereIn('vouchers.status', self::STATUSES)->selectRaw(
            "COALESCE(SUM(CASE WHEN vouchers.is_cancelled = 1 THEN 0 WHEN vouchers.status = 'waiting' THEN 1 ELSE 0 END), 0) AS c_waiting,
             COALESCE(SUM(CASE WHEN vouchers.is_cancelled = 1 THEN 0 WHEN vouchers.status = 'received' THEN 1 ELSE 0 END), 0) AS c_received,
             COALESCE(SUM(CASE WHEN vouchers.is_cancelled = 1 THEN 0 WHEN vouchers.status = 'to be advise' THEN 1 ELSE 0 END), 0) AS c_advise,
             COALESCE(SUM(CASE WHEN vouchers.is_cancelled = 1 THEN 0 WHEN vouchers.status = 'release' THEN 1 ELSE 0 END), 0) AS c_release,
             COALESCE(SUM(CASE WHEN vouchers.is_cancelled = 1 THEN 1 ELSE 0 END), 0) AS c_cancelled"
        )->first();

        return [
            'waiting'      => (int) $row->c_waiting,
            'received'     => (int) $row->c_received,
            'to be advise' => (int) $row->c_advise,
            'release'      => (int) $row->c_release,
            'cancelled'    => (int) $row->c_cancelled,
        ];
    }

    /**
     * SQL for "the time the voucher entered its view": the latest audit log of that step
     * (ENTRY_LOG; 'Cancelled' for the cancelled view), else the voucher's created_at.
     * Check Number / Amount logs are other types, so they never change it. Only constants are built in.
     */
    private function enteredSql(string $view): string
    {
        $type = $view === 'cancelled' ? 'Cancelled' : self::ENTRY_LOG[$view];

        return "COALESCE((SELECT MAX(a.created_at) FROM audit_logs a WHERE a.voucher_id = vouchers.id AND a.type = '{$type}'), vouchers.created_at)";
    }

    /**
     * Same shape as the old `groups` ({ waiting: [], received: [], 'to be advise': [], release: [] }),
     * but only the tab on screen is filled, and only with what BatchStatusDialog uses.
     * Cancelled vouchers are left out (they are never part of a batch). "release" has no batch button.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function batchGroups(string $tab): array
    {
        $groups = array_fill_keys(self::STATUSES, []);

        if ($tab === 'release') {
            return $groups;
        }

        $groups[$tab] = Vouchers::query()
            ->where('status', $tab)
            ->where($this->notCancelled())
            ->orderBy('id')
            ->get(['id', 'dv_number', 'check_number', 'date_check'])
            ->map(fn (Vouchers $v) => [
                'id'           => $v->id,
                'dv_number'    => $v->dv_number,
                'check_number' => $v->check_number,
                // Advise batch skips a voucher that has no check date
                'date_check'   => $v->date_check,
                'is_cancelled' => false,
            ])
            ->all();

        return $groups;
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

        $rawSearch = $request->query('search', '');
        $search    = mb_substr(trim(is_scalar($rawSearch) ? (string) $rawSearch : ''), 0, 255);

        $perPage = (int) $request->query('per_page', self::PER_PAGE_OPTIONS[0]);
        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::PER_PAGE_OPTIONS[0];
        }

        $rawFilter = $request->query('filter', 'all');
        $filter    = is_string($rawFilter) && in_array($rawFilter, ['all', 'active', 'inactive', 'admin'], true)
            ? $rawFilter
            : 'all';

        $page = max(1, (int) $request->query('page', 1));

        $query = User::query();

        // Filter cards
        if ($filter === 'active') {
            $query->where('status', 'Active');
        } elseif ($filter === 'inactive') {
            $query->where('status', '!=', 'Active');
        } elseif ($filter === 'admin') {
            $query->where('role', 'Admin');
        }

        // Same rule the page had in the browser: EVERY typed word must appear in the name
        // (or the email when the name is empty), the email or the role.
        foreach (VoucherLogSearch::terms($search) as $term) {
            // the typed % and _ are plain characters, not wildcards
            $like = '%' . addcslashes($term, '\\%_') . '%';

            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('role', 'like', $like);
            });
        }

        // Same order as before: newest account first
        $paginator = $query
            ->select(['id', 'name', 'email', 'role', 'status'])
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        // A page past the end (e.g. the last row of the last page was deactivated under a filter,
        // or a bookmarked link): go to the last page instead of showing nothing
        if ($paginator->isEmpty() && $paginator->currentPage() > 1) {
            return redirect()->route('display.admin_manage_accounts', array_filter([
                'page'     => $paginator->lastPage(),
                'per_page' => $perPage,
                'search'   => $search,
                'filter'   => $filter === 'all' ? null : $filter,
            ], fn ($v) => $v !== null && $v !== ''));
        }

        $rows = $paginator->getCollection()
            ->map(fn (User $u) => [
                'id'     => $u->id,
                'name'   => $u->name,
                'email'  => $u->email,
                'role'   => $u->role,
                'status' => $u->status,
                'is_me'  => $u->id === $me,
            ])
            ->values();

        // Filter cards: always the whole table, whatever the search or filter
        $stats = User::query()
            ->selectRaw("COUNT(*) AS total,
                COALESCE(SUM(status = 'Active'), 0) AS active,
                COALESCE(SUM(role = 'Admin'), 0) AS admins")
            ->first();

        $total  = (int) $stats->total;
        $active = (int) $stats->active;

        return Inertia::render('Admin/ManageAccounts', [
            // ONE prop for the table and the cards
            'users' => [
                'rows'    => $rows,
                'counts'  => [
                    'all'      => $total,
                    'active'   => $active,
                    'inactive' => $total - $active,
                    'admin'    => (int) $stats->admins,
                ],
                'meta'    => [
                    'total'        => $paginator->total(),   // rows matching the search and the filter
                    'current_page' => $paginator->currentPage(),
                    'per_page'     => $paginator->perPage(),
                    'last_page'    => $paginator->lastPage(),
                    'from'         => $paginator->firstItem(),
                    'to'           => $paginator->lastItem(),
                ],
                'applied' => ['search' => $search, 'per_page' => $perPage, 'filter' => $filter, 'page' => $paginator->currentPage()],
            ],
            'done'  => session('done'),
            'today' => now('Asia/Manila')->format('l, F j, Y'),
        ]);
    }

    /**
     * Voucher Logs page, paged and searched on the server.
     *
     * Query string (all optional):
     *   page      page number (Laravel's default name)
     *   per_page  one of PER_PAGE_OPTIONS, default 10
     *   search    words; every word must match (see App\Support\VoucherLogSearch)
     *
     * Props:
     *   logs      the rows of this page only, newest first (same columns as before)
     *   meta      { total, current_page, per_page, last_page, from, to, overall }
     *             total = rows matching the search, overall = rows without any search
     *   applied   { search, per_page } exactly as the server used them
     *   pipeline  summary cards (only built when the page asks for it, so paging does not pay for it)
     */
    public function admin_voucher_logs_display(Request $request){
        $search  = mb_substr(trim((string) $request->query('search', '')), 0, 255);
        $perPage = (int) $request->query('per_page', self::PER_PAGE_OPTIONS[0]);

        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::PER_PAGE_OPTIONS[0];
        }

        // Newest first (same default order as before: highest log id first)
        $paginator = VoucherLogSearch::query($search)
            ->select('audit_logs.*')
            ->with(['voucher:id,particulars,submitted_by', 'user:id,name'])
            ->orderByDesc('audit_logs.id')
            ->paginate($perPage)
            ->withQueryString();

        // A page number past the end (e.g. a bookmarked link): go to the last page instead of showing nothing
        if ($paginator->isEmpty() && $paginator->total() > 0 && $paginator->currentPage() > 1) {
            return redirect()->route(
                'display.admin_voucher_logs',
                array_merge($request->query(), ['page' => $paginator->lastPage()])
            );
        }

        $pageLogs = $paginator->getCollection();

        // The duration of a step depends on the other logs of the same voucher, so those are loaded
        // for the vouchers on this page only (oldest first, like before)
        $related = AuditLogs::whereIn('voucher_id', $pageLogs->pluck('voucher_id')->unique()->values()->all())
            ->orderBy('id')
            ->get();

        // created_at is filled by the database; read as Manila time like the old page did
        // (shared with the Excel export: App\Support\VoucherLogDurations)
        $times = VoucherLogDurations::times($related);

        // log id => "32 mins", only for steps that the next step has already closed
        $durations = VoucherLogDurations::forLogs($related, $times);

        $logs = $pageLogs
            ->map(function (AuditLogs $log) use ($times, $durations) {
                $date = $times[$log->id];

                return [
                    'id'          => $log->id,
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
            ->values();

        return Inertia::render('Admin/VoucherLogsPage', [
            'pipeline' => fn () => $this->pipeline(),
            'logs'     => $logs,
            'meta'     => [
                'total'        => $paginator->total(),
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'last_page'    => $paginator->lastPage(),
                'from'         => $paginator->firstItem(),
                'to'           => $paginator->lastItem(),
                // every log, whatever the search (shown as "N total" and used for the empty state)
                'overall'      => $search === '' ? $paginator->total() : AuditLogs::count(),
            ],
            'applied'  => ['search' => $search, 'per_page' => $perPage],
            'today'    => now('Asia/Manila')->format('l, F j, Y'),
        ]);
    }

    /** Summary cards: counts and peso totals, one per status (cancelled vouchers are not counted). */
    private function pipeline()
    {
        $stats = Vouchers::query()
            ->whereIn('status', array_keys(self::STAGES))
            ->where($this->notCancelled())
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) as cnt, COALESCE(SUM(amount), 0) as total')
            ->get()
            ->keyBy('status');

        return collect(self::STAGES)->map(fn ($stage, $key) => [
            'key'   => $key,
            'label' => $stage['label'],
            'hint'  => $stage['hint'],
            'count' => (int) ($stats[$key]->cnt ?? 0),
            'total' => (float) ($stats[$key]->total ?? 0),
        ])->values();
    }


    /** Pipeline stages, in the order a voucher moves through them (key = voucher status) */
    private const STAGES = [
        'waiting'      => ['label' => 'Waiting',      'hint' => 'Submitted, not yet received'],
        'received'     => ['label' => 'Processing',   'hint' => 'Received, being processed'],
        'to be advise' => ['label' => 'To Be Advice', 'hint' => 'Being advised'],
        'release'      => ['label' => 'Released',     'hint' => 'Released and notified'],
    ];

    /** Rows-per-page choices of the Voucher Logs page (the same list the page offers). The first is the default. */
    private const PER_PAGE_OPTIONS = [10, 20, 50, 100, 200, 500];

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
