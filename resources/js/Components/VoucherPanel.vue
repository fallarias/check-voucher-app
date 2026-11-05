<script setup>
import { computed, watch } from 'vue';

const props = defineProps({
    tabKey: { type: String, required: true },
    slug: { type: String, required: true },
    label: { type: String, required: true },
    tone: { type: String, default: 'var(--waiting)' },
    rows: { type: Array, default: () => [] }, // rows that match the search
    total: { type: Number, default: 0 }, // rows in this tab before searching
    emptyText: { type: String, default: '' },
    page: { type: Number, default: 1 },
    perPage: { type: Number, default: 10 },
    busyId: { type: Number, default: null },
});

const emit = defineEmits(['update:page', 'act', 'add-check']);

// Which button each tab shows, and which action it sends to the controller
const ACTIONS = {
    waiting: { label: 'Receive Voucher', action: 'receive' },
    received: { label: 'To be Advise', action: 'advise' },
    'to be advise': { label: 'Release Voucher', action: 'release' },
};
const action = computed(() => ACTIONS[props.tabKey] ?? null);

// "Add Check Number" only on Processing and To Be Advise
const canAddCheck = computed(() => props.tabKey === 'received' || props.tabKey === 'to be advise');

const money = (n) =>
    Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/* ----- Paging ----- */
const pages = computed(() => Math.max(1, Math.ceil(props.rows.length / props.perPage)));
const current = computed(() => Math.min(Math.max(props.page, 1), pages.value));
const start = computed(() => (current.value - 1) * props.perPage);
const visibleRows = computed(() => props.rows.slice(start.value, start.value + props.perPage));

// If rows disappear (search, auto-refresh) and the page no longer exists, step back
watch(
    current,
    (v) => {
        if (v !== props.page) emit('update:page', v);
    },
    { immediate: true },
);

// 1 ... 4 5 6 ... 20
const pageItems = computed(() => {
    const total = pages.value;
    const cur = current.value;
    const nums = [...new Set([1, total, cur - 1, cur, cur + 1])]
        .filter((n) => n >= 1 && n <= total)
        .sort((a, b) => a - b);

    const out = [];
    nums.forEach((n, i) => {
        if (i && n - nums[i - 1] > 1) out.push('…');
        out.push(n);
    });
    return out;
});

const info = computed(() => {
    const to = Math.min(start.value + props.perPage, props.rows.length);
    let text = `Showing ${start.value + 1}–${to} of ${props.rows.length}`;
    if (props.rows.length !== props.total) text += ` (filtered from ${props.total})`;
    return text;
});
</script>

<template>
    <section
        class="panel"
        role="tabpanel"
        :id="`panel-${slug}`"
        :aria-labelledby="`tab-${slug}`"
        :style="{ '--tone': tone }"
    >
        <div class="panel-head">
            <i class="dot"></i>
            <h2>{{ label }} vouchers</h2>
            <div class="head-right">
                <button v-if="canAddCheck" type="button" class="btn btn-sm" @click="emit('add-check')">
                    Add Check Number
                </button>
                <span>{{ total }} total</span>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>DV No. Responsibility Center</th>
                        <th>Date Check</th>
                        <th>Particulars</th>
                        <th>Document type</th>
                        <th>Office</th>
                        <th class="amount">Amount</th>
                        <th>Payee name</th>
                        <th>Payee email</th>
                        <th class="last">{{ tabKey === 'release' ? 'Status' : 'Action' }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="total === 0">
                        <td colspan="11" class="empty">
                            <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M3 13h5l1.5 3h5L16 13h5" />
                                <path d="M5.5 5h13L21 13v6H3v-6z" />
                            </svg>
                            <strong>Nothing here yet</strong>
                            <span>{{ emptyText }}</span>
                        </td>
                    </tr>

                    <tr v-for="(row, i) in visibleRows" :key="row.id">
                        <!-- numbered down the whole result list, so page 2 starts at 11, 21, ... -->
                        <td class="num">{{ start + i + 1 }}</td>
                        <td>{{ row.dv_number }}</td>
                        <td>{{ row.date_check }}</td>
                        <td>{{ row.particulars }}</td>
                        <td>{{ row.document_type }}</td>
                        <td>{{ row.office_name }}</td>
                        <td class="amount">&#8369;{{ money(row.amount) }}</td>
                        <td>{{ row.payee_name }}</td>
                        <td class="soft">{{ row.payee_email }}</td>
                        <td class="last">
                            <button
                                v-if="action"
                                type="button"
                                class="btn"
                                :disabled="busyId !== null"
                                @click="emit('act', row, action.action)"
                            >
                                {{ busyId === row.id ? 'Saving…' : action.label }}
                            </button>
                            <span v-else class="badge">Released</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="total > 0 && rows.length === 0" class="no-results">
            No vouchers match your search.
        </div>

        <div v-if="rows.length > 0" class="pager">
            <span class="pager-info">{{ info }}</span>
            <div class="pager-nav">
                <button type="button" class="pg-btn" :disabled="current === 1" @click="emit('update:page', current - 1)">
                    Prev
                </button>

                <template v-for="(p, i) in pageItems" :key="i">
                    <span v-if="p === '…'" class="pg-gap">…</span>
                    <button
                        v-else
                        type="button"
                        class="pg-btn"
                        :class="{ active: p === current }"
                        :aria-current="p === current ? 'page' : undefined"
                        @click="emit('update:page', p)"
                    >
                        {{ p }}
                    </button>
                </template>

                <button type="button" class="pg-btn" :disabled="current === pages" @click="emit('update:page', current + 1)">
                    Next
                </button>
            </div>
        </div>
    </section>
</template>

<style scoped>
.panel {
    margin: 18px 0 48px;
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 14px;
    box-shadow: 0 6px 18px rgba(20, 39, 78, 0.06);
    overflow: hidden;
    animation: swap 0.22s ease;
}

@keyframes swap {
    from {
        opacity: 0;
        transform: translateY(6px);
    }
    to {
        opacity: 1;
        transform: none;
    }
}

.panel-head {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 18px 22px;
    border-bottom: 1px solid var(--line);
}

.dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: var(--tone);
}

.panel-head h2 {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
}

.head-right {
    display: flex;
    align-items: center;
    gap: 14px;
    margin-left: auto;
}

.head-right span {
    color: var(--muted);
    font-size: 13px;
}

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 1150px;
    border-collapse: collapse;
}

th,
td {
    padding: 14px 10px;
    border-bottom: 1px solid var(--line);
    text-align: center;
    vertical-align: middle;
}

th {
    background: #f7f9fc;
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
}

tbody tr:last-child td {
    border-bottom: 0;
}

tbody tr:hover td {
    background: #f9fbfe;
}

.num {
    width: 52px;
    color: var(--muted);
}

.idno {
    font-weight: 600;
    color: var(--navy);
    white-space: nowrap;
}

.soft {
    color: var(--muted);
}

.amount {
    text-align: center;
    white-space: nowrap;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

.last {
    width: 180px;
    white-space: nowrap;
}

/* ----- Empty state ----- */
td.empty {
    padding: 64px 16px;
    text-align: center;
    color: var(--muted);
}

td.empty svg {
    display: block;
    margin: 0 auto 12px;
    color: #b4bdd2;
}

td.empty strong {
    display: block;
    color: var(--ink);
    font-size: 15px;
    margin-bottom: 2px;
}

tbody tr:hover td.empty {
    background: transparent;
}

.no-results {
    padding: 48px 16px;
    text-align: center;
    color: var(--muted);
}

/* ----- Buttons / badge ----- */
.btn {
    padding: 9px 16px;
    border: 0;
    border-radius: 8px;
    background: var(--navy);
    color: #fff;
    font: inherit;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.15s ease, transform 0.1s ease;
}

.btn-sm {
    padding: 7px 14px;
    font-size: 13px;
}

.btn:hover:not(:disabled) {
    background: #1f3a73;
}

.btn:active:not(:disabled) {
    transform: scale(0.97);
}

.btn:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

.btn:focus-visible,
.pg-btn:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

.badge {
    display: inline-block;
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--release-soft);
    color: var(--release);
    font-size: 13px;
    font-weight: 600;
}

/* ----- Pager ----- */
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
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}

.pg-btn {
    min-width: 36px;
    padding: 7px 10px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    transition: border-color 0.15s ease, color 0.15s ease, background 0.15s ease;
}

.pg-btn:hover:not(:disabled) {
    border-color: var(--navy);
    color: var(--navy);
}

.pg-btn.active {
    background: var(--navy);
    border-color: var(--navy);
    color: #fff;
}

.pg-btn:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}

.pg-gap {
    color: var(--muted);
    padding: 0 4px;
}

@media (max-width: 760px) {
    .pager {
        padding: 12px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .panel {
        animation: none;
    }

    .btn,
    .pg-btn {
        transition: none;
    }
}
</style>
