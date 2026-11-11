<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';

// rows (from PageController@checkables):
//   { id, dv_number, particulars, document, fund }[]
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

// checks: { [voucher id]: "7569" }  (kept while you edit, also after an error)
const form = useForm({ checks: {} });

const SEARCH_DELAY_MS = 300;
const collator = new Intl.Collator(undefined, { numeric: true });
const keyOf = (s) => String(s ?? '').trim().toLowerCase();
const hasTyped = (id) => String(form.checks[id] ?? '').trim() !== '';

/* ----- DV No. helpers -----
   A DV number can have any number of parts, so nothing here depends on how many there are.
   norm():     no spaces, no dash at the very end, lower case
   prefixOf(): everything before the last number (the part after the last dash);
               null when there is no dash to split on */
const norm = (s) => String(s ?? '').replace(/\s+/g, '').replace(/-+$/, '').toLowerCase();
const prefixOf = (s) => {
    const i = s.lastIndexOf('-');
    return i > 0 ? s.slice(0, i) : null;
};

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

// Every row of the selected option, in normal DV No. order
const allRows = computed(() =>
    (current.value?.rows ?? []).slice().sort((a, b) => collator.compare(a.dv_number, b.dv_number)),
);

/* ----- What the list shows (rows never move because of typed values) -----
   1. Nothing typed: every row.
   2. Rows whose prefix is the same as the prefix of the typed DV No.
   3. If no row has that prefix (half-typed, no dash, unknown prefix):
      the rows whose DV No. contains the typed text.
   Always in normal order. */
const typedDv = computed(() => norm(dvQuery.value));

const view = computed(() => {
    const all = allRows.value;
    const q = typedDv.value;
    if (q === '') return all;

    const prefix = prefixOf(q);
    if (prefix !== null) {
        const samePrefix = all.filter((r) => prefixOf(norm(r.dv_number)) === prefix);
        if (samePrefix.length) return samePrefix;
    }

    return all.filter((r) => norm(r.dv_number).includes(q));
});

// The row that equals the typed DV No. exactly gets the yellow highlight
const isMatch = (r) => typedDv.value !== '' && norm(r.dv_number) === typedDv.value;
const focusId = computed(() => view.value.find(isMatch)?.id ?? null);

// Scroll the highlighted row to the middle of the list, so rows show above and below it
function centerRow() {
    const box = scroller.value;
    const row = box?.querySelector('tr.focus');
    if (!box || !row) return;

    // the sticky header covers the top of the box
    const head = box.querySelector('thead')?.offsetHeight ?? 0;
    const visible = box.clientHeight - head;
    const rowRect = row.getBoundingClientRect();
    const boxRect = box.getBoundingClientRect();

    box.scrollTop += rowRect.top - boxRect.top - head - (visible - rowRect.height) / 2;
}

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
let lastFocusId = null; // the highlighted row we already scrolled to

watch(dvInput, (v) => {
    clearTimeout(searchTimer);
    // type="search" can send null when its clear button is used
    searchTimer = setTimeout(() => (dvQuery.value = String(v ?? '').trim()), SEARCH_DELAY_MS);
});

// A new highlighted row is scrolled into view once. The same row stays where it is.
// With no highlighted row the list starts from the top again.
watch(dvQuery, async () => {
    await nextTick();

    const box = scroller.value;
    if (!box) {
        lastFocusId = null;
        return;
    }

    const id = focusId.value;
    if (id !== null) {
        if (id !== lastFocusId) centerRow();
    } else if (rowErrorCount.value === 0) {
        box.scrollTop = 0; // (after a refused save the first bad row is scrolled to instead)
    }

    lastFocusId = id;
});

// Enter applies the text right away (and never submits the form)
function applyNow() {
    clearTimeout(searchTimer);
    dvQuery.value = String(dvInput.value ?? '').trim();
}

// "Show all": empty box, every row of the selected option in normal order
function clearSearch() {
    clearTimeout(searchTimer);
    dvInput.value = '';
    dvQuery.value = '';
    lastFocusId = null;
}

watch(selected, () => {
    clearSearch();
    notice.value = '';
});

/* ----- Typing check numbers ----- */
// Rows never move while typing, so the input keeps its focus. Digits only: when something
// else was typed it is removed, and the cursor is put back where it was.
function onCheckInput(id, e) {
    const input = e.target;
    const digits = input.value.replace(/\D/g, '').slice(0, 20);

    if (input.value !== digits) {
        const keep = input.value
            .slice(0, input.selectionStart ?? input.value.length)
            .replace(/\D/g, '').length;
        const pos = Math.min(keep, digits.length);

        input.value = digits;
        try {
            input.setSelectionRange(pos, pos);
        } catch {
            /* not supported: the cursor stays where the browser puts it */
        }
    }

    form.checks[id] = digits;
    form.clearErrors(`checks.${id}`);
    notice.value = '';
}

// Every row with a typed value, also the ones the search is hiding
const typedCount = computed(
    () => allRows.value.filter((r) => hasTyped(r.id)).length,
);

const rowErrorCount = computed(
    () => Object.keys(form.errors).filter((k) => k.startsWith('checks.')).length,
);

const banner = computed(() => {
    if (notice.value) return notice.value;
    if (form.errors.checks) return form.errors.checks;
    if (rowErrorCount.value) {
        return `Nothing was saved. Fix the ${rowErrorCount.value} row${rowErrorCount.value === 1 ? '' : 's'} marked below.`;
    }
    return '';
});

/* ----- Save: only typed rows of the selected option ----- */
function submit() {
    const checks = {};
    for (const r of allRows.value) {
        const v = String(form.checks[r.id] ?? '').trim();
        if (v !== '') checks[r.id] = v;
    }

    if (Object.keys(checks).length === 0) {
        notice.value = 'Type at least one check number.';
        return;
    }

    notice.value = '';

    form.transform(() => ({ checks })).post(route('vouchers.check_numbers'), {
        preserveScroll: true,
        preserveState: true,
        // reload the tables, and keep the dialog list when the save is refused
        only: ['groups', 'checkables'],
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

    // load the lazy `checkables` prop
    loading.value = true;
    router.reload({
        only: ['checkables'],
        preserveScroll: true,
        preserveState: true,
        onFinish: () => (loading.value = false),
    });
}

function close() {
    show.value = false;
}

// the content exists now: focus the first field (what the native dialog did by itself)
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
        max-width="760"
        scrim="#0d1b38"
        opacity="0.55"
        @after-enter="onEntered"
        @after-leave="onClosed"
    >
        <v-card class="popup-card" rounded="xl">
            <form @submit.prevent="submit" autocomplete="off" novalidate>
                <div class="popup-head">
                    <h3 id="check-title">Add check numbers</h3>
                    <p>Processing and To Be Advise vouchers that have no check number yet.</p>
                </div>

                <div v-if="banner" class="banner" role="alert">{{ banner }}</div>

                <div class="fld">
                    <label for="check-group">Document Type / Fund Name</label>
                    <select id="check-group" ref="groupSelect" v-model="selected" :disabled="groups.length === 0">
                        <option value="" disabled>Select a document type or fund name</option>
                        <option v-for="g in groups" :key="g.key" :value="g.key">
                            {{ g.name }} ({{ g.rows.length }})
                        </option>
                    </select>
                </div>

                <div class="fld">
                    <label for="check-dv">DV No.</label>
                    <div class="search-row">
                        <input
                            id="check-dv"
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
                </div>

                <div class="list">
                    <div v-if="loading && rows.length === 0" class="empty">Loading vouchers…</div>
                    <div v-else-if="groups.length === 0" class="empty">
                        No Processing or To Be Advise voucher is waiting for a check number.
                    </div>
                    <div v-else-if="!current" class="empty">
                        Select a document type or fund name to see its vouchers.
                    </div>
                    <div v-else-if="view.length === 0" class="empty" role="status">No vouchers found</div>

                    <div v-else ref="scroller" class="scroller">
                        <table>
                            <thead>
                                <tr>
                                    <th class="c-dv">DV No.</th>
                                    <th class="c-part">Particulars</th>
                                    <th class="c-check">Check No.</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="r in view"
                                    :key="r.id"
                                    :class="{ focus: isMatch(r), bad: form.errors['checks.' + r.id] }"
                                >
                                    <td class="c-dv">{{ r.dv_number }}</td>
                                    <td class="c-part">{{ r.particulars }}</td>
                                    <td class="c-check">
                                        <input
                                            type="text"
                                            inputmode="numeric"
                                            maxlength="20"
                                            placeholder="ex. 7569"
                                            :value="form.checks[r.id] ?? ''"
                                            :aria-label="`Check number for ${r.dv_number}`"
                                            :aria-invalid="form.errors['checks.' + r.id] ? 'true' : undefined"
                                            @input="onCheckInput(r.id, $event)"
                                        />
                                        <small v-if="form.errors['checks.' + r.id]" class="row-error">
                                            {{ form.errors['checks.' + r.id] }}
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
                        {{ form.processing ? 'Saving…' : 'Save Check Numbers' }}
                    </button>
                </div>
            </form>
        </v-card>
    </v-dialog>
</template>

<style scoped>
/* v-dialog moves its content outside .page, so the colors are defined here on the card
   (same variables and values as .page in EmployeeHomePage.vue). */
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
td input:focus {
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
    width: 190px;
    white-space: nowrap;
    font-weight: 600;
    color: var(--navy);
}

.c-part {
    overflow-wrap: anywhere;
}

.c-check {
    width: 190px;
}

td input {
    width: 100%;
    padding: 8px 10px;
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
td input[aria-invalid='true'] {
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

    .c-dv,
    .c-check {
        width: 140px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .btn {
        transition: none;
    }
}
</style>
