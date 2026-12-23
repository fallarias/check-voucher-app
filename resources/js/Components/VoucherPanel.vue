<script setup>
import { computed, ref } from 'vue';

// The table is paged on the server: `rows` is the CURRENT page only.
//   count = rows that match the search, across all pages
//   total = rows of this tab before searching
//   page / perPage come from the server answer, so row numbers and "Showing x–y of z" always match the rows
const props = defineProps({
    tabKey: { type: String, required: true },
    slug: { type: String, required: true },
    label: { type: String, required: true },
    tone: { type: String, default: 'var(--waiting)' },
    rows: { type: Array, default: () => [] }, // the rows of the current page
    count: { type: Number, default: 0 }, // matched total across all pages
    total: { type: Number, default: 0 }, // rows in this tab before searching
    emptyText: { type: String, default: '' },
    page: { type: Number, default: 1 },
    perPage: { type: Number, default: 10 },
    busyId: { type: Number, default: null },
});

const emit = defineEmits(['update:page', 'act', 'edit', 'release', 'cancel', 'add-check', 'add-amount', 'export', 'batch']);

// Which button each tab shows, and which action it sends to the controller
const ACTIONS = {
    waiting: { label: 'Receive Voucher', action: 'receive' },
    received: { label: 'To be Advise', action: 'advise' },
    'to be advise': { label: 'Release Voucher', action: 'release' },
};
const action = computed(() => ACTIONS[props.tabKey] ?? null);

// The batch button of the three working tabs (opens BatchStatusDialog.vue through the parent page)
const BATCH_LABELS = {
    waiting: 'Receive Batch',
    received: 'Advise Batch',
    'to be advise': 'Release Batch',
};
const batchLabel = computed(() => BATCH_LABELS[props.tabKey] ?? null);

// "Release Voucher" opens the release dialog; the other buttons post right away
function onAction(row) {
    if (action.value.action === 'release') {
        emit('release', row);
    } else {
        emit('act', row, action.value.action);
    }
}

// "Add Check Number" and "Amount" only on Processing and To Be Advise
const canAddCheck = computed(() => props.tabKey === 'received' || props.tabKey === 'to be advise');

// "Cancel voucher" under the action button: Processing and To Be Advise only
const canCancel = computed(() => props.tabKey === 'received' || props.tabKey === 'to be advise' || props.tabKey === 'release');

// A row can only be cancelled when it has a check number (null, '' and only spaces count as empty)
const hasCheck = (row) => String(row?.check_number ?? '').trim() !== '';

const CANCEL_BLOCKED_TEXT = "You can't cancel this row because it does not have a check number.";

// The button is disabled for a row without a check number, but this also guards the click itself
function onCancel(row) {
    if (!hasCheck(row)) return;
    emit('cancel', row);
}

const money = (n) =>
    Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/* ----- Paging (the server cuts the pages; the parent owns the request) ----- */
const pages = computed(() => Math.max(1, Math.ceil(props.count / props.perPage)));
const current = computed(() => Math.min(Math.max(props.page, 1), pages.value));
const start = computed(() => (current.value - 1) * props.perPage);

// Row numbers run down the whole result list, so page 2 starts at 11, 21, ...
const numbered = computed(() => props.rows.map((row, i) => ({ ...row, n: start.value + i + 1 })));

/* ----- Table view options (display only; they reset when you switch tabs) ----- */
// Row density: comfortable (default) or compact
const compact = ref(false);

// Columns that can be hidden. #, DV No. and Status are always shown.
const OPTIONAL_COLUMNS = [
    { key: 'date_check', title: 'Date Check' },
    { key: 'particulars', title: 'Particulars' },
    { key: 'document_type', title: 'Document type' },
    { key: 'check_number', title: 'Check Number' },
    { key: 'amount', title: 'Amount' },
    { key: 'payee_name', title: 'Payee name' },
    { key: 'payee_email', title: 'Payee email' },
];
const visible = ref(OPTIONAL_COLUMNS.map((c) => c.key));
const hiddenCount = computed(() => OPTIONAL_COLUMNS.length - visible.value.length);

// Sorting is off on every column: the order is exactly what the controller sent
const headers = computed(() =>
    [
        { title: '#', key: 'n', width: 52 },
        { title: 'DV No. Responsibility Center', key: 'dv_number' },
        { title: 'Date Check', key: 'date_check' },
        { title: 'Particulars', key: 'particulars' },
        { title: 'Document type', key: 'document_type' },
        { title: 'Check Number', key: 'check_number' },
        { title: 'Amount', key: 'amount' },
        { title: 'Payee name', key: 'payee_name' },
        { title: 'Payee email', key: 'payee_email' },
        // wider on the working tabs: "Edit" and "Cancel voucher" share a line
        { title: props.tabKey === 'release' ? 'Status' : 'Action', key: 'actions', width: action.value ? 236 : 180 },
    ]
        .filter((h) => !OPTIONAL_COLUMNS.some((c) => c.key === h.key) || visible.value.includes(h.key))
        .map((h) => ({ sortable: false, align: 'center', ...h })),
);

// A cancelled row is shown muted with a light red tint (display only)
const rowProps = ({ item }) => ({ class: item?.is_cancelled ? 'row-cancelled' : undefined });

const info = computed(() => {
    const to = Math.min(start.value + props.perPage, props.count);
    let text = `Showing ${start.value + 1}–${to} of ${props.count}`;
    if (props.count !== props.total) text += ` (filtered from ${props.total})`;
    return text;
});
</script>

<template>
    <v-card
        class="panel"
        role="tabpanel"
        :id="`panel-${slug}`"
        :aria-labelledby="`tab-${slug}`"
        :style="{ '--tone': tone }"
        elevation="1"
    >
        <div class="panel-head">
            <i class="dot"></i>
            <h2>{{ label }} vouchers</h2>
            <div class="head-right">
                <!-- Table view options: density and visible columns -->
                <v-tooltip location="top" :text="compact ? 'Comfortable rows' : 'Compact rows'">
                    <template #activator="{ props: tip }">
                        <v-btn
                            v-bind="tip"
                            class="view-btn"
                            :icon="compact ? 'mdi-format-line-spacing' : 'mdi-format-align-justify'"
                            variant="text"
                            size="small"
                            density="comfortable"
                            :aria-pressed="compact"
                            aria-label="Toggle compact rows"
                            @click="compact = !compact"
                        />
                    </template>
                </v-tooltip>

                <v-menu :close-on-content-click="false" location="bottom end">
                    <template #activator="{ props: menu }">
                        <v-btn
                            v-bind="menu"
                            class="view-btn"
                            icon="mdi-view-column-outline"
                            variant="text"
                            size="small"
                            density="comfortable"
                            aria-label="Choose visible columns"
                        >
                            <v-icon icon="mdi-view-column-outline" />
                            <v-badge v-if="hiddenCount" :content="hiddenCount" color="primary" floating />
                        </v-btn>
                    </template>

                    <v-card class="col-menu" elevation="6" rounded="lg">
                        <div class="col-menu-title">Columns</div>
                        <v-checkbox
                            v-for="c in OPTIONAL_COLUMNS"
                            :key="c.key"
                            v-model="visible"
                            :value="c.key"
                            :label="c.title"
                            color="primary"
                            density="compact"
                            hide-details
                        />
                        <div class="col-menu-foot">
                            <v-btn
                                class="text-none"
                                variant="text"
                                size="small"
                                color="primary"
                                @click="visible = OPTIONAL_COLUMNS.map((c) => c.key)"
                            >
                                Show all
                            </v-btn>
                        </div>
                    </v-card>
                </v-menu>

                <v-btn
                    v-if="batchLabel"
                    class="text-none"
                    color="primary"
                    variant="flat"
                    rounded="lg"
                    size="medium"
                    prepend-icon="mdi-playlist-check"
                    @click="emit('batch')"
                >
                    {{ batchLabel }}
                </v-btn>
                <v-btn
                    v-if="tabKey === 'release'"
                    class="text-none"
                    color="primary"
                    variant="flat"
                    rounded="lg"
                    size="medium"
                    prepend-icon="mdi-file-excel"
                    @click="emit('export')"
                >
                    Export Excel
                </v-btn>
                <!-- <v-btn
                    v-if="canAddCheck"
                    class="text-none"
                    color="primary"
                    variant="flat"
                    rounded="lg"
                    size="medium"
                    prepend-icon="mdi-pencil"
                    @click="emit('add-amount')"
                >
                    Amount
                </v-btn> -->
                <v-btn
                    v-if="canAddCheck"
                    class="text-none"
                    color="primary"
                    variant="flat"
                    rounded="lg"
                    size="medium"
                    @click="emit('add-check')"
                >
                    Add Check Number
                </v-btn>
                <span>{{ total }} total</span>
            </div>
        </div>

        <!--
            A cancelled row (only in the "Released and Cancelled" tab) is shown muted with a light red
            tint and ONE "Cancelled" badge in the Status column. DV No., Document type and Check Number
            keep their value (struck through); the other columns show a dash.
            Display only: the row data itself is not changed.
        -->
        <v-data-table-server
            class="vtable"
            :class="{ compact }"
            :headers="headers"
            :items="numbered"
            :items-length="count"
            :row-props="rowProps"
            item-value="id"
            :page="current"
            :items-per-page="perPage"
            :mobile="false"
            :density="compact ? 'compact' : 'comfortable'"
            fixed-header
            hover
        >
            <template #item.dv_number="{ item }">
                <span v-if="item.is_cancelled" class="void">{{ item.dv_number }}</span>
                <template v-else>{{ item.dv_number }}</template>
            </template>

            <template #item.date_check="{ item }">
                <span v-if="item.is_cancelled" class="dash" aria-label="Not applicable">&mdash;</span>
                <template v-else>{{ item.date_check }}</template>
            </template>

            <template #item.particulars="{ item }">
                <span v-if="item.is_cancelled" class="dash" aria-label="Not applicable">&mdash;</span>
                <template v-else>{{ item.particulars }}</template>
            </template>

            <template #item.document_type="{ item }">
                <span v-if="item.is_cancelled" class="dash">&mdash;</span>
                <template v-else>{{ item.document_type }}</template>
            </template>

            <template #item.check_number="{ item }">
                <span v-if="item.is_cancelled" class="void">{{ item.check_number || '—' }}</span>
                <template v-else>{{ item.check_number }}</template>
            </template>

            <template #item.amount="{ item }">
                <span v-if="item.is_cancelled" class="dash" aria-label="Not applicable">&mdash;</span>
                <span v-else class="amount">&#8369;{{ money(item.amount) }}</span>
            </template>

            <template #item.payee_name="{ item }">
                <span v-if="item.is_cancelled" class="dash" aria-label="Not applicable">&mdash;</span>
                <template v-else>{{ item.payee_name }}</template>
            </template>

            <template #item.payee_email="{ item }">
                <span v-if="item.is_cancelled" class="dash" aria-label="Not applicable">&mdash;</span>
                <span v-else class="soft">{{ item.payee_email }}</span>
            </template>

            <template #item.actions="{ item }">
                <!-- cancelled row: the only badge of the row, centered -->
                <div v-if="item.is_cancelled" class="status-cell">
                    <v-chip
                        class="status-badge"
                        color="error"
                        variant="tonal"
                        size="small"
                        prepend-icon="mdi-close-circle"
                    >
                        Cancelled
                    </v-chip>
                </div>

                <!-- working tabs: the action button, then "Edit" (and "Cancel voucher") on one line -->
                <div v-else-if="action" class="act">
                    <v-btn
                        class="text-none"
                        color="primary"
                        variant="flat"
                        rounded="lg"
                        :disabled="busyId !== null"
                        @click="onAction(item)"
                    >
                        {{ busyId === item.id ? 'Saving…' : action.label }}
                    </v-btn>

                    <div class="act-row">
                        <v-btn
                            class="edit-btn text-none"
                            color="primary"
                            variant="outlined"
                            rounded="lg"
                            :disabled="busyId !== null"
                            @click="emit('edit', item)"
                        >
                            Edit
                        </v-btn>

                        <!--
                            A disabled button gets no mouse events, so the tooltip activator is the
                            wrapper <span>. The tooltip is switched off when the row has a check number.
                        -->
                        <v-tooltip
                            v-if="canCancel"
                            location="top"
                            :disabled="hasCheck(item)"
                            :text="CANCEL_BLOCKED_TEXT"
                            content-class="tooltip-cancel"
                        >
                            <template #activator="{ props: tip }">
                                <span
                                    v-bind="tip"
                                    class="cancel-wrap"
                                    :class="{ blocked: !hasCheck(item) }"
                                >
                                    <v-btn
                                        class="text-none"
                                        color="primary"
                                        variant="outlined"
                                        rounded="lg"
                                        block
                                        :disabled="busyId !== null || !hasCheck(item)"
                                        @click="onCancel(item)"
                                    >
                                        Cancel voucher
                                    </v-btn>
                                </span>
                            </template>
                        </v-tooltip>
                    </div>
                </div>

                <!--
                    released row: the badge stays in the middle column (same place as the Cancelled
                    badge); the quiet "cancel" icon button sits in the right column.
                -->
                <div v-else class="status-cell">
                    <v-tooltip
                        location="top"
                        text="Released"
                        content-class="tooltip-released"
                    >
                        <template #activator="{ props: tip }">
                            <span
                                v-bind="tip"
                            >
                                <v-btn
                                    icon="mdi-check-circle"
                                    color="success"
                                    variant="text"
                                    size="small"
                                    density="comfortable"
                                />
                            </span>
                        </template>
                    </v-tooltip>

                    <v-tooltip
                        v-if="canCancel"
                        location="top"
                        :text="hasCheck(item) ? 'Cancel voucher' : CANCEL_BLOCKED_TEXT"
                        content-class="tooltip-cancel-enable"
                    >
                        <template #activator="{ props: tip }">
                            <span
                                v-bind="tip"
                                class="cancel-wrap"
                                :class="{ blocked: !hasCheck(item) }"
                            >
                                <v-btn
                                    class="cancel-icon"
                                    icon="mdi-cancel"
                                    color="error"
                                    variant="text"
                                    size="small"
                                    density="comfortable"
                                    aria-label="Cancel voucher"
                                    :disabled="busyId !== null || !hasCheck(item)"
                                    @click="onCancel(item)"
                                />
                            </span>
                        </template>
                    </v-tooltip>
                </div>
            </template>

            <template #no-data>
                <div v-if="total === 0" class="empty">
                    <v-icon icon="mdi-inbox-outline" size="44" />
                    <strong>Nothing here yet</strong>
                    <span>{{ emptyText }}</span>
                </div>
                <div v-else class="no-results">No vouchers match your search.</div>
            </template>

            <template #bottom>
                <div v-if="count > 0" class="pager">
                    <span class="pager-info">{{ info }}</span>
                    <v-pagination
                        class="pager-nav"
                        :model-value="current"
                        :length="pages"
                        :total-visible="5"
                        density="comfortable"
                        variant="outlined"
                        rounded="lg"
                        active-color="primary"
                        active-variant="flat"
                        @update:model-value="emit('update:page', $event)"
                    />
                </div>
            </template>
        </v-data-table-server>
    </v-card>
</template>

<style scoped>
.panel {
    margin: 18px 0 48px;
    border: 1px solid var(--line);
    border-radius: 14px;
    font-family: inherit;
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

.panel :deep(.v-btn),
.panel :deep(.v-chip),
.panel :deep(.v-pagination) {
    font-family: inherit;
}

.panel :deep(.v-btn) {
    font-weight: 600;
    letter-spacing: normal;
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

/* density + columns buttons: quiet icon buttons */
.view-btn {
    color: var(--muted);
}

.view-btn:hover {
    color: var(--navy);
}

.view-btn[aria-pressed='true'] {
    color: var(--navy);
}

/* ----- Columns menu ----- */
.col-menu {
    min-width: 210px;
    padding: 8px 14px 6px;
    font-family: inherit;
}

.col-menu-title {
    padding: 4px 0 2px;
    color: var(--muted);
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}

.col-menu-foot {
    display: flex;
    justify-content: flex-end;
    padding-top: 2px;
    border-top: 1px solid var(--line);
}

/* ----- Table ----- */
.vtable {
    background: transparent;
}

.vtable :deep(table) {
    min-width: 1150px; /* the wrapper scrolls sideways on narrow screens */
}

/* the table scrolls inside the card, so the header stays visible (fixed-header) */
.vtable :deep(.v-table__wrapper) {
    max-height: 70vh;
}

.vtable :deep(thead th) {
    background: #f7f9fc !important;
    color: var(--muted) !important;
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
}

.vtable :deep(tbody td) {
    font-size: 14px;
    border-bottom: 1px solid var(--line);
}

/* Vuetify cells have no vertical padding by default; this restores the old breathing room */
.vtable :deep(.v-table__wrapper > table > tbody > tr > td) {
    padding: 16px 12px;
    line-height: 1.5;
}

/* compact density */
.vtable.compact :deep(.v-table__wrapper > table > tbody > tr > td) {
    padding: 7px 12px;
}

.vtable :deep(tbody td:first-child) {
    color: var(--muted);
}

.vtable :deep(tbody tr:last-child td) {
    border-bottom: 0;
}

/* ----- Sticky Status / Action column (stays visible while the table scrolls sideways) ----- */
.vtable :deep(.v-table__wrapper > table > thead > tr > th:last-child) {
    position: sticky;
    right: 0;
    z-index: 4;
    box-shadow: -8px 0 8px -8px rgba(20, 39, 78, 0.18);
}

.vtable :deep(.v-table__wrapper > table > tbody > tr > td:last-child) {
    position: sticky;
    right: 0;
    z-index: 1;
    background: #fff;
    box-shadow: -8px 0 8px -8px rgba(20, 39, 78, 0.18);
}

.vtable :deep(.v-table__wrapper > table > tbody > tr:hover > td:last-child) {
    background: #f9fbfe;
}

/* ----- Cancelled rows: muted, light red tint ----- */
.vtable :deep(.v-table__wrapper > table > tbody > tr.row-cancelled > td) {
    background: #fdf6f6;
    color: var(--muted);
}

.vtable :deep(.v-table__wrapper > table > tbody > tr.row-cancelled:hover > td) {
    background: #fbeeee;
}

.soft {
    color: var(--muted);
}

.amount {
    white-space: nowrap;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

/* struck-through value of a cancelled row, and the dash for the empty columns */
.void {
    color: var(--muted);
    text-decoration: line-through;
    text-decoration-color: rgba(180, 35, 24, 0.55);
}

.dash {
    color: #b4bdd2;
}

/* ----- Action column of the working tabs ----- */
.act {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 8px;
    min-width: 210px;
}

.act-row {
    display: flex;
    align-items: stretch;
    gap: 8px;
}

.act-row .edit-btn {
    flex: none;
}

/* Waiting tab: "Edit" is alone, so it is as wide as the button above it */
.act-row .edit-btn:only-child {
    flex: 1;
}

/* wrapper that carries the tooltip (a disabled button gets no mouse events itself) */
.cancel-wrap {
    display: block;
    width: 100%;
}

.act-row .cancel-wrap {
    flex: 1;
    width: auto;
}

.cancel-wrap.blocked {
    cursor: not-allowed;
}

.cancel-wrap :deep(.v-btn) {
    width: 100%;
    min-width: 100%;
}

/* ----- Status column of the Released and Cancelled tab -----
   Three columns: [ space | badge | icon button ]. The badge is always in the middle column,
   so "Released" and "Cancelled" line up and stay centered; only Released rows have the icon. */
.status-cell {
    display: grid;
    grid-template-columns: 32px auto 32px;
    align-items: center;
    justify-content: center;
    column-gap: 8px;
    min-height: 34px; /* Released and Cancelled rows get the same height */
}

.status-cell .status-badge {
    grid-column: 2;
    min-width: 104px;
    justify-content: center;
    font-weight: 600;
}

.status-cell .cancel-wrap {
    grid-column: 3;
    justify-self: end;
    width: auto;
}

/* quiet icon button: only the icon, a light red hover */
.status-cell .cancel-wrap :deep(.v-btn.cancel-icon) {
    width: 32px;
    min-width: 32px;
    height: 32px;
    padding: 0;
    border-radius: 8px;
    opacity: 0.7;
    transition: opacity 0.15s ease, background 0.15s ease;
}

.status-cell .cancel-wrap :deep(.v-btn.cancel-icon:hover:not(.v-btn--disabled)) {
    opacity: 1;
    background: #fdeceb;
}

.status-cell .cancel-wrap :deep(.v-btn.cancel-icon.v-btn--disabled) {
    opacity: 0.35;
}

/* ----- Empty states ----- */
.empty {
    padding: 64px 16px;
    text-align: center;
    color: var(--muted);
}

.empty .v-icon {
    display: block;
    margin: 0 auto 12px;
    color: #b4bdd2;
}

.empty strong {
    display: block;
    color: var(--ink);
    font-size: 15px;
    margin-bottom: 2px;
}

.no-results {
    padding: 48px 16px;
    text-align: center;
    color: var(--muted);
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
    flex: none;
    width: auto;
}

@media (max-width: 760px) {
    .pager {
        padding: 12px;
    }

    .head-right {
        flex-wrap: wrap;
        justify-content: flex-end;
    }
}

@media (prefers-reduced-motion: reduce) {
    .panel {
        animation: none;
    }

    .status-cell .cancel-wrap :deep(.v-btn.cancel-icon) {
        transition: none;
    }
}
</style>

<style>
/* Released Tooltip*/
.v-tooltip > .v-overlay__content.tooltip-released {
    background: linear-gradient(135deg, #22c55e, #15803d);
    color: #fff;
    font-size: 0.875rem;
    font-weight: 600;
    letter-spacing: 0.3px;
    padding: 8px 18px;
    border-radius: 999px; /* pill shape; use 12px for softer corners */
    box-shadow: 0 6px 16px rgba(21, 128, 61, 0.35);
    overflow: visible;
}

/* arrow pointing down at the icon */
.v-tooltip > .v-overlay__content.tooltip-released::after {
    content: "";
    position: absolute;
    top: 100%;
    left: 50%;
    transform: translateX(-50%);
    border: 6px solid transparent;
    border-top-color: #198c41;
}

/* Cancel Enabled Tooltip*/
.v-tooltip > .v-overlay__content.tooltip-cancel-enable {
    background: linear-gradient(135deg, #f04437, #de1e1e);
    color: #fff;
    font-size: 0.875rem;
    font-weight: 600;
    letter-spacing: 0.3px;
    padding: 8px 18px;
    border-radius: 999px; /* pill shape; use 12px for softer corners */
    box-shadow: 0 6px 16px rgba(21, 128, 61, 0.35);
    overflow: visible;
}

/* arrow pointing down at the icon */
.v-tooltip > .v-overlay__content.tooltip-cancel-enable::after {
    content: "";
    position: absolute;
    top: 100%;
    left: 50%;
    transform: translateX(-50%);
    border: 6px solid transparent;
    border-top-color: #ff5222;
}

/* Cancel Disabled Tooltip*/
.v-tooltip > .v-overlay__content.tooltip-cancel {
    background: linear-gradient(135deg, #c03333, #c72014);
    color: #fff;
    font-size: 0.875rem;
    font-weight: 600;
    letter-spacing: 0.3px;
    padding: 8px 18px;
    border-radius: 999px; /* pill shape; use 12px for softer corners */
    box-shadow: 0 6px 16px rgba(241, 72, 42, 0.35);
    overflow: visible;
}

/* arrow pointing down at the icon */
.v-tooltip > .v-overlay__content.tooltip-cancel::after {
    content: "";
    position: absolute;
    top: 100%;
    left: 60%;
    transform: translateX(-50%);
    border: 6px solid transparent;
    border-top-color: #d8572c;
}
</style>
