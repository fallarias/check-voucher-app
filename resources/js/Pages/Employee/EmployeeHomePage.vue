<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import Swal from 'sweetalert2';
import VoucherPanel from '@/Components/VoucherPanel.vue';
import CheckNumberDialog from '@/Components/CheckNumberDialog.vue';
import AmountDialog from '@/Components/AmountDialog.vue';
import AdviseDialog from '@/Components/AdviseDialog.vue';
import CancelVoucherDialog from '@/Components/CancelVoucherDialog.vue';
import ExportReportDialog from '@/Components/ExportReportDialog.vue';
import BatchStatusDialog from '@/Components/BatchStatusDialog.vue';
import EditVoucherDialog from '@/Components/EditVoucherDialog.vue';

// Props from PageController@employee_homepage_display (paged and searched on the server):
//   groups: {
//     rows:    the vouchers of the CURRENT page of the shown view
//     counts:  { [tab key]: { total, found }, cancelled: { total, found } }
//              total = every voucher of the view, found = with the search applied
//     meta:    { total, current_page, per_page, last_page, from, to }   total = rows matching the search in this view
//     applied: { tab, cancelled, search, per_page, page }   what the server used for this answer
//   }
//   today:  string  (already formatted, Asia/Manila)
//   batchGroups: lazy prop for the batch dialog, only present after the dialog asked for it
//   checkables: lazy prop, only present after the "Add Check Number" dialog asks for it
//   amountables: lazy prop, only present after the "Amount" dialog asks for it
//   editOptions: lazy prop, only present after the "Edit voucher" dialog asks for it
//   editResult: 'saved' | 'unchanged' | null, the answer of the last edit
//   docTypes: document types for the Excel export dialog (Released tab)
const props = defineProps({
    groups: { type: Object, required: true },
    batchGroups: { type: Object, default: () => ({}) },
    today: { type: String, default: '' },
    checkables: { type: Array, default: () => [] },
    amountables: { type: Array, default: () => [] },
    editOptions: { type: Object, default: () => ({}) },
    editResult: { type: String, default: null },
    docTypes: { type: Array, default: () => [] },
});

// `key` is the status saved in the database; `slug` is used for element ids (no spaces)
const tabs = [
    { key: 'waiting', slug: 'waiting', label: 'Waiting Vouchers', hint: 'Submitted, not yet received', tone: 'var(--waiting)', empty: 'New submissions from the voucher form will show up here.' },
    { key: 'received', slug: 'received', label: 'Processing Vouchers', hint: 'Received, being processed', tone: 'var(--received)', empty: 'Vouchers you receive will move here until they are completed.' },
    { key: 'to be advise', slug: 'advise', label: 'To Be Advise Vouchers', hint: 'Being Advise and notified payee', tone: 'var(--advise)', empty: 'Vouchers will move here until they are up for released.' },
    { key: 'release', slug: 'release', label: 'Released and Paid Vouchers', hint: 'Released, paid, and notified payee', tone: 'var(--release)', empty: 'Released and paid vouchers will be kept here as a record.' },
];

const PER_PAGE_OPTIONS = [10, 20, 50, 100, 200, 500];

// sessionStorage key of the saved search text + rows per page
const FILTERS_KEY = 'voucherFilters';

const applied = computed(() => props.groups.applied);
const meta = computed(() => props.groups.meta);
const counts = computed(() => props.groups.counts ?? {});

// The panel shows the tab the SERVER answered for, so rows and label always belong together
const shownTab = computed(() => tabs.find((t) => t.key === applied.value.tab) ?? tabs[0]);
const hasSearch = computed(() => applied.value.search !== '');

// Total of the view on screen (the cancelled view has its own total)
const panelTotal = computed(() => {
    const key = applied.value.cancelled ? 'cancelled' : shownTab.value.key;
    return counts.value[key]?.total ?? 0;
});

// Number on a tab card. field = 'total' | 'found'.
// The Processing card is processing + cancelled; the other cards are their own tab only.
function cardCount(key, field) {
    const own = counts.value[key]?.[field] ?? 0;

    return key === 'received' ? own + (counts.value.cancelled?.[field] ?? 0) : own;
}

/* ----- Remembered only while this browser tab stays open ----- */
const read = (k) => {
    try {
        return sessionStorage.getItem(k);
    } catch {
        return null;
    }
};
const write = (k, v) => {
    try {
        sessionStorage.setItem(k, v);
    } catch {
        /* storage can be unavailable */
    }
};

const savedTab = read('voucherTab');
const active = ref(tabs.some((t) => t.key === savedTab) ? savedTab : applied.value.tab); // the highlighted card
const cancelled = ref(applied.value.cancelled); // position of the Processing / Cancelled switch

let saved = {};
try {
    saved = JSON.parse(read(FILTERS_KEY) || '{}');
} catch {
    saved = {};
}

// One search and one page size shared by every tab
const filters = reactive({
    query: typeof saved.query === 'string' ? saved.query : '',
    perPage: PER_PAGE_OPTIONS.includes(saved.perPage) ? saved.perPage : 10,
});
const searchBox = ref(filters.query);

/* ----- Asking the server for a page -----
   Same page, same component: Inertia keeps it alive (preserveState), keeps the scroll position and
   replaces the history entry, so paging and typing do not fill the Back button. */
const busy = ref(false); // a visit started by the user is running (the auto-refresh waits)

function request({ tab, page, perPage, search, cancelled: showCancelled = false }, extra = {}) {
    const params = { tab, page, per_page: perPage };
    if (search) params.search = search;
    if (tab === 'received' && showCancelled) params.cancelled = 1;

    router.get(route('display.employee_homepage'), params, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['groups'],
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
        ...extra,
    });
}

// What the screen shows now (used by every request that must not change view, search or page)
const shown = () => ({
    tab: applied.value.tab,
    cancelled: applied.value.cancelled,
    page: meta.value.current_page,
    perPage: applied.value.per_page,
    search: applied.value.search,
});

/* ----- Search: about 300 ms after the last key press, always back to page 1 ----- */
let searchTimer;
watch(searchBox, (v) => {
    clearTimeout(searchTimer);
    // the clear button of the search field can set the value to null
    searchTimer = setTimeout(() => (filters.query = String(v ?? '').trim()), 300);
});

// Search or rows per page changed: remember them for this browser tab, then page 1 from the server
watch(
    () => [filters.query, filters.perPage],
    () => {
        write(FILTERS_KEY, JSON.stringify(filters));

        if (filters.query === applied.value.search && filters.perPage === applied.value.per_page) return;

        request({ tab: active.value, cancelled: cancelled.value, page: 1, perPage: filters.perPage, search: filters.query });
    },
);

/* ----- Clearing the search -----
   Empties the typed text and the applied search, so every tab shows its full list again.
   Rows per page is not touched. The watch above saves the empty search to sessionStorage. */
function clearSearch() {
    clearTimeout(searchTimer); // a half-typed search must not come back 300 ms later
    searchBox.value = '';
    filters.query = '';
}

/* ----- Tabs: another tab always starts on page 1, and Processing starts on processing vouchers ----- */
function selectTab(key) {
    if (key === active.value) return;

    active.value = key;
    cancelled.value = false;
    request({ tab: key, page: 1, perPage: filters.perPage, search: filters.query });
}

/* ----- Processing / Cancelled switch: the search text stays, the page goes back to 1 ----- */
function toggleCancelled() {
    cancelled.value = !cancelled.value;
    request({ tab: 'received', cancelled: cancelled.value, page: 1, perPage: filters.perPage, search: filters.query });
}

watch(active, (v) => {
    write('voucherTab', v);
});

// The server answered for another tab than the highlighted one (for example a redirect): follow it
watch(
    () => applied.value.tab,
    (v) => {
        if (v !== active.value) active.value = v;
    },
);

watch(
    () => applied.value.cancelled,
    (v) => (cancelled.value = v),
);

/* ----- Paging (the pager of the panel) ----- */
function onPage(p) {
    if (p === meta.value.current_page) return;

    request({ ...shown(), page: p });
}

// Leaving the page (logout, another page): forget the saved search text, keep rows per page
function forgetSearch() {
    try {
        const stored = JSON.parse(read(FILTERS_KEY) || '{}');
        delete stored.query;
        write(FILTERS_KEY, JSON.stringify(stored));
    } catch {
        /* nothing saved or storage unavailable */
    }
}

/* ----- Receive / advise / release buttons of a row ----- */
const processing = ref(null);
const confirming = ref(false); // true while a SweetAlert2 confirmation is on screen
const adviseDialog = ref(null);
const notice = ref('');
let noticeTimer;

function showNotice(message) {
    notice.value = message;
    clearTimeout(noticeTimer);
    noticeTimer = setTimeout(() => (notice.value = ''), 6000);
}

async function confirmAction(title, text, confirmButtonText) {
    confirming.value = true;
    const result = await Swal.fire({
        title,
        text,
        icon: 'question',
        iconColor: '#d4a53a',
        backdrop: 'rgba(13, 27, 56, 0.3)',
        showCancelButton: true,
        confirmButtonText,
        cancelButtonText: 'Cancel',
        reverseButtons: true,
        confirmButtonColor: '#14274e',
        customClass: { popup: 'swal-rounded' },
    });
    confirming.value = false;

    return result.isConfirmed;
}

// The moved voucher leaves this tab; the server answers with the same tab and page
// (or the last page when this one no longer exists).
function send(row, action, onSuccess) {
    if (processing.value !== null) return;
    processing.value = row.id;

    router.post(
        route('vouchers.status', row.id),
        { action },
        {
            preserveScroll: true,
            onSuccess: (page) => {
                // a redirect with errors goes to onError, so this is a real success
                onSuccess?.(page);
            },
            onError: (errors) =>
                showNotice(errors.voucher || 'Something went wrong. Please try again.'),
            onFinish: () => (processing.value = null),
        },
    );
}

const hasCheckAndDate = (row) =>
    String(row.check_number ?? '').trim() !== '' && String(row.date_check ?? '') !== '';

// "Receive Voucher" and "To be Advise"
async function act(row, action) {
    if (processing.value !== null || confirming.value) return;

    if (action === 'advise') {
        // something is missing: the dialog asks for it, saves it and moves the voucher
        if (!hasCheckAndDate(row)) {
            adviseDialog.value?.open(row);
            return;
        }

        const ok = await confirmAction(
            'Move to To Be Advise?',
            `${row.dv_number} will be moved to To Be Advise.`,
            'Yes, move it',
        );
        if (!ok) return;
    }

    send(row, action);
}

// "Release Voucher": confirm only; the saved check number, check date and amount stay
async function confirmRelease(row) {
    if (processing.value !== null || confirming.value) return;

    const ok = await confirmAction(
        'Release voucher?',
        `${row.dv_number} will be released and the payee will be notified.`,
        'Yes, release',
    );
    if (!ok) return;

    send(row, 'release', () => {
        trackMove(row);
        settleMove();

        Swal.fire({
            title: 'Voucher released',
            text: `${row.dv_number} was released.`,
            icon: 'success',
            iconColor: '#23805a',
            backdrop: 'rgba(13, 27, 56, 0.3)',
            timer: 2500,
            timerProgressBar: true,
            showConfirmButton: false,
            customClass: { popup: 'swal-rounded' },
        });
    });
}

/* ----- Page 1 of "Released and Paid" after a release -----
   The released voucher is remembered. If it is no longer in the rows on screen, it was moved,
   so the page goes to page 1 of that tab, where the newest voucher is at the top. */
let pendingMove = null;

function trackMove(row) {
    pendingMove = { id: row.id };
}

function settleMove() {
    const move = pendingMove;
    pendingMove = null;
    if (!move) return;

    if (props.groups.rows.some((r) => r.id === move.id)) return;

    active.value = 'release';
    cancelled.value = false;
    request({ tab: 'release', page: 1, perPage: filters.perPage, search: filters.query });
}

/* ----- Sign out (was an Inertia <Link method="post" as="button">) ----- */
function signOut() {
    router.post(route('logout'));
}

/* ----- Edit voucher dialog ("Edit" button of the Waiting and Processing tabs) ----- */
const editDialog = ref(null);

function openEditDialog(row) {
    editDialog.value?.open(row);
}

/* ----- Add Check Number dialog ----- */
const checkDialog = ref(null);

function openCheckDialog() {
    checkDialog.value?.open();
}

/* ----- Amount dialog (pencil button) ----- */
const amountDialog = ref(null);

function openAmountDialog() {
    amountDialog.value?.open();
}

/* ----- Cancel dialog ("Cancel voucher" button of the Processing tab) -----
   After cancelling, the page stays on the processing list. */
const cancelDialog = ref(null);

function openCancelDialog(row) {
    cancelDialog.value?.open(row);
}

/* ----- Batch dialog ("Receive Batch" / "Advise Batch" / "Release Batch" buttons) -----
   batchGroups is a lazy prop: it is loaded every time the dialog opens (so it is fresh after a save),
   and the auto-refresh keeps it up to date only while the dialog is open. */
const batchDialog = ref(null);

function openBatchDialog() {
    batchDialog.value?.open(applied.value.tab);

    request(shown(), { only: ['groups', 'batchGroups'] });
}

/* ----- Excel export dialog ("Export Excel" button of the Released tab) ----- */
const exportDialog = ref(null);

function openExportDialog() {
    exportDialog.value?.open();
}

/* ----- Auto-refresh: reloads what is on screen (same view, search and page; never page 1) ----- */
const REFRESH_MS = 3000;
let refreshing = false;
let refreshTimer;

function refresh() {
    // skip when the browser tab isn't visible, while a button press or a page change is being saved,
    // or while a dialog or confirmation is open (its own reload must not be interrupted).
    // The batch dialog is the exception: it stays open and its list is refreshed, except while it saves.
    if (
        document.hidden ||
        refreshing ||
        busy.value ||
        processing.value !== null ||
        confirming.value ||
        editDialog.value?.isOpen ||
        checkDialog.value?.isOpen ||
        amountDialog.value?.isOpen ||
        adviseDialog.value?.isOpen ||
        cancelDialog.value?.isOpen ||
        exportDialog.value?.isOpen ||
        batchDialog.value?.saving
    ) {
        return;
    }

    // Background refresh only: silent (no blue progress bar). Tabs, paging, search and the
    // dialogs still use request() without showProgress, so they keep the progress bar.
    request(shown(), {
        only: batchDialog.value?.isOpen ? ['groups', 'batchGroups'] : ['groups'],
        showProgress: false,
        preserveScroll: true,
        preserveState: true,
        onStart: () => (refreshing = true),
        onFinish: () => (refreshing = false),
    });
}

const onVisible = () => {
    if (!document.hidden) refresh();
};

onMounted(() => {
    refreshTimer = setInterval(refresh, REFRESH_MS);
    document.addEventListener('visibilitychange', onVisible);

    // A fresh visit arrives with what the URL says. If this browser tab remembers another tab,
    // search or rows per page, ask the server for those. With F5 both are equal, so the page you are on stays.
    const a = applied.value;
    if (active.value !== a.tab || filters.query !== a.search || filters.perPage !== a.per_page) {
        if (active.value !== a.tab) cancelled.value = false;
        request({ tab: active.value, cancelled: cancelled.value, page: 1, perPage: filters.perPage, search: filters.query });
    }
});

onBeforeUnmount(() => {
    clearInterval(refreshTimer);
    clearTimeout(searchTimer);
    clearTimeout(noticeTimer);
    document.removeEventListener('visibilitychange', onVisible);

    // leaving this page (logout or another page): the next visit starts with an empty search
    forgetSearch();
});
</script>

<template>
    <Head title="List of Voucher Tracker">
        <link rel="preconnect" href="https://fonts.googleapis.com" />
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin="anonymous" />
        <link
            href="https://fonts.googleapis.com/css2?family=Public+Sans:wght@400;500;600;700&display=swap"
            rel="stylesheet"
        />
    </Head>

    <div class="page">
        <header class="hero">
            <div class="container">
                <div>
                    <h1>Voucher Tracker</h1>
                    <p>Receive new vouchers and mark them complete once the process is done.</p>
                </div>
                <div class="today">
                    <span>{{ today }}</span>
                    <v-btn
                        class="signout text-none"
                        variant="outlined"
                        color="white"
                        rounded="lg"
                        @click="signOut"
                    >
                        Sign out
                    </v-btn>
                </div>
            </div>
        </header>

        <main class="container">
            <div class="tabs" role="tablist">
                <v-card
                    v-for="t in tabs"
                    :key="t.key"
                    class="tab"
                    :class="{ selected: active === t.key }"
                    role="tab"
                    tabindex="0"
                    :id="`tab-${t.slug}`"
                    :aria-controls="`panel-${t.slug}`"
                    :aria-selected="active === t.key"
                    :elevation="active === t.key ? 6 : 2"
                    :style="{ '--tone': t.tone }"
                    @click="selectTab(t.key)"
                    @keydown.enter.prevent="selectTab(t.key)"
                    @keydown.space.prevent="selectTab(t.key)"
                >
                    <span class="bar" aria-hidden="true"></span>
                    <span class="count">{{ cardCount(t.key, 'total') }}</span>
                    <span class="name">{{ t.label }}</span>
                    <span v-if="t.key === 'received'" class="breakdown">
                        {{ counts.received?.total ?? 0 }} processing &middot; {{ counts.cancelled?.total ?? 0 }} cancelled
                    </span>
                    <span class="hint">{{ t.hint }}</span>
                    <span v-if="hasSearch" class="found">{{ cardCount(t.key, 'found') }} found</span>
                </v-card>
            </div>

            <v-alert
                v-if="notice"
                class="notice"
                type="error"
                variant="tonal"
                density="comfortable"
                rounded="lg"
            >
                {{ notice }}
            </v-alert>

            <v-card class="toolbar" elevation="1">
                <v-text-field
                    v-model="searchBox"
                    class="search toolbar-field"
                    type="search"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="primary"
                    bg-color="surface"
                    hide-details
                    prepend-inner-icon="mdi-magnify"
                    placeholder="Search all tabs: DV, date check, particulars, office..."
                    aria-label="Search vouchers in all tabs"
                    autocomplete="off"
                />

                <div class="per-page">
                    <span>Show</span>
                    <v-select
                        v-model="filters.perPage"
                        class="per-page-select toolbar-field toolbar-field--sm"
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
            </v-card>

            <!-- keyed by tab so the panel fades in again when you switch -->
            <VoucherPanel
                :key="shownTab.key"
                :tab-key="shownTab.key"
                :slug="shownTab.slug"
                :label="shownTab.label"
                :tone="applied.cancelled ? 'var(--danger)' : shownTab.tone"
                :rows="groups.rows"
                :total="panelTotal"
                :count="meta.total"
                :empty-text="applied.cancelled ? 'Cancelled vouchers will be listed here.' : shownTab.empty"
                :page="meta.current_page"
                :per-page="meta.per_page"
                :busy-id="processing"
                :cancelled-view="applied.cancelled"
                :switch-on="cancelled"
                @update:page="onPage"
                @toggle-cancelled="toggleCancelled"
                @act="act"
                @edit="openEditDialog"
                @release="confirmRelease"
                @cancel="openCancelDialog"
                @add-check="openCheckDialog"
                @add-amount="openAmountDialog"
                @batch="openBatchDialog"
                @export="openExportDialog"
            />

            <!-- v-dialog; opened from the "Edit" button -->
            <EditVoucherDialog ref="editDialog" :options="editOptions" />

            <!-- v-dialog; opened from the "Add Check Number" button -->
            <CheckNumberDialog ref="checkDialog" :rows="checkables" />

            <!-- v-dialog; opened from the pencil "Amount" button -->
            <AmountDialog ref="amountDialog" :rows="amountables" />

            <!-- v-dialog; opened from "To be Advise" when the check number or date is missing -->
            <AdviseDialog ref="adviseDialog" />

            <!-- v-dialog; opened from the "Cancel voucher" button -->
            <CancelVoucherDialog ref="cancelDialog" />

            <!-- v-dialog; opened from the "Receive Batch" / "Advise Batch" / "Release Batch" buttons -->
            <BatchStatusDialog ref="batchDialog" :groups="batchGroups" />

            <!-- v-dialog; opened from the "Export Excel" button of the Released tab -->
            <ExportReportDialog ref="exportDialog" :doc-types="docTypes" />
        </main>
    </div>
</template>

<style scoped>
.page {
    /* colors come from the Vuetify theme (app.js); the neutrals are not part of it */
    --navy: rgb(var(--v-theme-primary));
    --gold: rgb(var(--v-theme-secondary));
    --danger: rgb(var(--v-theme-error));
    --waiting: rgb(var(--v-theme-waiting));
    --received: rgb(var(--v-theme-received));
    --advise: rgb(var(--v-theme-advise));
    --release: rgb(var(--v-theme-success));

    --navy-deep: #0d1b38;
    --ink: #1c2540;
    --muted: #6b7694;
    --line: #e4e8f0;
    --page: #eef1f6;

    min-height: 100vh;
    background: var(--page);
    color: var(--ink);
    font-family: 'Public Sans', 'Segoe UI', system-ui, -apple-system, Arial, sans-serif;
    font-size: 14px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
}

.page * {
    box-sizing: border-box;
}

/* Vuetify controls use the page font */
.page :deep(.v-btn),
.page :deep(.v-field),
.page :deep(.v-alert),
.page :deep(.v-chip),
.page :deep(.v-input),
.page :deep(.v-pagination) {
    font-family: inherit;
}

.container {
    max-width: 1600px;
    margin: 0 auto;
    padding: 0 24px;
}

/* ----- Header band ----- */
.hero {
    background:
        radial-gradient(900px 260px at 85% -40%, rgba(var(--v-theme-secondary), 0.18), transparent 70%),
        linear-gradient(160deg, var(--navy) 0%, var(--navy-deep) 100%);
    color: #fff;
    padding: 40px 0 96px;
    border-bottom: 3px solid var(--gold);
}

.hero .container {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
}

h1 {
    margin: 0;
    font-size: 28px;
    font-weight: 700;
    letter-spacing: -0.01em;
}

.hero p {
    margin: 6px 0 0;
    color: #b9c4de;
    font-size: 15px;
}

.today {
    display: flex;
    align-items: center;
    gap: 14px;
    color: #b9c4de;
    font-size: 13px;
}

.signout {
    border-color: rgba(255, 255, 255, 0.35);
    font-weight: 600;
    letter-spacing: normal;
}

.signout:hover {
    background: rgba(255, 255, 255, 0.12);
}

/* ----- Tabs as summary cards ----- */
.tabs {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
    margin-top: -62px;
}

.tab {
    padding: 18px 22px;
    border: 1px solid var(--line);
    border-radius: 14px;
    color: var(--ink);
    text-align: left;
    cursor: pointer;
    transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
}

.tab .bar {
    position: absolute;
    left: 0;
    right: 0;
    top: 0;
    height: 4px;
    background: var(--tone);
    opacity: 0.25;
    transition: opacity 0.15s ease;
}

.tab:hover {
    transform: translateY(-2px);
}

.tab.selected {
    border-color: var(--tone);
    outline: 1px solid var(--tone);
    outline-offset: -1px;
}

.tab.selected .bar {
    opacity: 1;
}

.tab:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

.tab .count {
    display: block;
    font-size: 34px;
    font-weight: 700;
    line-height: 1.1;
    letter-spacing: -0.02em;
    color: var(--ink);
}

.tab.selected .count {
    color: var(--tone);
}

.tab .name {
    display: block;
    margin-top: 4px;
    font-size: 15px;
    font-weight: 600;
}

/* Processing card only: "1000 processing · 1000 cancelled" */
.tab .breakdown {
    display: block;
    color: var(--ink);
    font-size: 12px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

.tab .hint {
    display: block;
    color: var(--muted);
    font-size: 13px;
}

.tab .found {
    display: block;
    margin-top: 6px;
    color: var(--tone);
    font-size: 12px;
    font-weight: 700;
}

/* ----- Notice, search and rows-per-page ----- */
.notice {
    margin-top: 18px;
    font-weight: 500;
}

.toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 18px;
    padding: 14px 22px;
    border: 1px solid var(--line);
    border-radius: 14px;
}

.search {
    flex: 1 1 280px;
    max-width: 420px;
}

.per-page {
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--muted);
    font-size: 13px;
}

.per-page-select {
    width: 104px;
    flex: none;
}

@media (max-width: 760px) {
    .hero {
        padding: 28px 0 84px;
    }

    h1 {
        font-size: 22px;
    }

    .container {
        padding: 0 12px;
    }

    .tabs {
        gap: 8px;
    }

    .tab {
        padding: 12px;
    }

    .tab .count {
        font-size: 24px;
    }

    .tab .name {
        font-size: 13px;
    }

    .tab .hint {
        display: none;
    }

    .toolbar {
        padding: 12px;
    }

    .search {
        max-width: none;
    }
}

@media (prefers-reduced-motion: reduce) {
    .tab,
    .tab .bar {
        transition: none;
    }
}
</style>
