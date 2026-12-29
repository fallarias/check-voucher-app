<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';

// rows (from PageController@checkables):
//   { id, dv_number, particulars, document, fund }[]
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
// Only a row with BOTH a check number and a check date can be in the card.
const entered = ref([]);
const flashId = ref(null); // the card entry that is growing / glowing right now

// ids of the rows that were left with only one of the two values (they show the "both" message)
const incomplete = ref(new Set());

// checks: { [voucher id]: "7569" }, dates: { [voucher id]: "2026-12-14" }
// (kept while you edit, also after an error)
const form = useForm({ checks: {}, dates: {} });

const NEED_BOTH = 'Check number and check date are both needed.';
const SEARCH_DELAY_MS = 300;
const FLASH_MS = 2000;
const collator = new Intl.Collator(undefined, { numeric: true });
const keyOf = (s) => String(s ?? '').trim().toLowerCase();

const hasCheck = (id) => String(form.checks[id] ?? '').trim() !== '';
const hasDate = (id) => String(form.dates[id] ?? '') !== '';
const hasAny = (id) => hasCheck(id) || hasDate(id);
const isComplete = (id) => hasCheck(id) && hasDate(id);
const isHalf = (id) => hasAny(id) && !isComplete(id);

// The message under one input. field = 'checks' | 'dates'
function errorFor(id, field) {
    const error = form.errors[`${field}.${id}`];
    if (error) return error;
    if (!incomplete.value.has(id)) return '';

    const missing = field === 'checks' ? !hasCheck(id) : !hasDate(id);
    return missing ? NEED_BOTH : '';
}

const isBad = (id) => errorFor(id, 'checks') !== '' || errorFor(id, 'dates') !== '';

const reduceMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
// same breakpoint as the CSS: the card sits below the popup
const isNarrow = () => window.matchMedia('(max-width: 1150px)').matches;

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
   A row moves to the card when you LEAVE THE ROW (click away, Tab or Enter) with both the check
   number and the check date filled, never while you type. Going from one input of a row to the
   other is not leaving it. A row left with only one of the two stays on the left and says so.
   A card entry that loses one of its values goes back to the left when you leave it.
   If the mouse button is still down while the focus changes (you are clicking into another
   input), the move waits until the button is released, so the click lands on the row you
   aimed at. */
const pendingIn = new Map(); // voucher id -> the table row that was left (main list)
const pendingOut = new Map(); // voucher id -> the card entry that was left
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

    // a row that still holds the focus (other input, or the whole window lost focus) is not "left"
    const left = (map) => [...map].filter(([, el]) => !el.contains(active)).map(([id]) => id);
    const fromMain = left(pendingIn);
    const fromCard = left(pendingOut);

    pendingIn.clear();
    pendingOut.clear();

    const moveIn = fromMain.filter((id) => isComplete(id) && !enteredSet.value.has(id));
    const moveOut = fromCard.filter((id) => !isComplete(id) && enteredSet.value.has(id));
    const half = [...fromMain, ...moveOut].filter((id) => isHalf(id));

    if (!moveIn.length && !moveOut.length && !half.length) return;

    await keepStable(() => {
        const next = entered.value.filter((id) => !moveOut.includes(id));
        for (const id of moveIn) if (!next.includes(id)) next.push(id);
        entered.value = next;
        for (const id of half) incomplete.value.add(id);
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
    if (!hasAny(id)) {
        incomplete.value.delete(id);
        return;
    }
    pendingIn.set(id, e.target.closest('tr'));
    schedule();
}

function onCardBlur(id, e) {
    if (isComplete(id)) return;
    pendingOut.set(id, e.target.closest('.entry'));
    schedule();
}

// Enter in a main list input: go to the next input (check number -> check date -> next row)
function onEnterMain(e) {
    const inputs = [...(scroller.value?.querySelectorAll('tbody input') ?? [])];
    const next = inputs[inputs.indexOf(e.target) + 1];

    if (next) next.focus();
    else e.target.blur();
}

// Enter in a card input: just leave it
const onEnterCard = (e) => e.target.blur();

// The "x": clear both values and take the entry out of the card (the row returns to the main list)
function clearEntry(id) {
    pendingIn.delete(id);
    pendingOut.delete(id);

    keepStable(() => {
        form.checks[id] = '';
        form.dates[id] = '';
        form.clearErrors(`checks.${id}`, `dates.${id}`);
        incomplete.value.delete(id);
        entered.value = entered.value.filter((x) => x !== id);
        if (flashId.value === id) flashId.value = null;
        notice.value = '';
    });
}

function resetEntered() {
    pendingIn.clear();
    pendingOut.clear();
    incomplete.value.clear();
    entered.value = [];
    flashId.value = null;
    clearTimeout(flashTimer);
}

/* ----- Typing (main list and card use the same rules) ----- */
// Rows never move while typing, so the input keeps its focus.
function edited(id, field) {
    form.clearErrors(`${field}.${id}`);
    if (!hasAny(id)) form.clearErrors(`checks.${id}`, `dates.${id}`);
    incomplete.value.delete(id);
    notice.value = '';
}

// Check number: digits only. When something else was typed it is removed, and the cursor is
// put back where it was.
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
    edited(id, 'checks');
}

// Check date: the browser gives 'Y-m-d', or '' while the date is not complete
function onDateInput(id, e) {
    form.dates[id] = e.target.value;
    edited(id, 'dates');
}

// Every row of the selected option, also the ones the search is hiding
const completeCount = computed(() => allRows.value.filter((r) => isComplete(r.id)).length);
const halfCount = computed(() => allRows.value.filter((r) => isHalf(r.id)).length);

// The Document Type / Fund Name field stays locked while any value is typed
const locked = computed(() => allRows.value.some((r) => hasAny(r.id)));

// number of ROWS with an error (one row can have two)
const rowErrorCount = computed(
    () =>
        new Set(
            Object.keys(form.errors)
                .filter((k) => k.startsWith('checks.') || k.startsWith('dates.'))
                .map((k) => k.split('.')[1]),
        ).size,
);

const banner = computed(() => {
    if (notice.value) return notice.value;
    if (form.errors.checks || form.errors.dates) return form.errors.checks || form.errors.dates;
    if (rowErrorCount.value) {
        return `Nothing was saved. Fix the ${rowErrorCount.value} row${rowErrorCount.value === 1 ? '' : 's'} marked below.`;
    }
    return '';
});

// After a refused save: show every row again and scroll to the first bad one
async function showFirstBad() {
    clearSearch();
    await nextTick();
    scrollToRow(scroller.value, 'tr.bad');
    scrollToRow(cardScroller.value, '.entry.bad');
}

/* ----- Save: every typed row of the selected option, in one request ----- */
function submit() {
    const checks = {};
    const dates = {};
    const half = [];

    for (const r of allRows.value) {
        if (!hasAny(r.id)) continue;

        if (!isComplete(r.id)) {
            half.push(r.id);
            continue;
        }

        checks[r.id] = String(form.checks[r.id]).trim();
        dates[r.id] = form.dates[r.id];
    }

    // one incomplete row stops the whole save, like any other row error
    if (half.length) {
        notice.value = '';
        for (const id of half) {
            form.setError(`${hasCheck(id) ? 'dates' : 'checks'}.${id}`, NEED_BOTH);
        }
        showFirstBad();
        return;
    }

    if (Object.keys(checks).length === 0) {
        notice.value = 'Type at least one check number and check date.';
        return;
    }

    notice.value = '';

    form.transform(() => ({ checks, dates })).post(route('vouchers.check_numbers'), {
        preserveScroll: true,
        preserveState: true,
        // reload the tables, and keep the dialog list when the save is refused
        only: ['groups', 'checkables'],
        onSuccess: () => close(),
        onError: showFirstBad,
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
        max-width="1240"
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
                        <h3 id="check-title">Add check numbers</h3>
                        <p>
                            Processing and To Be Advise vouchers that have no check number yet. Fill in
                            both the check number and the check date.
                        </p>
                    </div>

                    <div v-if="banner" class="banner" role="alert">{{ banner }}</div>

                    <div class="fld">
                        <label for="check-group">Document Type / Fund Name</label>
                        <v-select
                            id="check-group"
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
                            Locked while check numbers or dates are typed. Save them, or remove them.
                        </small>
                    </div>

                    <div class="fld">
                        <label for="check-dv">DV No.</label>
                        <div class="search-row">
                            <v-text-field
                                id="check-dv"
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
                            No Processing or To Be Advise voucher is waiting for a check number.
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
                                        <th class="c-check">Check No.</th>
                                        <th class="c-date">Check Date</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="r in view"
                                        :key="r.id"
                                        :class="{ focus: isMatch(r), bad: isBad(r.id) }"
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
                                                :aria-invalid="errorFor(r.id, 'checks') ? 'true' : undefined"
                                                @input="onCheckInput(r.id, $event)"
                                                @blur="onMainBlur(r.id, $event)"
                                                @keydown.enter.prevent="onEnterMain"
                                            />
                                            <small v-if="errorFor(r.id, 'checks')" class="row-error">
                                                {{ errorFor(r.id, 'checks') }}
                                            </small>
                                        </td>
                                        <td class="c-date">
                                            <input
                                                type="date"
                                                min="2000-01-01"
                                                max="2037-12-31"
                                                :value="form.dates[r.id] ?? ''"
                                                :aria-label="`Check date for ${r.dv_number}`"
                                                :aria-invalid="errorFor(r.id, 'dates') ? 'true' : undefined"
                                                @input="onDateInput(r.id, $event)"
                                                @blur="onMainBlur(r.id, $event)"
                                                @keydown.enter.prevent="onEnterMain"
                                            />
                                            <small v-if="errorFor(r.id, 'dates')" class="row-error">
                                                {{ errorFor(r.id, 'dates') }}
                                            </small>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="popup-actions">
                        <span class="count">
                            {{ completeCount }} to save<template v-if="halfCount">, {{ halfCount }} incomplete</template>
                        </span>
                        <v-btn
                            class="btn-cancel text-none"
                            type="button"
                            color="primary"
                            variant="outlined"
                            rounded="lg"
                            :disabled="form.processing || !current"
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
                            {{ form.processing ? 'Saving…' : 'Save Check Numbers' }}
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
                <p class="side-note">Check numbers and dates you typed. Edit them here, or press x to remove one.</p>

                <div ref="cardScroller" class="entries">
                    <div class="entries-head">
                        <span>DV No.</span>
                        <span>Check No. and Date</span>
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
                            :class="{ flash: flashId === r.id, bad: isBad(r.id) }"
                            :data-entry="r.id"
                        >
                            <span class="e-dv">{{ r.dv_number }}</span>

                            <div class="e-fields">
                                <input
                                    type="text"
                                    inputmode="numeric"
                                    maxlength="20"
                                    placeholder="ex. 7569"
                                    :value="form.checks[r.id] ?? ''"
                                    :aria-label="`Check number for ${r.dv_number}`"
                                    :aria-invalid="errorFor(r.id, 'checks') ? 'true' : undefined"
                                    @input="onCheckInput(r.id, $event)"
                                    @blur="onCardBlur(r.id, $event)"
                                    @keydown.enter.prevent="onEnterCard"
                                />
                                <input
                                    type="date"
                                    min="2000-01-01"
                                    max="2037-12-31"
                                    :value="form.dates[r.id] ?? ''"
                                    :aria-label="`Check date for ${r.dv_number}`"
                                    :aria-invalid="errorFor(r.id, 'dates') ? 'true' : undefined"
                                    @input="onDateInput(r.id, $event)"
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
                                :aria-label="`Remove the check number and date for ${r.dv_number}`"
                                @click="clearEntry(r.id)"
                            />

                            <small v-if="errorFor(r.id, 'checks')" class="row-error">
                                {{ errorFor(r.id, 'checks') }}
                            </small>
                            <small v-if="errorFor(r.id, 'dates')" class="row-error">
                                {{ errorFor(r.id, 'dates') }}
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
    flex: 0 0 390px;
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

.c-check {
    width: 140px;
}

.c-date {
    width: 170px;
}

/* ----- Plain per-row and card inputs (kept native on purpose, styled to match the fields) ----- */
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

td input:hover,
.entry input:hover {
    border-color: #aeb8cf;
}

/* focus: a single navy border, no ring, no glow */
td input:focus,
.entry input:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: none;
}

td input::placeholder,
.entry input::placeholder {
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
    grid-template-columns: minmax(0, 1fr) 148px 26px;
    align-items: center;
    column-gap: 8px;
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

/* check number above, check date below */
.e-fields {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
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

.entry input {
    width: 100%;
    padding: 6px 8px;
    border: 1px solid #cfd6e4;
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
    font-variant-numeric: tabular-nums;
}

.entry input[aria-invalid='true'] {
    border-color: var(--danger);
}

.entry .row-error {
    grid-column: 1 / -1;
    margin-top: 0;
    text-align: right;
}

/* ----- Narrow screens: Entered values goes below the popup ----- */
@media (max-width: 1150px) {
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

    .c-check {
        width: 110px;
    }

    .c-date {
        width: 150px;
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
