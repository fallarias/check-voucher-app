<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';

// rows (from PageController@amountables):
//   { id, dv_number, particulars, document, fund, amount, original, changed }[]
//   amount   = what the tables show now (new_amount if set, else the original)
//   original = the untouched `amount` column
const props = defineProps({
    rows: { type: Array, default: () => [] },
});

const show = ref(false); // v-model of the <v-dialog>
const scroller = ref(null); // main list scroll box
const cardScroller = ref(null); // "Entered values" scroll box
const groupSelect = ref(null);
const isOpen = ref(false); // true from open() until the dialog has finished closing
const loading = ref(false);

const selected = ref(null); // key of the chosen Document Type / Fund Name
const dvInput = ref(''); // what is typed in the DV No. box
const dvQuery = ref(''); // the typed text after the 300 ms delay (this is what filters the list)
const notice = ref(''); // shown above the list

// ids of the rows that live in the "Entered values" card, in the order they were moved there.
// A row is either in the main list or in this card, never in both.
const entered = ref([]);
const flashId = ref(null); // the card entry that is growing / glowing right now

// amounts: { [voucher id]: "14,500.00" }  (kept while you edit, also after an error)
const form = useForm({ amounts: {} });

const SEARCH_DELAY_MS = 300;
const FLASH_MS = 2000;
const collator = new Intl.Collator(undefined, { numeric: true });
const keyOf = (s) => String(s ?? '').trim().toLowerCase();
const hasTyped = (id) => String(form.amounts[id] ?? '').trim() !== '';

const money = (n) =>
    Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const reduceMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
// same breakpoint as the CSS: the card sits below the popup
const isNarrow = () => window.matchMedia('(max-width: 1060px)').matches;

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

/* ----- Rows in the side card ----- */
const rowById = computed(() => new Map(allRows.value.map((r) => [r.id, r])));
const enteredSet = computed(() => new Set(entered.value));
const enteredRows = computed(() => entered.value.map((id) => rowById.value.get(id)).filter(Boolean));

/* ----- What the main list shows -----
   1. Nothing typed: every row.
   2. Rows whose prefix is the same as the prefix of the typed DV No.
   3. If no row has that prefix (half-typed, no dash, unknown prefix):
      the rows whose DV No. contains the typed text.
   Always in normal order. `matches` is that result; `view` is the same list
   without the rows that already sit in the Entered values card. */
const typedDv = computed(() => norm(dvQuery.value));

const matches = computed(() => {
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

const view = computed(() => matches.value.filter((r) => !enteredSet.value.has(r.id)));

// The row that equals the typed DV No. exactly gets the yellow highlight (main list only)
const isMatch = (r) => typedDv.value !== '' && norm(r.dv_number) === typedDv.value;
const focusId = computed(() => view.value.find(isMatch)?.id ?? null);

// The Entered values entry that equals the typed DV No. exactly
const matchedEntryId = computed(() => {
    const q = typedDv.value;
    if (q === '') return null;
    return enteredRows.value.find((r) => norm(r.dv_number) === q)?.id ?? null;
});

// Everything the search matches is already in the card
const coveredText = computed(() =>
    matches.value.length === 1
        ? 'This voucher is already in Entered values.'
        : 'All matching vouchers are already in Entered values.',
);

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

function scrollToRow(box, selector) {
    const row = box?.querySelector(selector);
    if (!box || !row) return;

    // sticky header covers the top of the box, so leave room for it
    const head = box.querySelector('thead, .entries-head');
    box.scrollTop +=
        row.getBoundingClientRect().top - box.getBoundingClientRect().top - (head?.offsetHeight ?? 0);
}

/* ----- Automatic search: the list follows the box 300 ms after the last key press ----- */
let searchTimer;
let lastFocusId = null; // the highlighted row we already scrolled to
let usedSearch = ''; // the last search text that was applied; it can play the flash only once

watch(dvInput, (v) => {
    clearTimeout(searchTimer);
    // type="search" can send null when its clear button is used
    searchTimer = setTimeout(() => (dvQuery.value = String(v ?? '').trim()), SEARCH_DELAY_MS);
});

// A new highlighted row is scrolled into view once. The same row stays where it is.
// With no highlighted row the list starts from the top again.
watch(dvQuery, async () => {
    // A search whose text really changed and that matches an Entered values entry plays the
    // flash. The same text again, or the text that was already in the box when a row moved
    // into the card, never does.
    const q = typedDv.value;
    const entryId = matchedEntryId.value;
    const fresh = q !== usedSearch;
    usedSearch = q;

    await nextTick();

    if (fresh && entryId !== null) flashEntry(entryId);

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

// Enter in the DV box applies the text right away (and never submits the form)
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
    usedSearch = '';
}

watch(selected, () => {
    clearSearch();
    resetEntered();
    notice.value = '';
});

/* ----- Gold flash on the card entry that a search matched -----
   Started only by the dvQuery watcher above: you searched a DV No. that is already in the
   card, and the search text changed since the last search. A row moving into the card never
   plays it. */
let flashTimer;

function flashEntry(id) {
    if (flashId.value === id) return; // already animating

    scrollCardTo(id);

    flashId.value = id;
    clearTimeout(flashTimer);
    flashTimer = setTimeout(() => (flashId.value = null), FLASH_MS);
}

// Bring one card entry to the middle of the card (works with reduced motion too: no animation)
function scrollCardTo(id) {
    const box = cardScroller.value;
    const el = box?.querySelector(`[data-entry="${id}"]`);
    if (!box || !el) return;

    const behavior = reduceMotion() ? 'auto' : 'smooth';

    if (isNarrow()) {
        // the card is below the popup: this also scrolls the popup so the entry is on screen
        el.scrollIntoView({ block: 'nearest', behavior });
        return;
    }

    const head = box.querySelector('.entries-head')?.offsetHeight ?? 0;
    const boxRect = box.getBoundingClientRect();
    const elRect = el.getBoundingClientRect();
    const top =
        box.scrollTop + (elRect.top - boxRect.top) - head - (box.clientHeight - head - elRect.height) / 2;
    box.scrollTo({ top: Math.max(0, top), behavior });
}

// Only scroll when the entry is not fully visible (used for a row that was just moved in)
function revealInCard(id) {
    const box = cardScroller.value;
    const el = box?.querySelector(`[data-entry="${id}"]`);
    if (!box || !el) return;

    const head = box.querySelector('.entries-head')?.offsetHeight ?? 0;
    const boxRect = box.getBoundingClientRect();
    const elRect = el.getBoundingClientRect();

    if (elRect.bottom > boxRect.bottom) box.scrollTop += elRect.bottom - boxRect.bottom + 8;
    else if (elRect.top < boxRect.top + head) box.scrollTop -= boxRect.top + head - elRect.top + 8;
}

/* ----- Keep the focused input under the mouse -----
   When a row leaves a list the rows below it move up. This runs the change, then scrolls the
   list the focused input is in by the same distance, so that input stays where it was. */
async function keepStable(change) {
    const el = document.activeElement;
    const box = el?.closest?.('.scroller, .entries') ?? null;
    const before = box ? el.getBoundingClientRect().top : 0;

    change();
    await nextTick();

    if (box && el.isConnected) {
        box.scrollTop += el.getBoundingClientRect().top - before;
    }
}

/* ----- Moving rows between the main list and the card -----
   A row moves to the card when you LEAVE its input (click away, Tab or Enter), never while
   you type. A card entry whose input is empty leaves the card when you click away.
   If the mouse button is still down while the focus changes (you are clicking into another
   input), the move waits until the button is released, so the click lands on the row you
   aimed at. */
const pendingIn = new Map(); // voucher id -> the input that was left (main list)
const pendingOut = new Map(); // voucher id -> the input that was left (card, empty)
let pointerDown = false;
let failSafe;

function schedule() {
    if (pointerDown) {
        // the pointer-up handler runs this; the timer only covers a lost pointer-up
        clearTimeout(failSafe);
        failSafe = setTimeout(settle, 2000);
        return;
    }
    setTimeout(settle, 0); // after the focus has landed on the next element
}

async function settle() {
    const active = document.activeElement;

    // an input that still has focus (the whole window lost focus) is not "left"
    const moveIn = [...pendingIn]
        .filter(([id, el]) => el !== active && hasTyped(id) && !enteredSet.value.has(id))
        .map(([id]) => id);
    const moveOut = [...pendingOut]
        .filter(([id, el]) => el !== active && !hasTyped(id) && enteredSet.value.has(id))
        .map(([id]) => id);

    pendingIn.clear();
    pendingOut.clear();

    if (!moveIn.length && !moveOut.length) return;

    await keepStable(() => {
        const next = entered.value.filter((id) => !moveOut.includes(id));
        for (const id of moveIn) if (!next.includes(id)) next.push(id);
        entered.value = next;
    });

    // show the newest entry (no animation: the gold flash is only for searches)
    const newest = moveIn[moveIn.length - 1];
    if (newest !== undefined) {
        await nextTick();
        revealInCard(newest);
    }
}

function onPointerDown() {
    pointerDown = true;
}

function onPointerUp() {
    pointerDown = false;
    // after the click handlers of this release have run
    setTimeout(settle, 0);
}

onMounted(() => {
    document.addEventListener('pointerdown', onPointerDown, true);
    document.addEventListener('pointerup', onPointerUp, true);
    document.addEventListener('pointercancel', onPointerUp, true);
});

function onMainBlur(id, e) {
    if (!hasTyped(id)) return;
    pendingIn.set(id, e.target);
    schedule();
}

function onCardBlur(id, e) {
    if (hasTyped(id)) return;
    pendingOut.set(id, e.target);
    schedule();
}

// Enter in a main list input: go to the next row's input (that move sends this row to the card)
function onEnterMain(e) {
    let next = e.target.closest('tr')?.nextElementSibling;
    while (next) {
        const input = next.querySelector('input');
        if (input) {
            input.focus();
            return;
        }
        next = next.nextElementSibling;
    }
    e.target.blur();
}

// Enter in a card input: just leave it
const onEnterCard = (e) => e.target.blur();

// The "x": clear the value and take the entry out of the card (the row returns to the main list)
function clearEntry(id) {
    pendingIn.delete(id);
    pendingOut.delete(id);

    keepStable(() => {
        form.amounts[id] = '';
        form.clearErrors(`amounts.${id}`);
        entered.value = entered.value.filter((x) => x !== id);
        if (flashId.value === id) flashId.value = null;
        notice.value = '';
    });
}

function resetEntered() {
    pendingIn.clear();
    pendingOut.clear();
    entered.value = [];
    flashId.value = null;
    clearTimeout(flashTimer);
}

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

/* ----- Typing amounts (main list and card use the same rules) ----- */
// Rows never move while typing, so the input keeps its focus. Only the cursor needs help
// when a comma is added or removed: `keep` = how many digits / dots sit before the cursor
// (commas are not counted).
function placeCursor(input, keep) {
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
    const keep = input.value
        .slice(0, input.selectionStart ?? input.value.length)
        .replace(/[^\d.]/g, '').length;

    const formatted = formatAmount(input.value);
    if (input.value !== formatted) {
        input.value = formatted;
        placeCursor(input, Math.min(keep, formatted.replace(/,/g, '').length));
    }

    form.amounts[id] = formatted;
    form.clearErrors(`amounts.${id}`);
    notice.value = '';
}

// Only values you typed count (a new amount that was already saved before is not counted).
// Every row with a typed value, also the ones the search is hiding
const typedCount = computed(() => allRows.value.filter((r) => hasTyped(r.id)).length);

// The Document Type / Fund Name field stays locked while any value is typed
const locked = computed(() => typedCount.value > 0);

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

/* ----- Save: every typed row of the selected option, in one request ----- */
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
            scrollToRow(scroller.value, 'tr.bad');
            scrollToRow(cardScroller.value, '.entry.bad');
        },
    });
}

/* ----- Open / close the <v-dialog> (v-model="show") ----- */
function open() {
    selected.value = null;
    clearSearch();
    resetEntered();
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
    resetEntered();
    isOpen.value = false;
    form.reset();
    form.clearErrors();
}

onBeforeUnmount(() => {
    clearTimeout(searchTimer);
    clearTimeout(flashTimer);
    clearTimeout(failSafe);
    document.removeEventListener('pointerdown', onPointerDown, true);
    document.removeEventListener('pointerup', onPointerUp, true);
    document.removeEventListener('pointercancel', onPointerUp, true);
});

// the page pauses its auto-refresh while this is true
defineExpose({ open, isOpen });
</script>

<template>
    <v-dialog
        v-model="show"
        persistent
        max-width="1160"
        scrim="#0d1b38"
        opacity="0.55"
        @after-enter="onEntered"
        @after-leave="onClosed"
    >
        <div class="dialog-wrap">
            <!-- Main popup -->
            <v-card class="popup-card main-card" rounded="xl">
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
                        <v-select
                            id="amount-group"
                            ref="groupSelect"
                            v-model="selected"
                            :items="groups"
                            :item-title="(g) => `${g?.name ?? ''} (${g?.rows?.length ?? 0})`"
                            item-value="key"
                            :disabled="groups.length === 0 || locked"
                            placeholder="Select a document type or fund name"
                            persistent-placeholder
                            variant="outlined"
                            density="compact"
                            rounded="lg"
                            color="#14274e"
                            hide-details
                        />
                        <small v-if="locked" class="lock-note">
                            Locked while amounts are typed. Save them, or press x to remove them.
                        </small>
                    </div>

                    <div class="fld">
                        <label for="amount-dv">DV No.</label>
                        <div class="search-row">
                            <v-text-field
                                id="amount-dv"
                                v-model="dvInput"
                                type="search"
                                placeholder="ex. 200-2026-10-0066"
                                autocomplete="off"
                                :disabled="!current"
                                variant="outlined"
                                density="compact"
                                rounded="lg"
                                color="#14274e"
                                hide-details
                                @keydown.enter.prevent="applyNow"
                            />
                            <v-btn
                                v-if="dvInput !== ''"
                                class="btn-cancel text-none"
                                type="button"
                                color="primary"
                                variant="outlined"
                                rounded="lg"
                                @click="clearSearch"
                            >
                                Show all
                            </v-btn>
                        </div>
                    </div>

                    <div class="list">
                        <div v-if="loading && rows.length === 0" class="empty">Loading vouchers…</div>
                        <div v-else-if="groups.length === 0" class="empty">
                            No Processing or To Be Advise voucher is available.
                        </div>
                        <div v-else-if="!current" class="empty">
                            Select a document type or fund name to see its vouchers.
                        </div>
                        <div v-else-if="matches.length === 0" class="empty" role="status">No vouchers found</div>
                        <div v-else-if="view.length === 0" class="empty" role="status">{{ coveredText }}</div>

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
                                                    @blur="onMainBlur(r.id, $event)"
                                                    @keydown.enter.prevent="onEnterMain"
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
                        <v-btn
                            class="btn-cancel text-none"
                            type="button"
                            color="primary"
                            variant="outlined"
                            rounded="lg"
                            @click="close"
                        >
                            Cancel
                        </v-btn>
                        <v-btn
                            class="btn-go text-none"
                            type="submit"
                            color="primary"
                            variant="flat"
                            rounded="lg"
                            :disabled="form.processing || !current"
                        >
                            {{ form.processing ? 'Saving…' : 'Save Amounts' }}
                        </v-btn>
                    </div>
                </form>
            </v-card>

            <!-- Entered values: beside the popup, below it on narrow screens -->
            <v-card
                class="popup-card side-card"
                rounded="xl"
                role="region"
                aria-labelledby="entered-title"
            >
                <div class="side-head">
                    <h3 id="entered-title">Entered values</h3>
                    <span class="pill">{{ enteredRows.length }}</span>
                </div>
                <p class="side-note">New amounts you typed. Edit them here, or press x to remove one.</p>

                <div ref="cardScroller" class="entries">
                    <div class="entries-head">
                        <span>DV No.</span>
                        <span>New amount</span>
                        <span aria-hidden="true"></span>
                    </div>

                    <div class="entries-body">
                        <div v-if="enteredRows.length === 0" class="entries-empty">
                            Nothing entered yet.
                        </div>

                        <div
                            v-for="r in enteredRows"
                            :key="r.id"
                            class="entry"
                            :class="{ flash: flashId === r.id, bad: form.errors['amounts.' + r.id] }"
                            :data-entry="r.id"
                        >
                            <span class="e-dv">{{ r.dv_number }}</span>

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
                                    @blur="onCardBlur(r.id, $event)"
                                    @keydown.enter.prevent="onEnterCard"
                                />
                            </div>

                            <v-btn
                                class="e-x"
                                type="button"
                                icon="mdi-close"
                                variant="text"
                                size="x-small"
                                density="comfortable"
                                :aria-label="`Remove the new amount for ${r.dv_number}`"
                                @click="clearEntry(r.id)"
                            />

                            <small v-if="form.errors['amounts.' + r.id]" class="row-error">
                                {{ form.errors['amounts.' + r.id] }}
                            </small>
                        </div>
                    </div>
                </div>
            </v-card>
        </div>
    </v-dialog>
</template>

<style scoped>
/* v-dialog moves its content outside .page, so the colors are defined here on the cards
   (same variables and values as CheckNumberDialog.vue). */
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

/* ----- Layout: popup and Entered values side by side ----- */
.dialog-wrap {
    display: flex;
    align-items: stretch;
    gap: 16px;
    width: 100%;
    min-height: 0;
}

.main-card {
    flex: 1 1 0;
    min-width: 0;
    max-height: calc(100vh - 48px);
}

.side-card {
    flex: 0 0 380px;
    padding: 26px 22px;
    display: flex;
    flex-direction: column;
    max-height: calc(100vh - 48px);
    overflow: hidden;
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

/* ----- v-select / v-text-field: one navy border on focus, nothing else -----
   app.css draws the focus border (navy) plus a gold glow; the glow is switched off here and
   the native <input> never draws its own border, outline or ring (same as ManageAccounts.vue). */
.popup-card :deep(.v-input) {
    --ps-border: #cfd6e4;
    --ps-border-hover: #aeb8cf;
    --ps-border-focus: #14274e;
    --ps-glow: transparent;
}

.popup-card :deep(.v-field) {
    background: #fff;
    color: var(--ink);
    font-size: 14px;
}

/* select = same size as the DV No. box, placeholder centered */
.popup-card :deep(.v-select .v-field) {
    height: 48px;
    min-height: 48px;
}

.popup-card :deep(.v-select .v-field__field) {
    height: 100%;
    min-height: 0;
    align-items: center;
}

.popup-card :deep(.v-select .v-field__input) {
    height: 100%;
    min-height: 0;
    padding-top: 0;
    padding-bottom: 0;
    align-items: center;
}

.popup-card :deep(.v-select .v-field__input input) {
    height: 100%;
    padding: 10;
}

.popup-card :deep(.v-field--variant-outlined.v-field--focused) {
    border-color: #14274e;
    box-shadow: none;
}

.popup-card :deep(.v-field input),
.popup-card :deep(.v-field input:focus),
.popup-card :deep(.v-field input:focus-visible) {
    border: 0;
    border-color: transparent;
    outline: none;
    box-shadow: none;
    background: transparent;
}

.popup-card :deep(.v-field__input input::placeholder) {
    color: #9aa3b8;
    opacity: 1;
}

/* disabled: the old light gray box with normal-size text, not Vuetify's faded look */
.popup-card :deep(.v-field--disabled) {
    opacity: 1;
    background: #f3f5fa;
    color: var(--muted);
    cursor: not-allowed;
}

.lock-note {
    display: block;
    margin-top: 6px;
    color: var(--muted);
    font-size: 12px;
}

.search-row {
    display: flex;
    align-items: stretch;
    gap: 8px;
}

.search-row :deep(.v-input) {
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

/* ----- Plain per-row and card inputs (kept native on purpose, styled to match the fields) ----- */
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

.money-in input:hover {
    border-color: #aeb8cf;
}

/* focus: a single navy border, no ring, no glow */
.money-in input:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: none;
}

.money-in input::placeholder {
    color: #9aa3b8;
    opacity: 1;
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

.popup-card .v-btn.btn-cancel,
.popup-card .v-btn.btn-go {
    font-weight: 600;
    letter-spacing: normal;
    white-space: nowrap;
}

/* Cancel / Show all: white with a navy label and a light gray border */
.popup-card .v-btn.btn-cancel {
    background: #fff;
    color: var(--navy);
    border-color: #cfd6e4;
}

.popup-card .v-btn.btn-cancel :deep(.v-btn__overlay),
.popup-card .v-btn.btn-cancel :deep(.v-btn__underlay) {
    display: none;
}

.popup-card .v-btn.btn-cancel:hover {
    background: #f3f5fa;
}

/* keep the faded navy look of the old disabled button (Vuetify would turn it grey) */
.popup-card .v-btn.btn-go.v-btn--disabled {
    background: var(--navy);
    color: #fff;
    opacity: 0.5;
}

/* ----- Entered values card ----- */
.side-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.side-head h3 {
    margin: 0;
    font-size: 18px;
}

.pill {
    min-width: 26px;
    padding: 2px 10px;
    border-radius: 999px;
    background: #eef1f6;
    color: var(--navy);
    font-size: 13px;
    font-weight: 600;
    text-align: center;
    font-variant-numeric: tabular-nums;
}

.side-note {
    margin: 2px 0 12px;
    color: var(--muted);
    font-size: 13px;
}

/* A plain list on the white card: gray header row, then one tight row per entry.
   --gx is the side room an entry needs to grow to 1.1 without being cut off. */
.entries {
    --gx: 16px;
    flex: 1 1 0;
    min-height: 200px;
    overflow-x: hidden;
    overflow-y: auto;
}

.entries-head,
.entry {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 126px 26px;
    align-items: center;
    column-gap: 6px;
}

/* same gray header look as the main list */
.entries-head {
    position: sticky;
    top: 0;
    z-index: 2;
    padding: 9px calc(var(--gx) + 6px);
    border-bottom: 1px solid var(--line);
    background: #f7f9fc;
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
}

.entries-body {
    padding: 0 var(--gx) 8px;
}

.entries-empty {
    padding: 28px 8px;
    color: var(--muted);
    text-align: center;
}

.entry {
    position: relative;
    row-gap: 2px;
    padding: 5px 6px;
    border: 1px solid transparent;
    border-bottom-color: var(--line);
    scroll-margin-top: 44px; /* room for the sticky header when the entry is scrolled into view */
    transition: transform 0.25s ease, box-shadow 0.25s ease, border-color 0.25s ease;
}

.entry:last-child {
    border-bottom-color: transparent;
}

.entry.bad {
    background: var(--danger-soft);
}

/* a search matched this entry: grow a little, gold border and glow */
.entry.flash {
    z-index: 1;
    transform: scale(1.1);
    border-color: var(--gold);
    border-radius: 8px;
    background: #fff;
    box-shadow: 0 0 0 3px rgba(212, 165, 58, 0.35), 0 8px 20px rgba(20, 39, 78, 0.18);
}

.e-dv {
    min-width: 0;
    overflow-wrap: anywhere;
    font-weight: 600;
    color: var(--navy);
}

/* the "x": a small icon v-btn, same 26px square as before */
.entry .e-x.v-btn {
    width: 26px;
    height: 26px;
    min-width: 0;
    padding: 0;
    border-radius: 6px;
    color: var(--muted);
}

.entry .e-x.v-btn :deep(.v-icon) {
    font-size: 16px;
}

.entry .e-x.v-btn:hover {
    color: var(--danger);
}

.entry .money-in span {
    left: 8px;
}

.entry .money-in input {
    padding: 6px 8px 6px 22px;
}

.entry .row-error {
    grid-column: 1 / -1;
    margin-top: 0;
    text-align: right;
}

/* ----- Narrow screens: Entered values goes below the popup ----- */
@media (max-width: 1060px) {
    .dialog-wrap {
        flex-direction: column;
        max-height: calc(100vh - 48px);
        overflow-y: auto;
    }

    .main-card,
    .side-card {
        flex: none;
        max-height: none;
        overflow: visible;
    }

    .entries {
        flex: none;
        min-height: 120px;
        max-height: 260px;
    }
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
    .entry {
        transition: none;
    }

    /* no growing: the gold border and glow still show */
    .entry.flash {
        transform: none;
    }
}
</style>
