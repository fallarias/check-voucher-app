<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import VoucherPanel from '@/Components/VoucherPanel.vue';
import CheckNumberDialog from '@/Components/CheckNumberDialog.vue';

// Props from EmployeeVoucherController@index:
//   groups: { waiting: [], received: [], 'to be advise': [], release: [] }  (rows are objects)
//   today:  string  (already formatted, Asia/Manila)
//   checkables: lazy prop, only present after the "Add Check Number" dialog asks for it
const props = defineProps({
    groups: { type: Object, required: true },
    today: { type: String, default: '' },
    checkables: { type: Array, default: () => [] },
});

// `key` is the status saved in the database; `slug` is used for element ids (no spaces)
const tabs = [
    { key: 'waiting', slug: 'waiting', label: 'Waiting', hint: 'Submitted, not yet received', tone: 'var(--waiting)', empty: 'New submissions from the voucher form will show up here.' },
    { key: 'received', slug: 'received', label: 'Processing', hint: 'Received, being processed', tone: 'var(--received)', empty: 'Vouchers you receive will move here until they are completed.' },
    { key: 'to be advise', slug: 'advise', label: 'To Be Advise', hint: 'Being Advise', tone: 'var(--advise)', empty: 'Vouchers will move here until they are up for released.' },
    { key: 'release', slug: 'release', label: 'Released', hint: 'Released and notified', tone: 'var(--release)', empty: 'Released vouchers will be kept here as a record.' },
];

const PER_PAGE_OPTIONS = [10, 20, 50, 100, 200, 500];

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
    saved = JSON.parse(read('voucherFilters') || '{}');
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
    searchTimer = setTimeout(() => (filters.query = v.trim()), 150);
});

watch(
    () => [filters.query, filters.perPage],
    () => {
        write('voucherFilters', JSON.stringify(filters));
        Object.keys(pages).forEach((k) => (pages[k] = 1));
    },
);

watch(active, (v) => write('voucherTab', v));

/* ----- Search: runs in the browser over the rows already loaded ----- */
const money = (n) =>
    Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const textCache = new WeakMap();
const searchText = (row) => {
    let text = textCache.get(row);
    if (text === undefined) {
        text = [
            row.particulars,
            row.document_type,
            row.office_name,
            money(row.amount),
            row.payee_name,
            row.date_check,
            row.dv_number,
            row.payee_email,
        ]
            .join(' ')
            .toLowerCase();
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

/* ----- Receive / advise / release ----- */
const processing = ref(null);
const notice = ref('');
let noticeTimer;

function showNotice(message) {
    notice.value = message;
    clearTimeout(noticeTimer);
    noticeTimer = setTimeout(() => (notice.value = ''), 6000);
}

function act(row, action) {
    if (processing.value !== null) return;
    processing.value = row.id;

    router.post(
        route('vouchers.status', row.id),
        { action },
        {
            preserveScroll: true,
            onError: (errors) =>
                showNotice(errors.voucher || 'Something went wrong. Please try again.'),
            onFinish: () => (processing.value = null),
        },
    );
}

/* ----- Add Check Number dialog ----- */
const checkDialog = ref(null);

function openCheckDialog() {
    checkDialog.value?.open();
}

/* ----- Auto-refresh: reloads only the `groups` prop ----- */
const REFRESH_MS = 3000;
let refreshing = false;
let refreshTimer;

function refresh() {
    // skip when the browser tab isn't visible, while a button press is being saved,
    // or while the check number dialog is open (its own reload must not be interrupted)
    if (document.hidden || refreshing || processing.value !== null || checkDialog.value?.isOpen) return;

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
                    <Link :href="route('logout')" method="post" as="button" class="signout">
                        Sign out
                    </Link>
                </div>
            </div>
        </header>

        <main class="container">
            <div class="tabs" role="tablist">
                <button
                    v-for="t in tabs"
                    :key="t.key"
                    type="button"
                    class="tab"
                    role="tab"
                    :id="`tab-${t.slug}`"
                    :aria-controls="`panel-${t.slug}`"
                    :aria-selected="active === t.key"
                    :style="{ '--tone': t.tone }"
                    @click="active = t.key"
                >
                    <span class="count">{{ groups[t.key]?.length ?? 0 }}</span>
                    <span class="name">{{ t.label }}</span>
                    <span class="hint">{{ t.hint }}</span>
                    <span v-if="terms.length" class="found">{{ matches[t.key].length }} found</span>
                </button>
            </div>

            <div v-if="notice" class="notice" role="alert">{{ notice }}</div>

            <div class="toolbar">
                <label class="search">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="7" />
                        <path d="m20 20-3.5-3.5" />
                    </svg>
                    <input
                        type="search"
                        class="search-input"
                        v-model="searchBox"
                        placeholder="Search all tabs: DV, date check, particulars, office..."
                        aria-label="Search vouchers in all tabs"
                        autocomplete="off"
                    />
                </label>

                <label class="per-page">
                    <span>Show</span>
                    <select v-model.number="filters.perPage" class="per-page-select" aria-label="Rows per page">
                        <option v-for="n in PER_PAGE_OPTIONS" :key="n" :value="n">{{ n }}</option>
                    </select>
                    <span>per page</span>
                </label>
            </div>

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
                @add-check="openCheckDialog"
            />

            <!-- native <dialog>; opened from the "Add Check Number" button -->
            <CheckNumberDialog ref="checkDialog" :rows="checkables" />
        </main>
    </div>
</template>

<style scoped>
.page {
    --navy: #14274e;
    --navy-deep: #0d1b38;
    --ink: #1c2540;
    --muted: #6b7694;
    --line: #e4e8f0;
    --page: #eef1f6;
    --surface: #ffffff;
    --gold: #d4a53a;
    --danger: #b42318;
    --danger-soft: #fdeceb;

    --waiting: #c27a12;
    --received: #2563b8;
    --advise: #6b4fbb;
    --release: #23805a;
    --release-soft: #e3f4ec;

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

.container {
    max-width: 1600px;
    margin: 0 auto;
    padding: 0 24px;
}

/* ----- Header band ----- */
.hero {
    background:
        radial-gradient(900px 260px at 85% -40%, rgba(212, 165, 58, 0.18), transparent 70%),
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
    padding: 9px 16px;
    border: 1px solid rgba(255, 255, 255, 0.35);
    border-radius: 8px;
    background: transparent;
    color: #fff;
    font: inherit;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.15s ease;
}

.signout:hover {
    background: rgba(255, 255, 255, 0.12);
}

.signout:focus-visible,
.tab:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

/* ----- Tabs as summary cards ----- */
.tabs {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
    margin-top: -62px;
}

.tab {
    position: relative;
    display: block;
    width: 100%;
    padding: 18px 22px;
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 14px;
    box-shadow: 0 6px 18px rgba(20, 39, 78, 0.08);
    color: var(--ink);
    font: inherit;
    text-align: left;
    cursor: pointer;
    overflow: hidden;
    transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
}

.tab::before {
    content: '';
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

.tab[aria-selected='true'] {
    border-color: var(--tone);
    box-shadow: 0 10px 26px rgba(20, 39, 78, 0.14), 0 0 0 1px var(--tone);
}

.tab[aria-selected='true']::before {
    opacity: 1;
}

.tab .count {
    display: block;
    font-size: 34px;
    font-weight: 700;
    line-height: 1.1;
    letter-spacing: -0.02em;
    color: var(--ink);
}

.tab[aria-selected='true'] .count {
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
    padding: 12px 16px;
    border: 1px solid #f5c2be;
    border-radius: 10px;
    background: var(--danger-soft);
    color: var(--danger);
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
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 14px;
    box-shadow: 0 6px 18px rgba(20, 39, 78, 0.06);
}

.search {
    position: relative;
    flex: 1 1 280px;
    max-width: 420px;
}

.search svg {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--muted);
    pointer-events: none;
}

.search-input {
    width: 100%;
    padding: 9px 12px 9px 38px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
}

.search-input:focus,
.per-page-select:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: 0 0 0 3px rgba(20, 39, 78, 0.12);
}

.per-page {
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--muted);
    font-size: 13px;
}

.per-page-select {
    padding: 8px 10px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
    cursor: pointer;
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
    .signout {
        transition: none;
    }
}
</style>
