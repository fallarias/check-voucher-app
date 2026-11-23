<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import VoucherPanel from '@/Components/VoucherPanel.vue';
import CheckNumberDialog from '@/Components/CheckNumberDialog.vue';
import AmountDialog from '@/Components/AmountDialog.vue';
import ReleaseDialog from '@/Components/ReleaseDialog.vue';
import CancelVoucherDialog from '@/Components/CancelVoucherDialog.vue';
import ExportReportDialog from '@/Components/ExportReportDialog.vue';
import BatchStatusDialog from '@/Components/BatchStatusDialog.vue';

// Props from PageController@employee_homepage_display:
//   groups: { waiting: [], received: [], 'to be advise': [], release: [] }  (rows are objects)
//           the `release` list also holds the cancelled vouchers (row.is_cancelled = true)
//           every list is sorted newest first by the time the voucher entered that list
//   today:  string  (already formatted, Asia/Manila)
//   checkables: lazy prop, only present after the "Add Check Number" dialog asks for it
//   amountables: lazy prop, only present after the "Amount" dialog asks for it
//   docTypes: document types for the Excel export dialog (Released tab)
const props = defineProps({
    groups: { type: Object, required: true },
    today: { type: String, default: '' },
    checkables: { type: Array, default: () => [] },
    amountables: { type: Array, default: () => [] },
    docTypes: { type: Array, default: () => [] },
});

// `key` is the status saved in the database; `slug` is used for element ids (no spaces)
const tabs = [
    { key: 'waiting', slug: 'waiting', label: 'Waiting', hint: 'Submitted, not yet received', tone: 'var(--waiting)', empty: 'New submissions from the voucher form will show up here.' },
    { key: 'received', slug: 'received', label: 'Processing', hint: 'Received, being processed', tone: 'var(--received)', empty: 'Vouchers you receive will move here until they are completed.' },
    { key: 'to be advise', slug: 'advise', label: 'To Be Advise', hint: 'Being Advise', tone: 'var(--advise)', empty: 'Vouchers will move here until they are up for released.' },
    { key: 'release', slug: 'release', label: 'Released and Cancelled', hint: 'Released, notified or cancelled', tone: 'var(--release)', empty: 'Released and cancelled vouchers will be kept here as a record.' },
];

const PER_PAGE_OPTIONS = [10, 20, 50, 100, 200, 500];

// sessionStorage key of the saved search text + rows per page
const FILTERS_KEY = 'voucherFilters';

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
const active = ref(tabs.some((t) => t.key === savedTab) ? savedTab : 'waiting');
const activeTab = computed(() => tabs.find((t) => t.key === active.value));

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
const pages = reactive({ waiting: 1, received: 1, 'to be advise': 1, release: 1 });

let searchTimer;
watch(searchBox, (v) => {
    clearTimeout(searchTimer);
    // the clear button of the search field can set the value to null
    searchTimer = setTimeout(() => (filters.query = String(v ?? '').trim()), 150);
});

watch(
    () => [filters.query, filters.perPage],
    () => {
        write(FILTERS_KEY, JSON.stringify(filters));
        Object.keys(pages).forEach((k) => (pages[k] = 1));
    },
);

/* ----- Clearing the search -----
   Empties the typed text and the applied search, so every tab shows its full list again.
   Rows per page is not touched. The watch above saves the empty search to sessionStorage. */
function clearSearch() {
    clearTimeout(searchTimer); // a half-typed search must not come back 150 ms later
    searchBox.value = '';
    filters.query = '';
}

// Another tab: the search starts empty
watch(active, (v) => {
    write('voucherTab', v);
});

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

/* ----- Search: runs in the browser over the rows already loaded ----- */
const money = (n) =>
    Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const textCache = new WeakMap();
const searchText = (row) => {
    let text = textCache.get(row);
    if (text === undefined) {
        // A cancelled row only shows its check number, document type and office (everything else
        // reads "Cancelled"), so only those can be searched, plus the word "cancelled".
        const parts = row.is_cancelled
            ? [row.check_number, row.document_type, row.office_name, 'cancelled']
            : [
                  row.particulars,
                  row.document_type,
                  row.office_name,
                  money(row.amount),
                  row.payee_name,
                  row.date_check,
                  row.dv_number,
                  row.payee_email,
                  row.check_number,
              ];

        text = parts.join(' ').toLowerCase();
        textCache.set(row, text);
    }
    return text;
};

const terms = computed(() => filters.query.toLowerCase().split(/\s+/).filter(Boolean));

const matches = computed(() =>
    Object.fromEntries(
        tabs.map((t) => [
            t.key,
            (props.groups[t.key] ?? []).filter((row) =>
                terms.value.every((term) => searchText(row).includes(term)),
            ),
        ]),
    ),
);

/* ----- Receive / advise (release and cancel have their own dialogs below) ----- */
const processing = ref(null);
const notice = ref('');
let noticeTimer;

function showNotice(message) {
    notice.value = message;
    clearTimeout(noticeTimer);
    noticeTimer = setTimeout(() => (notice.value = ''), 6000);
}

// The tab a voucher lands in after each button. The controller sorts that tab newest first,
// so showing its page 1 puts the moved voucher at the top of the screen.
const MOVES_TO = { receive: 'received', advise: 'to be advise' };

function act(row, action) {
    if (processing.value !== null) return;
    processing.value = row.id;

    router.post(
        route('vouchers.status', row.id),
        { action },
        {
            preserveScroll: true,
            onSuccess: () => {
                if (MOVES_TO[action]) pages[MOVES_TO[action]] = 1;
            },
            onError: (errors) =>
                showNotice(errors.voucher || 'Something went wrong. Please try again.'),
            onFinish: () => (processing.value = null),
        },
    );
}

/* ----- Page 1 after the Release and Cancel dialogs -----
   Those dialogs save by themselves, so the page cannot hook their success. Instead it
   remembers which tab the voucher was in when the dialog opened and, once the dialog has
   closed, looks again. If the voucher now sits in another tab (released, or cancelled into
   "Released and Cancelled"), that tab goes back to page 1. Closing with Cancel or a refused
   save leaves the voucher where it was, so nothing changes then. */
function tabOf(id) {
    return tabs.find((t) => (props.groups[t.key] ?? []).some((r) => r.id === id))?.key ?? null;
}

let pendingMove = null;

function trackMove(row) {
    pendingMove = { id: row.id, from: tabOf(row.id) };
}

function settleMove() {
    const move = pendingMove;
    pendingMove = null;
    if (!move) return;

    const now = tabOf(move.id);
    if (now && now !== move.from) pages[now] = 1;
}

/* ----- Sign out (was an Inertia <Link method="post" as="button">) ----- */
function signOut() {
    router.post(route('logout'));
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

/* ----- Release dialog ("Release Voucher" button of the To Be Advise tab) ----- */
const releaseDialog = ref(null);

function openReleaseDialog(row) {
    trackMove(row);
    releaseDialog.value?.open(row);
}

/* ----- Cancel dialog ("Cancel voucher" button of the Processing and To Be Advise tabs) ----- */
const cancelDialog = ref(null);

function openCancelDialog(row) {
    trackMove(row);
    cancelDialog.value?.open(row);
}

// isOpen turns false after the dialog has finished closing, when `groups` is already updated
watch(
    () => releaseDialog.value?.isOpen,
    (open, was) => {
        if (was && !open) settleMove();
    },
);

watch(
    () => cancelDialog.value?.isOpen,
    (open, was) => {
        if (was && !open) settleMove();
    },
);

/* ----- Batch dialog ("Receive Batch" / "Advise Batch" / "Release Batch" buttons) ----- */
const batchDialog = ref(null);

function openBatchDialog() {
    batchDialog.value?.open(active.value);
}

// after a successful batch: show page 1 of the tab the vouchers moved to
function onBatchMoved(tabKey) {
    if (tabKey in pages) pages[tabKey] = 1;
}

/* ----- Excel export dialog ("Export Excel" button of the Released tab) ----- */
const exportDialog = ref(null);

function openExportDialog() {
    exportDialog.value?.open();
}

/* ----- Auto-refresh: reloads only the `groups` prop ----- */
const REFRESH_MS = 3000;
let refreshing = false;
let refreshTimer;

function refresh() {
    // skip when the browser tab isn't visible, while a button press is being saved,
    // or while a dialog is open (its own reload must not be interrupted)
    if (
        document.hidden ||
        refreshing ||
        processing.value !== null ||
        checkDialog.value?.isOpen ||
        amountDialog.value?.isOpen ||
        releaseDialog.value?.isOpen ||
        cancelDialog.value?.isOpen ||
        batchDialog.value?.isOpen ||
        exportDialog.value?.isOpen
    ) {
        return;
    }

    router.reload({
        only: ['groups'],
        preserveScroll: true,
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
                    @click="active = t.key"
                    @keydown.enter.prevent="active = t.key"
                    @keydown.space.prevent="active = t.key"
                >
                    <span class="bar" aria-hidden="true"></span>
                    <span class="count">{{ groups[t.key]?.length ?? 0 }}</span>
                    <span class="name">{{ t.label }}</span>
                    <span class="hint">{{ t.hint }}</span>
                    <span v-if="terms.length" class="found">{{ matches[t.key].length }} found</span>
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
                :key="active"
                :tab-key="activeTab.key"
                :slug="activeTab.slug"
                :label="activeTab.label"
                :tone="activeTab.tone"
                :rows="matches[active]"
                :total="groups[active]?.length ?? 0"
                :empty-text="activeTab.empty"
                v-model:page="pages[active]"
                :per-page="filters.perPage"
                :busy-id="processing"
                @act="act"
                @release="openReleaseDialog"
                @cancel="openCancelDialog"
                @add-check="openCheckDialog"
                @add-amount="openAmountDialog"
                @batch="openBatchDialog"
                @export="openExportDialog"
            />

            <!-- v-dialog; opened from the "Add Check Number" button -->
            <CheckNumberDialog ref="checkDialog" :rows="checkables" />

            <!-- v-dialog; opened from the pencil "Amount" button -->
            <AmountDialog ref="amountDialog" :rows="amountables" />

            <!-- v-dialog; opened from the "Release Voucher" button -->
            <ReleaseDialog ref="releaseDialog" />

            <!-- v-dialog; opened from the "Cancel voucher" button -->
            <CancelVoucherDialog ref="cancelDialog" />

            <!-- v-dialog; opened from the "Receive Batch" / "Advise Batch" / "Release Batch" buttons -->
            <BatchStatusDialog ref="batchDialog" :groups="groups" @moved="onBatchMoved" />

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
