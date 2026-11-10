<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';

// rows (from PageController@amountables):
//   { id, dv_number, particulars, document, fund, amount, original, changed }[]
//   amount   = what the tables show now (new_amount if set, else the original)
//   original = the untouched `amount` column
const props = defineProps({
    rows: { type: Array, default: () => [] },
});

const show = ref(false); // v-model of the <v-dialog>
const scroller = ref(null);
const groupSelect = ref(null);
const isOpen = ref(false); // true from open() until the dialog has finished closing
const loading = ref(false);

const selected = ref(''); // key of the chosen Document Type / Fund Name
const dvInput = ref(''); // what is typed in the DV No. box
const dvQuery = ref(''); // the typed text after the 300 ms delay (this is what filters the list)
const notice = ref(''); // shown above the list

// amounts: { [voucher id]: "14,500.00" }  (kept while you edit, also after an error)
const form = useForm({ amounts: {} });

const SEARCH_DELAY_MS = 300;
const collator = new Intl.Collator(undefined, { numeric: true });
const keyOf = (s) => String(s ?? '').trim().toLowerCase();
const hasTyped = (id) => String(form.amounts[id] ?? '').trim() !== '';

const money = (n) =>
    Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/* ----- One list: every document type and every fund name (same name = one option) ----- */
const groups = computed(() => {
    const map = new Map();

    for (const row of props.rows) {
        const seen = new Set();
        for (const name of [row.document, row.fund]) {
            const key = keyOf(name);
            if (!key || seen.has(key)) continue;
            seen.add(key);
            if (!map.has(key)) map.set(key, { key, name: String(name).trim(), rows: [] });
            map.get(key).rows.push(row);
        }
    }

    return [...map.values()].sort((a, b) => collator.compare(a.name, b.name));
});

const current = computed(() => groups.value.find((g) => g.key === selected.value) ?? null);

const allRows = computed(() =>
    (current.value?.rows ?? []).slice().sort((a, b) => collator.compare(a.dv_number, b.dv_number)),
);

/* ----- What the list shows -----
   1. Pinned: every row with something typed in its New amount, always at the top.
   2. Then the other rows whose DV No. contains the search text (all of them if the box is empty).
   A row is in exactly one of the two groups, so it can never appear twice. */
const view = computed(() => {
    const all = allRows.value;
    const q = keyOf(dvQuery.value);

    const pinned = all.filter((r) => hasTyped(r.id));
    const rest = all.filter(
        (r) => !hasTyped(r.id) && (q === '' || keyOf(r.dv_number).includes(q)),
    );

    return [...pinned, ...rest];
});

// Nothing in the whole selection contains the search text
const message = computed(() => {
    const q = dvQuery.value.trim();
    if (q === '' || !current.value) return '';

    const found = allRows.value.some((r) => keyOf(r.dv_number).includes(keyOf(q)));
    return found ? '' : `No DV No. containing "${q}" was found in this selection.`;
});

// The row whose DV No. is exactly what was searched keeps the yellow highlight
const isMatch = (r) => keyOf(dvQuery.value) !== '' && keyOf(r.dv_number) === keyOf(dvQuery.value);

function scrollToRow(selector) {
    const box = scroller.value;
    const row = box?.querySelector(selector);
    if (!row) return;

    // sticky header covers the top of the box, so leave room for it
    const head = box.querySelector('thead');
    box.scrollTop +=
        row.getBoundingClientRect().top - box.getBoundingClientRect().top - (head?.offsetHeight ?? 0);
}

/* ----- Automatic search: the list follows the box 300 ms after the last key press ----- */
let searchTimer;

watch(dvInput, (v) => {
    clearTimeout(searchTimer);
    // type="search" can send null when its clear button is used
    searchTimer = setTimeout(() => (dvQuery.value = String(v ?? '').trim()), SEARCH_DELAY_MS);
});

// a new search starts from the top of the list
watch(dvQuery, async () => {
    await nextTick();
    if (scroller.value) scroller.value.scrollTop = 0;
});

// Enter applies the text right away (and never submits the form)
function applyNow() {
    clearTimeout(searchTimer);
    dvQuery.value = String(dvInput.value ?? '').trim();
}

// "Show all": empty box, every row (pinned rows stay on top)
function clearSearch() {
    clearTimeout(searchTimer);
    dvInput.value = '';
    dvQuery.value = '';
}

watch(selected, () => {
    clearSearch();
    notice.value = '';
});

/* ----- Amount with thousands separators: "1234567.5" -> "1,234,567.5" -----
   Digits and one dot only, up to 2 decimals (same rule as the voucher form).
   The controller removes the commas before it validates the amount. */
function formatAmount(raw) {
    const s = String(raw ?? '').replace(/[^\d.]/g, '');
    const dot = s.indexOf('.');
    const whole = (dot === -1 ? s : s.slice(0, dot))
        .replace(/^0+(?=\d)/, '')
        .replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    if (dot === -1) return whole;

    return `${whole}.${s.slice(dot + 1).replace(/\./g, '').slice(0, 2)}`;
}

/* ----- Typing amounts ----- */
// A row jumps to / away from the pinned group when its input becomes filled / empty.
// Moving the row can drop the focus, so put it back (and the cursor) once the list is redrawn.
// `keep` = how many digits / dots sit before the cursor; commas are not counted.
async function keepFocus(input, keep) {
    await nextTick();
    if (!input.isConnected) return;

    if (document.activeElement !== input) input.focus(); // also scrolls the row into view

    try {
        let pos = 0;
        let seen = 0;
        while (pos < input.value.length && seen < keep) {
            if (input.value[pos] !== ',') seen++;
            pos++;
        }
        input.setSelectionRange(pos, pos);
    } catch {
        /* not supported: the cursor stays where the browser puts it */
    }
}

function onAmountInput(id, e) {
    const input = e.target;
    const before = input.value.slice(0, input.selectionStart ?? input.value.length);
    const keep = before.replace(/[^\d.]/g, '').length;

    const formatted = formatAmount(input.value);
    if (input.value !== formatted) input.value = formatted;

    form.amounts[id] = formatted;
    form.clearErrors(`amounts.${id}`);
    notice.value = '';

    keepFocus(input, Math.min(keep, formatted.replace(/,/g, '').length));
}

const typedCount = computed(() => allRows.value.filter((r) => hasTyped(r.id)).length);

const rowErrorCount = computed(
    () => Object.keys(form.errors).filter((k) => k.startsWith('amounts.')).length,
);

const banner = computed(() => {
    if (notice.value) return notice.value;
    if (form.errors.amounts) return form.errors.amounts;
    if (rowErrorCount.value) {
        return `Nothing was saved. Fix the ${rowErrorCount.value} row${rowErrorCount.value === 1 ? '' : 's'} marked below.`;
    }
    return '';
});

/* ----- Save: only typed rows of the selected option ----- */
function submit() {
    const amounts = {};
    for (const r of allRows.value) {
        const v = String(form.amounts[r.id] ?? '').trim();
        if (v !== '') amounts[r.id] = v;
    }

    if (Object.keys(amounts).length === 0) {
        notice.value = 'Type at least one amount.';
        return;
    }

    notice.value = '';

    form.transform(() => ({ amounts })).post(route('vouchers.amounts'), {
        preserveScroll: true,
        preserveState: true,
        // reload the tables, and keep the dialog list when the save is refused
        only: ['groups', 'amountables'],
        onSuccess: () => close(),
        onError: async () => {
            clearSearch();
            await nextTick();
            scrollToRow('tr.bad');
        },
    });
}

/* ----- Open / close the <v-dialog> (v-model="show") ----- */
function open() {
    selected.value = '';
    clearSearch();
    notice.value = '';
    form.reset();
    form.clearErrors();

    isOpen.value = true;
    show.value = true;

    // load the lazy `amountables` prop
    loading.value = true;
    router.reload({
        only: ['amountables'],
        preserveScroll: true,
        preserveState: true,
        onFinish: () => (loading.value = false),
    });
}

function close() {
    show.value = false;
}

// the content exists now: focus the first field
function onEntered() {
    groupSelect.value?.focus();
}

// runs after the dialog has finished closing (Cancel or after a successful save)
function onClosed() {
    clearSearch();
    isOpen.value = false;
    form.reset();
    form.clearErrors();
}

onBeforeUnmount(() => clearTimeout(searchTimer));

// the page pauses its auto-refresh while this is true
defineExpose({ open, isOpen });
</script>

<template>
    <v-dialog
        v-model="show"
        persistent
        scrollable
        max-width="860"
        scrim="#0d1b38"
        opacity="0.55"
        @after-enter="onEntered"
        @after-leave="onClosed"
    >
        <v-card class="popup-card" rounded="xl">
            <form @submit.prevent="submit" autocomplete="off" novalidate>
                <div class="popup-head">
                    <h3 id="amount-title">Change amount</h3>
                    <p>
                        Processing and To Be Advise vouchers. The original amount is kept; the new
                        amount is what the tables show.
                    </p>
                </div>

                <div v-if="banner" class="banner" role="alert">{{ banner }}</div>

                <div class="fld">
                    <label for="amount-group">Document Type / Fund Name</label>
                    <select id="amount-group" ref="groupSelect" v-model="selected" :disabled="groups.length === 0">
                        <option value="" disabled>Select a document type or fund name</option>
                        <option v-for="g in groups" :key="g.key" :value="g.key">
                            {{ g.name }} ({{ g.rows.length }})
                        </option>
                    </select>
                </div>

                <div class="fld">
                    <label for="amount-dv">DV No.</label>
                    <div class="search-row">
                        <input
                            id="amount-dv"
                            type="search"
                            v-model="dvInput"
                            placeholder="ex. 200-2026-10-0066"
                            :disabled="!current"
                            @keydown.enter.prevent="applyNow"
                        />
                        <button
                            v-if="dvInput !== ''"
                            type="button"
                            class="btn btn-light"
                            @click="clearSearch"
                        >
                            Show all
                        </button>
                    </div>
                    <p v-if="message" class="msg" role="status">{{ message }}</p>
                </div>

                <div class="list">
                    <div v-if="loading && rows.length === 0" class="empty">Loading vouchers…</div>
                    <div v-else-if="groups.length === 0" class="empty">
                        No Processing or To Be Advise voucher is available.
                    </div>
                    <div v-else-if="!current" class="empty">
                        Select a document type or fund name to see its vouchers.
                    </div>

                    <div v-else ref="scroller" class="scroller">
                        <table>
                            <thead>
                                <tr>
                                    <th class="c-dv">DV No.</th>
                                    <th class="c-part">Particulars</th>
                                    <th class="c-cur">Current amount</th>
                                    <th class="c-new">New amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="r in view"
                                    :key="r.id"
                                    :class="{ focus: isMatch(r), bad: form.errors['amounts.' + r.id] }"
                                >
                                    <td class="c-dv">{{ r.dv_number }}</td>
                                    <td class="c-part">{{ r.particulars }}</td>
                                    <td class="c-cur">
                                        <span class="cur">&#8369;{{ money(r.amount) }}</span>
                                        <small v-if="r.changed" class="orig">
                                            Original &#8369;{{ money(r.original) }}
                                        </small>
                                    </td>
                                    <td class="c-new">
                                        <div class="money-in">
                                            <span aria-hidden="true">&#8369;</span>
                                            <input
                                                type="text"
                                                inputmode="decimal"
                                                maxlength="18"
                                                placeholder="0.00"
                                                :value="form.amounts[r.id] ?? ''"
                                                :aria-label="`New amount for ${r.dv_number}`"
                                                :aria-invalid="form.errors['amounts.' + r.id] ? 'true' : undefined"
                                                @input="onAmountInput(r.id, $event)"
                                            />
                                        </div>
                                        <small v-if="form.errors['amounts.' + r.id]" class="row-error">
                                            {{ form.errors['amounts.' + r.id] }}
                                        </small>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="popup-actions">
                    <span class="count">{{ typedCount }} to save</span>
                    <button type="button" class="btn btn-light" @click="close">Cancel</button>
                    <button type="submit" class="btn" :disabled="form.processing || !current">
                        {{ form.processing ? 'Saving…' : 'Save Amounts' }}
                    </button>
                </div>
            </form>
        </v-card>
    </v-dialog>
</template>

<style scoped>
/* v-dialog moves its content outside .page, so the colors are defined here on the card
   (same variables and values as CheckNumberDialog.vue). The corner radius comes from
   rounded="xl" on the v-card. */
.popup-card {
    --navy: #14274e;
    --ink: #1c2540;
    --muted: #6b7694;
    --line: #e4e8f0;
    --gold: #d4a53a;
    --danger: #b42318;
    --danger-soft: #fdeceb;

    padding: 26px;
    overflow-y: auto;
    background: #fff;
    color: var(--ink);
    border-top: 4px solid var(--gold);
    box-shadow: 0 24px 60px rgba(5, 12, 30, 0.4);
    font-family: 'Public Sans', 'Segoe UI', system-ui, -apple-system, Arial, sans-serif;
    font-size: 14px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
}

.popup-card,
.popup-card * {
    box-sizing: border-box;
}

.popup-head {
    margin-bottom: 18px;
}

.popup-head h3 {
    margin: 0;
    font-size: 18px;
}

.popup-head p {
    margin: 2px 0 0;
    color: var(--muted);
    font-size: 13px;
}

.banner {
    margin: 0 0 14px;
    padding: 10px 14px;
    border: 1px solid #f5c2be;
    border-radius: 10px;
    background: var(--danger-soft);
    color: var(--danger);
    font-weight: 500;
}

.fld {
    margin-bottom: 14px;
}

.fld label {
    display: block;
    margin-bottom: 6px;
    font-size: 13px;
    font-weight: 600;
}

.fld select,
.fld input {
    width: 100%;
    padding: 10px 12px;
    border: 1px solid #cfd6e4;
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
}

.fld select:focus,
.fld input:focus,
.money-in input:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: 0 0 0 3px rgba(212, 165, 58, 0.35);
}

.fld select:disabled,
.fld input:disabled {
    background: #f3f5fa;
    cursor: not-allowed;
}

.search-row {
    display: flex;
    gap: 8px;
}

.search-row input {
    flex: 1;
    min-width: 0;
}

.msg {
    margin: 8px 0 0;
    color: var(--danger);
    font-size: 13px;
    font-weight: 500;
}

/* ----- List ----- */
.list {
    --box: 340px;
    margin-bottom: 18px;
    border: 1px solid var(--line);
    border-radius: 10px;
    overflow: hidden;
}

.scroller {
    max-height: var(--box);
    overflow-y: auto;
}

.empty {
    padding: 44px 16px;
    text-align: center;
    color: var(--muted);
}

table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
}

th,
td {
    padding: 10px 12px;
    border-bottom: 1px solid var(--line);
    text-align: left;
    vertical-align: top;
}

/* header stays visible while the rows scroll */
thead th {
    position: sticky;
    top: 0;
    z-index: 1;
    background: #f7f9fc;
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
}

.c-dv {
    width: 170px;
    white-space: nowrap;
    font-weight: 600;
    color: var(--navy);
}

.c-part {
    overflow-wrap: anywhere;
}

.c-cur {
    width: 150px;
    white-space: nowrap;
}

.c-new {
    width: 180px;
}

.cur {
    display: block;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

.orig {
    display: block;
    color: var(--muted);
    font-size: 12px;
    font-variant-numeric: tabular-nums;
}

/* the peso sign sits inside the input box, like the amount field of the voucher form */
.money-in {
    position: relative;
}

.money-in span {
    position: absolute;
    left: 10px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--muted);
    font-weight: 600;
    pointer-events: none;
}

.money-in input {
    width: 100%;
    padding: 8px 10px 8px 26px;
    border: 1px solid #cfd6e4;
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
    font-variant-numeric: tabular-nums;
}

tr.focus td {
    background: #fff6dc;
}

tr.focus td:first-child {
    box-shadow: inset 3px 0 0 var(--gold);
}

tr.bad td {
    background: var(--danger-soft);
}

tr.bad input,
.money-in input[aria-invalid='true'] {
    border-color: var(--danger);
}

.row-error {
    display: block;
    margin-top: 4px;
    color: var(--danger);
    font-size: 12px;
    font-weight: 500;
}

/* ----- Footer ----- */
.popup-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
}

.count {
    margin-right: auto;
    color: var(--muted);
    font-size: 13px;
}

.btn {
    padding: 9px 16px;
    border: 0;
    border-radius: 8px;
    background: var(--navy);
    color: #fff;
    font: inherit;
    font-weight: 600;
    cursor: pointer;
    white-space: nowrap;
    transition: background 0.15s ease, transform 0.1s ease;
}

.btn:hover:not(:disabled) {
    background: #1f3a73;
}

.btn:active:not(:disabled) {
    transform: scale(0.97);
}

.btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

.btn-light {
    background: #fff;
    color: var(--navy);
    border: 1px solid #cfd6e4;
}

.btn-light:hover:not(:disabled) {
    background: #f3f5fa;
}

.btn:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

@media (max-width: 640px) {
    .popup-card {
        padding: 18px;
    }

    .c-dv {
        width: 130px;
    }

    .c-cur,
    .c-new {
        width: 140px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .btn {
        transition: none;
    }
}
</style>
