<script setup>
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { PER_PAGE_OPTIONS, useListFilters } from '@/composables/useListFilters';
import Swal from 'sweetalert2';

// Props from PageController@admin_voucher_logs_display (paged and searched on the server):
//   pipeline: { key, label, hint, count, total }[]
//   logs:     the rows of the CURRENT page only:
//             { id, voucher_id, name, role, message, type, particulars, date, ago, duration }[]
//   meta:     { total, current_page, per_page, last_page, from, to, overall }
//             total = rows matching the search, overall = all rows (no search)
//   applied:  { search, per_page }  what the server used for this page
//   today:    string
const props = defineProps({
    pipeline: { type: Array, default: () => [] },
    logs: { type: Array, default: () => [] },
    meta: {
        type: Object,
        default: () => ({ total: 0, current_page: 1, per_page: 10, last_page: 1, from: null, to: null, overall: 0 }),
    },
    applied: { type: Object, default: () => ({ search: '', per_page: 10 }) },
    today: { type: String, default: '' },
});

// sessionStorage key of the saved search text + rows per page (used by useListFilters)
const FILTERS_KEY = 'logFilters';

// filters.query / filters.perPage are remembered while this browser tab stays open;
// searchBox is what is typed. (The browser-side filtering helpers of the composable are not used any more.)
const { filters, searchBox } = useListFilters(FILTERS_KEY);

// Leaving the page (logout, another page): forget the saved search text, keep rows per page
function forgetSearch() {
    try {
        const stored = JSON.parse(sessionStorage.getItem(FILTERS_KEY) || '{}');
        delete stored.query;
        sessionStorage.setItem(FILTERS_KEY, JSON.stringify(stored));
    } catch {
        /* nothing saved or storage unavailable */
    }
}

/* ----- Asking the server for a page -----
   Same page, same component: Inertia keeps this component alive (preserveState), keeps the scroll
   position and replaces the history entry, so paging and typing do not fill the Back button.
   Only the props that change are reloaded (the summary cards are not). */
function visit({ page, perPage, search }) {
    const params = { page, per_page: perPage };
    if (search) params.search = search;

    router.get(route('display.admin_voucher_logs'), params, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['logs', 'meta', 'applied'],
    });
}

// Page or rows-per-page changed in the table / pager: keep the search the server is showing
function goTo({ page, perPage }) {
    visit({ page, perPage, search: props.applied.search });
}

// v-data-table-server also reports its own state when it starts and when props change;
// only a real difference from what the server sent is a request
function onOptions(options) {
    if (options.page === props.meta.current_page && options.itemsPerPage === props.meta.per_page) return;

    goTo({ page: options.page, perPage: options.itemsPerPage });
}

function onPage(p) {
    if (p === props.meta.current_page) return;

    goTo({ page: p, perPage: props.meta.per_page });
}

/* ----- Search: about 300 ms after the last key press, always back to page 1 ----- */
let searchTimer;

watch(searchBox, (typed) => {
    clearTimeout(searchTimer);

    searchTimer = setTimeout(() => {
        const q = String(typed ?? '').trim();
        if (q === props.applied.search) return;

        visit({ page: 1, perPage: filters.perPage, search: q });
    }, 300);
});

// The search field can send null when it is cleared; the composable expects a string
const onSearch = (v) => (searchBox.value = v ?? '');

// Rows per page changed in the toolbar: back to page 1
watch(
    () => filters.perPage,
    (n) => {
        if (n === props.meta.per_page) return;

        visit({ page: 1, perPage: n, search: props.applied.search });
    },
);

// A fresh visit (or F5) arrives with what the URL says. If the remembered search / rows per page of this
// tab are different (for example the saved rows per page, with a plain URL), ask the server for them.
// With F5 on a page that has a search, both are equal, so the page you are on stays.
onMounted(() => {
    if (filters.query !== props.applied.search || filters.perPage !== props.meta.per_page) {
        visit({ page: 1, perPage: filters.perPage, search: filters.query });
    }
});

onBeforeUnmount(() => {
    clearTimeout(searchTimer);

    // This page has no tabs, so the search is only cleared when the page is left
    forgetSearch();
});

// One accent color per stage (the keys are the voucher statuses)
const TONES = {
    waiting: 'var(--waiting)',
    received: 'var(--received)',
    'to be advise': 'var(--advice)',
    release: 'var(--completed)',
};

// Color of the Type badge
function badgeClass(type) {
    switch (String(type ?? '').toLowerCase().trim()) {
        case 'new voucher':
            return 'badge-waiting';
        case 'processing voucher':
            return 'badge-processing';
        case 'for advice':
        case 'to be advise':
            return 'badge-advice';
        case 'releasing':
            return 'badge-released';
        case 'check number':
            return 'badge-released';
        case 'edit':
            return 'badge-edit';
        default:
            return 'badge-default';
    }
}

const money = (n) =>
    Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

// Row numbers run down the whole result list, so page 2 starts at 11, 21, ...
const numbered = computed(() => props.logs.map((r, i) => ({ ...r, n: (props.meta.from ?? 1) + i })));

// Sorting is off on every column: the order is exactly what the controller sent
const col = (title, key, cls) => ({
    title,
    key,
    sortable: false,
    align: 'center',
    headerProps: { class: cls },
    cellProps: { class: cls },
});

const headers = [
    col('#', 'n', 'num'),
    col('Name', 'name', 'col-name'),
    col('Role', 'role', 'col-role'),
    col('Message', 'message', 'col-message'),
    col('Type', 'type', 'col-type'),
    col('Particulars', 'particulars', 'col-voucher'),
    col('Date', 'date', 'col-date'),
    col('Duration', 'duration', 'col-duration'),
];

const info = computed(() => {
    const { from, to, total, overall } = props.meta;
    let text = `Showing ${from ?? 0}–${to ?? 0} of ${total}`;
    if (total !== overall) text += ` (filtered from ${overall})`;
    return text;
});

/* ----- Export Excel -----
   One row per voucher. It exports every voucher that has at least one log line matching the
   search the page is showing (all pages, not only the one on screen). The page cannot send the ids
   any more (it only holds one page), so it posts the search text with useForm and the server finds
   the vouchers itself. The controller answers with Inertia::location(...), which starts the download. */
const exportForm = useForm({ search: '' });

function exportExcel() {
    if (exportForm.processing || props.meta.total === 0) return;

    exportForm
        .transform(() => ({ search: props.applied.search }))
        .post(route('admin.voucher_logs.export'), {
            preserveScroll: true,
            preserveState: true,
            onError: (errors) => {
                Swal.fire({
                    title: 'Export failed',
                    text: Object.values(errors)[0] || 'Something went wrong. Please try again.',
                    icon: 'error',
                    iconColor: '#b42318',
                    confirmButtonText: 'OK',
                    confirmButtonColor: '#14274e',
                    backdrop: 'rgba(13, 27, 56, 0.3)',
                    customClass: { popup: 'swal-rounded' },
                });
            },
        });
}
</script>

<template>
    <AdminLayout
        title="Voucher Logs"
        subtitle="Activity history of every voucher, from submission to release."
        :today="today"
        :back-href="route('display.admin_manage_accounts')"
        back-label="Manage Accounts"
    >
        <div class="tabs wrap-2">
            <v-card
                v-for="stage in pipeline"
                :key="stage.key"
                class="pipe"
                elevation="0"
                :style="{ '--tone': TONES[stage.key] }"
            >
                <span class="bar" aria-hidden="true"></span>
                <span class="count">{{ stage.count }}</span>
                <span class="name">{{ stage.label }}</span>
                <span class="hint">{{ stage.hint }}</span>
                <div class="money">
                    &#8369;{{ money(stage.total) }}
                    <small>total amount</small>
                </div>
            </v-card>
        </div>

        <v-card v-if="meta.overall" class="toolbar" elevation="0">
            <v-text-field
                :model-value="searchBox"
                class="logs-search toolbar-field"
                type="search"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="primary"
                bg-color="surface"
                hide-details
                prepend-inner-icon="mdi-magnify"
                placeholder="Search name, message, type or voucher..."
                aria-label="Search logs"
                autocomplete="off"
                @update:model-value="onSearch"
            />

            <div class="tools">
                <div class="per-page">
                    <span>Show</span>
                    <v-select
                        v-model="filters.perPage"
                        class="logs-per-page toolbar-field toolbar-field--sm"
                        :items="PER_PAGE_OPTIONS"
                        variant="outlined"
                        density="compact"
                        rounded="lg"
                        color="primary"
                        bg-color="surface"
                        hide-details
                        aria-label="Rows per page"
                    />
                    <span>per page</span>
                </div>
            </div>
        </v-card>

        <v-card class="panel" elevation="0">
            <div class="panel-head">
                <i class="dot"></i>
                <h2>All activity</h2>
                <div style="display: flex; align-items: center; gap: 12px; margin-left: auto">
                    <v-btn
                        class="text-none export-btn"
                        color="primary"
                        variant="flat"
                        rounded="lg"
                        prepend-icon="mdi-file-excel"
                        :disabled="exportForm.processing || meta.total === 0"
                        @click="exportExcel"
                    >
                        {{ exportForm.processing ? 'Exporting…' : 'Export Excel' }}
                    </v-btn>
                    <span>{{ meta.overall }} total</span>
                </div>
            </div>

            <div v-if="meta.overall === 0" class="empty">No records found!</div>

            <v-data-table-server
                v-else
                class="vtable"
                :headers="headers"
                :items="numbered"
                :items-length="meta.total"
                item-value="id"
                :page="meta.current_page"
                :items-per-page="meta.per_page"
                :mobile="false"
                density="comfortable"
                hover
                @update:options="onOptions"
            >
                <template #item.role="{ item }">
                    <span class="by-system">{{ item.role }}</span>
                </template>

                <template #item.type="{ item }">
                    <span class="badge" :class="badgeClass(item.type)">{{ item.type }}</span>
                </template>

                <template #item.date="{ item }">
                    <div class="date-main">{{ item.date }}</div>
                </template>

                <template #item.duration="{ item }">
                    <span v-if="item.duration" class="duration">{{ item.duration }}</span>
                    <span v-else class="by-system">&mdash;</span>
                </template>

                <template #no-data>
                    <div class="no-results">No logs match your search.</div>
                </template>

                <template #bottom>
                    <div v-if="meta.total > 0" class="pager">
                        <span class="pager-info">{{ info }}</span>
                        <v-pagination
                            class="pager-nav"
                            :model-value="meta.current_page"
                            :length="meta.last_page"
                            :total-visible="5"
                            density="comfortable"
                            variant="outlined"
                            rounded="lg"
                            active-color="primary"
                            active-variant="flat"
                            @update:model-value="onPage"
                        />
                    </div>
                </template>
            </v-data-table-server>
        </v-card>
    </AdminLayout>
</template>

<style scoped>
/* ----- Summary cards (v-card; the old .tab.static look) ----- */
.pipe {
    position: relative;
    padding: 18px 22px;
    border: 1px solid var(--line);
    border-radius: 14px;
    background: var(--surface);
    box-shadow: 0 6px 18px rgba(20, 39, 78, 0.08);
    color: var(--ink);
    text-align: left;
    overflow: hidden;
}

.pipe .bar {
    position: absolute;
    left: 0;
    right: 0;
    top: 0;
    height: 4px;
    background: var(--tone);
}

.pipe .count {
    display: block;
    font-size: 34px;
    font-weight: 700;
    line-height: 1.1;
    letter-spacing: -0.02em;
    color: var(--tone);
}

.pipe .name {
    display: block;
    margin-top: 4px;
    font-size: 15px;
    font-weight: 600;
}

.pipe .hint {
    display: block;
    color: var(--muted);
    font-size: 13px;
}

.money {
    margin-top: 10px;
    padding-top: 10px;
    border-top: 1px solid var(--line);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

.money small {
    display: block;
    color: var(--muted);
    font-weight: 400;
    font-size: 12px;
}

/* ----- Search and rows per page ----- */
.logs-search {
    flex: 1 1 280px;
    max-width: 420px;
}

.logs-per-page {
    width: 104px;
    flex: none;
}

/* ----- Table layout: fixed column widths, everything centered ----- */
.vtable :deep(table) {
    table-layout: fixed;
    min-width: 1150px; /* the wrapper scrolls sideways on narrow screens */
}

/* first and last columns get the same 22px side padding as the panel header */
.vtable :deep(th.num),
.vtable :deep(td.num) {
    width: 70px;
}

.vtable :deep(.v-table__wrapper > table > thead > tr > th.num),
.vtable :deep(.v-table__wrapper > table > tbody > tr > td.num) {
    padding-left: 22px;
}

.vtable :deep(th.col-duration),
.vtable :deep(td.col-duration) {
    width: 140px;
}

.vtable :deep(.v-table__wrapper > table > thead > tr > th.col-duration),
.vtable :deep(.v-table__wrapper > table > tbody > tr > td.col-duration) {
    padding-right: 22px;
}

.vtable :deep(th.col-name),
.vtable :deep(td.col-name) {
    width: 16%;
}

.vtable :deep(td.col-name) {
    font-weight: 600;
}

.vtable :deep(th.col-role),
.vtable :deep(td.col-role) {
    width: 100px;
}

.vtable :deep(th.col-message),
.vtable :deep(td.col-message) {
    width: 22%;
}

.vtable :deep(th.col-type),
.vtable :deep(td.col-type) {
    width: 160px;
}

/* Particulars has no width, so it takes the remaining space */

.vtable :deep(th.col-date),
.vtable :deep(td.col-date) {
    width: 190px;
}

/* long text wraps instead of stretching the table */
.vtable :deep(td.col-name),
.vtable :deep(td.col-message),
.vtable :deep(td.col-voucher) {
    overflow-wrap: anywhere;
}

/* ----- Small pieces ----- */
.by-system {
    color: var(--muted);
    font-style: italic;
}

.date-main {
    font-weight: 600;
    white-space: nowrap;
}

.duration {
    display: inline-block;
    padding: 4px 12px;
    border-radius: 999px;
    background: #eef1f6;
    color: var(--navy);
    font-size: 13px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

/* Export button: keep the icon and text white inside the panel head */
.export-btn,
.export-btn :deep(span),
.export-btn :deep(.v-icon) {
    color: #fff;
}

/* ----- Type badges ----- */
.badge-waiting {
    background: #fdf3e0;
    color: #9a6200;
}

.badge-processing {
    background: #e6effb;
    color: #1e4fb3;
}

.badge-advice {
    background: #f1e1ff;
    color: #7a2bb0;
}

.badge-released {
    background: #e3f4ec;
    color: #23805a;
}

.badge-edit {
    background: #ddf3f4;
    color: #0e6b73;
}

.badge-default {
    background: #eceff5;
    color: #55607d;
}

/* ----- Pager (same look as Pagination.vue) ----- */
.pager {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    padding: 14px 22px;
    border-top: 1px solid var(--line);
    background: #fbfcfe;
}

.pager-info {
    color: var(--muted);
    font-size: 13px;
}

.pager-nav {
    flex: none;
    width: auto;
}

@media (max-width: 760px) {
    .pipe {
        padding: 12px;
    }

    .pipe .count {
        font-size: 24px;
    }

    .pipe .name {
        font-size: 13px;
    }

    .pipe .hint {
        display: none;
    }

    .logs-search {
        max-width: none;
    }

    .pager {
        padding: 12px;
    }
}
</style>
