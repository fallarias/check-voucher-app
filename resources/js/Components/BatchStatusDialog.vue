<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Swal from 'sweetalert2';

// Opened from EmployeeHomePage.vue with open(tabKey), tabKey = 'waiting' | 'received' | 'to be advise'.
//   groups: the lazy `batchGroups` prop ({ waiting: [], received: [], 'to be advise': [], release: [] }).
//           Only the rows of the opened tab are used (the whole tab, not only the table page);
//           cancelled rows are ignored.
// Emits `moved` with the status key the vouchers moved to, so the page can show page 1 of that tab.
// Saves with VoucherController@updateStatusBatch (route vouchers.status_batch).
//
// Last numbers are SHOWN with the leading zeros of the DV number (0054) but are always
// COMPARED and SENT as integers (54), so 54 and 0054 are the same voucher.

const props = defineProps({
    groups: { type: Object, default: () => ({}) },
});

const emit = defineEmits(['moved']);

// Per tab: what the batch does (same status change as the single-voucher button of that tab)
const STEPS = {
    waiting: { title: 'Receive batch', icon: 'mdi-inbox-arrow-down', verb: 'received', confirm: 'Receive Voucher', to: 'received' },
    received: { title: 'Advise batch', icon: 'mdi-send', verb: 'advised', confirm: 'Advise Voucher', to: 'to be advise' },
    'to be advise': { title: 'Release batch', icon: 'mdi-check-circle', verb: 'released', confirm: 'Release Voucher', to: 'release' },
};

// Width used for the example texts while no DV group is picked
const DEFAULT_WIDTH = 4;

const show = ref(false); // v-model of the <v-dialog>
const isOpen = ref(false); // true from open() until the dialog has finished closing
const tab = ref('waiting');
const groupSelect = ref(null);

const group = ref(null); // the chosen DV prefix
const fromText = ref('');
const toText = ref('');
const skipText = ref(''); // only the numbers typed by the user
const skipDraft = ref(null); // what is in the Skip box while it has focus, else null

// only used for `processing` and the server errors; the payload is built in submit()
const form = useForm({ status: '', prefix: '', from: '', to: '', skip: [] });

const step = computed(() => STEPS[tab.value] ?? STEPS.waiting);
const isAdvise = computed(() => tab.value === 'received');
const plural = (n) => `${n} voucher${n === 1 ? '' : 's'}`;
const collator = new Intl.Collator(undefined, { numeric: true });

/* ----- DV numbers -----
   "150-2025-12-1-1" -> prefix "150-2025-12-1", last number 1. The last number is compared as an
   integer, so 0058 equals 58. `text` keeps it exactly as written ("0058") for display.
   A DV number without "-digits" at the end has no group. */
function parseDv(dv) {
    const m = /^(.*)-(\d+)$/.exec(String(dv ?? '').trim());
    if (!m) return null;

    const num = Number(m[2]);
    return Number.isSafeInteger(num) ? { prefix: m[1], num, text: m[2] } : null;
}

const parsed = computed(() =>
    (props.groups[tab.value] ?? [])
        .filter((r) => !r.is_cancelled)
        .map((row) => ({ row, ...parseDv(row.dv_number) }))
        .filter((p) => p.prefix !== undefined),
);

const prefixes = computed(() =>
    [...new Set(parsed.value.map((p) => p.prefix))].sort((a, b) => collator.compare(a, b)),
);

// vouchers of the chosen group, and the last numbers that exist in it
const inGroup = computed(() => parsed.value.filter((p) => p.prefix === group.value));
const numbers = computed(() => new Set(inGroup.value.map((p) => p.num)));

/* ----- Leading zeros (display only) ----- */
// last number -> the way it is written in its DV number
const texts = computed(() => new Map(inGroup.value.map((p) => [p.num, p.text])));

// The most common width of the group, for numbers that are not on the list
const width = computed(() => {
    const tally = new Map();
    for (const p of inGroup.value) tally.set(p.text.length, (tally.get(p.text.length) ?? 0) + 1);

    return [...tally].sort((a, b) => b[1] - a[1])[0]?.[0] ?? DEFAULT_WIDTH;
});

const pad = (num) => texts.value.get(num) ?? String(num).padStart(width.value, '0');

// Smallest / biggest last number of the chosen group (compared as integers, so 101 > 12).
// null until a group is picked. Used for the "Start: X" / "End: Y" texts and the placeholders.
const minNumber = computed(() => (numbers.value.size ? Math.min(...numbers.value) : null));
const maxNumber = computed(() => (numbers.value.size ? Math.max(...numbers.value) : null));

const fromHint = computed(() => (minNumber.value !== null ? `Start: ${pad(minNumber.value)}` : 'Starting number'));
const toHint = computed(() => (maxNumber.value !== null ? `End: ${pad(maxNumber.value)}` : 'Ending number'));
const fromPlaceholder = computed(() => (minNumber.value !== null ? pad(minNumber.value) : `ex. ${pad(12)}`));
const toPlaceholder = computed(() => (maxNumber.value !== null ? pad(maxNumber.value) : `ex. ${pad(50)}`));
const skipPlaceholder = computed(() => `ex. ${[1, 2, 6, 8, 12, 15].map(pad).join(',')}`);

/* ----- Typed values ----- */
const fromNum = computed(() => (fromText.value === '' ? null : Number(fromText.value)));
const toNum = computed(() => (toText.value === '' ? null : Number(toText.value)));

const fromError = computed(() =>
    fromNum.value !== null && !numbers.value.has(fromNum.value)
        ? `Not on the list: ${pad(fromNum.value)}`
        : '',
);

// To only has to be inside the range: From <= To <= the last number of the group.
// It does NOT have to be a voucher that exists (numbers in the middle can be missing).
const toError = computed(() => {
    if (toNum.value === null) return '';
    if (maxNumber.value !== null && toNum.value > maxNumber.value) {
        return `Should not be greater than ${pad(maxNumber.value)}`;
    }
    if (fromNum.value !== null && fromNum.value > toNum.value) return 'Must be the same as or higher than From.';
    return '';
});

// the range is known once both ends are typed and From <= To
const rangeKnown = computed(
    () => fromNum.value !== null && toNum.value !== null && fromNum.value <= toNum.value,
);

// group, From and To are all filled and correct
const rangeReady = computed(
    () => group.value !== null && rangeKnown.value && !fromError.value && !toError.value,
);

const hasCheck = (row) => String(row?.check_number ?? '').trim() !== '';
const hasDate = (row) => String(row?.date_check ?? '').trim() !== '';

/* ----- Automatic skips (Advise only) -----
   Last numbers in the range with a voucher that is missing its check number or check date.
   They are worked out again whenever the group, From, To or the data changes. */
const autoSkips = computed(() => {
    if (!isAdvise.value || !rangeReady.value) return [];

    const found = inGroup.value
        .filter((p) => p.num >= fromNum.value && p.num <= toNum.value)
        .filter((p) => !hasCheck(p.row) || !hasDate(p.row))
        .map((p) => p.num);

    return [...new Set(found)].sort((a, b) => a - b);
});

// "1, 2,6" -> [{ num: 1 }, ...] (each number once)
function parseSkips(value) {
    const seen = new Set();
    const out = [];

    for (const part of value.split(',')) {
        const text = part.trim();
        if (text === '') continue;

        const num = Number(text);
        if (!Number.isSafeInteger(num) || seen.has(num)) continue;

        seen.add(num);
        out.push({ num });
    }

    return out;
}

const manualSkips = computed(() => parseSkips(skipText.value));

// typed + automatic, each number once
const skipTokens = computed(() => {
    const typed = new Set(manualSkips.value.map((t) => t.num));
    const added = autoSkips.value.filter((n) => !typed.has(n)).map((n) => ({ num: n }));

    return [...manualSkips.value, ...added];
});

// what the Skip box shows: as typed while it has focus, with leading zeros otherwise
const skipShown = computed(() => {
    if (skipDraft.value !== null) return skipDraft.value;

    const tokens = autoSkips.value.length
        ? [...skipTokens.value].sort((a, b) => a.num - b.num)
        : manualSkips.value;

    return tokens.map((t) => pad(t.num)).join(',');
});

// not in the group's list, or outside From-To
const badSkips = computed(() =>
    skipTokens.value.filter(
        (t) =>
            !numbers.value.has(t.num) ||
            (rangeKnown.value && (t.num < fromNum.value || t.num > toNum.value)),
    ),
);

const skipError = computed(() =>
    badSkips.value.length ? `Not on the list: ${badSkips.value.map((t) => pad(t.num)).join(', ')}` : '',
);

const skipSet = computed(() => new Set(skipTokens.value.map((t) => t.num)));

/* ----- What will happen ----- */
const ready = computed(() => rangeReady.value && !skipError.value);

// Both ends included: every voucher that exists from From up to To
const inRange = computed(() =>
    ready.value ? inGroup.value.filter((p) => p.num >= fromNum.value && p.num <= toNum.value) : [],
);
const toProcess = computed(() => inRange.value.filter((p) => !skipSet.value.has(p.num)));
const skippedCount = computed(() => inRange.value.length - toProcess.value.length);

// A voucher can only be released when it already has a check number
const missingCheck = computed(() =>
    tab.value === 'to be advise' ? toProcess.value.filter((p) => !hasCheck(p.row)) : [],
);

const checkMessage = computed(() => {
    if (!missingCheck.value.length) return '';

    const list = missingCheck.value.slice(0, 5).map((p) => p.row.dv_number);
    const more = missingCheck.value.length - list.length;

    return `No check number on ${list.join(', ')}${more > 0 ? ` and ${more} more` : ''}. Add a check number first, or skip them.`;
});

const summary = computed(() => {
    // the red warning already gives the numbers when vouchers are missing data
    if (!ready.value || autoSkips.value.length) return '';
    if (toProcess.value.length === 0) return 'No vouchers to process.';

    return `${plural(toProcess.value.length)} will be ${step.value.verb}${
        skippedCount.value ? `, ${skippedCount.value} skipped` : ''
    }`;
});

const canSubmit = computed(
    () => ready.value && toProcess.value.length > 0 && missingCheck.value.length === 0 && !form.processing,
);

// A refused save (someone else moved a voucher) is shown on top of the dialog.
// The from / to / skip messages of the server only contain last numbers, so they get the zeros here.
const banner = computed(() => {
    const [key, message] = Object.entries(form.errors)[0] ?? [];
    if (!message) return '';

    return ['from', 'to', 'skip'].includes(key)
        ? message.replace(/\d+/g, (n) => pad(Number(n)))
        : message;
});

/* ----- Typing ----- */
// Keeps only the allowed characters and puts the cursor back where it was
function clean(input, pattern, maxLength) {
    const kept = input.value.replace(pattern, '').slice(0, maxLength);

    if (input.value !== kept) {
        const before = input.value.slice(0, input.selectionStart ?? input.value.length).replace(pattern, '').length;
        const pos = Math.min(before, kept.length);

        input.value = kept;
        try {
            input.setSelectionRange(pos, pos);
        } catch {
            /* not supported: the cursor stays where the browser puts it */
        }
    }

    return kept;
}

function onNumberInput(which, e) {
    const digits = clean(e.target, /\D/g, 12);

    if (which === 'from') fromText.value = digits;
    else toText.value = digits;

    form.clearErrors();
}

// Leaving From / To adds the leading zeros: 3 -> 0003
function onNumberFocus(which, focused) {
    if (focused) return;

    const target = which === 'from' ? fromText : toText;
    if (target.value !== '') target.value = pad(Number(target.value));
}

function onSkipInput(e) {
    const value = clean(e.target, /[^\d,]/g, 20000);
    skipDraft.value = value;

    if (!autoSkips.value.length) {
        skipText.value = value;
    } else {
        // keep only what the user added; a number typed before it became automatic stays typed
        const typed = new Set(manualSkips.value.map((t) => t.num));
        const auto = new Set(autoSkips.value);

        skipText.value = parseSkips(value)
            .filter((t) => !auto.has(t.num) || typed.has(t.num))
            .map((t) => t.num)
            .join(',');
    }

    form.clearErrors();
}

// Leaving the box puts back any automatic number that was deleted
function onSkipFocus(focused) {
    skipDraft.value = focused ? skipShown.value : null;
}

function clearFields() {
    fromText.value = '';
    toText.value = '';
    skipText.value = '';
    skipDraft.value = null;
}

function onGroupChange(value) {
    group.value = value ?? null;
    clearFields();
    form.clearErrors();
}

/* ----- Save ----- */
function submit() {
    if (!canSubmit.value) return;

    form.clearErrors();

    const count = toProcess.value.length;
    const { verb, to } = step.value;
    const payload = {
        status: tab.value,
        prefix: group.value,
        from: fromNum.value,
        to: toNum.value,
        skip: skipTokens.value.map((t) => t.num),
    };

    form
        .transform(() => payload)
        .post(route('vouchers.status_batch'), {
            preserveScroll: true,
            preserveState: true,
            only: ['groups'],
            onSuccess: () => {
                emit('moved', to);
                close();
                Swal.fire({
                    title: 'Done',
                    text: `${plural(count)} ${verb}.`,
                    icon: 'success',
                    iconColor: '#23805a',
                    backdrop: 'rgba(13, 27, 56, 0.3)',
                    timer: 2500,
                    timerProgressBar: true,
                    showConfirmButton: false,
                    customClass: { popup: 'swal-rounded' },
                });
            },
        });
}

/* ----- Open / close the <v-dialog> (v-model="show") ----- */
function reset() {
    group.value = null;
    clearFields();
    form.reset();
    form.clearErrors();
}

function open(tabKey) {
    tab.value = STEPS[tabKey] ? tabKey : 'waiting';
    reset();

    isOpen.value = true;
    show.value = true;
}

function close() {
    show.value = false;
}

function onEntered() {
    groupSelect.value?.focus();
}

// runs after the dialog has finished closing (Cancel or after a successful save)
function onClosed() {
    isOpen.value = false;
    reset();
}

// the page pauses its auto-refresh while isOpen is true
defineExpose({ open, isOpen, saving: computed(() => form.processing) });
</script>

<template>
    <v-dialog
        v-model="show"
        persistent
        max-width="500"
        scrim="#0d1b38"
        opacity="0.55"
        @after-enter="onEntered"
        @after-leave="onClosed"
    >
        <v-card class="popup-card" rounded="xl">
            <form @submit.prevent="submit" autocomplete="off" novalidate>
                <div class="popup-head">
                    <h3 id="batch-title">
                        <v-icon :icon="step.icon" size="30" class="title-icon" />
                        {{ step.title }}
                    </h3>
                    <p>
                        Pick a DV group, type the first and last number, and skip the ones that should stay.
                    </p>
                </div>

                <div v-if="banner" class="banner" role="alert">{{ banner }}</div>

                <v-defaults-provider
                    :defaults="{
                        VTextField: {
                            variant: 'outlined',
                            density: 'compact',
                            rounded: 'lg',
                            color: '#14274e',
                            hideDetails: true,
                        },
                        VSelect: {
                            variant: 'outlined',
                            density: 'compact',
                            rounded: 'lg',
                            color: '#14274e',
                            hideDetails: true,
                        },
                        VBtn: { color: '#14274e', variant: 'flat', rounded: 'lg' },
                    }"
                >
                    <div class="fld">
                        <label for="batch-group">DV Group</label>
                        <v-select
                            id="batch-group"
                            ref="groupSelect"
                            :model-value="group"
                            :items="prefixes"
                            :disabled="prefixes.length === 0"
                            placeholder="Select a DV group"
                            persistent-placeholder
                            aria-label="DV Group"
                            @update:model-value="onGroupChange"
                        />
                        <small v-if="prefixes.length === 0" class="hint">
                            No vouchers with a DV number are in this tab.
                        </small>
                    </div>

                    <div class="two">
                        <div class="fld">
                            <label for="batch-from">From</label>
                            <v-text-field
                                id="batch-from"
                                :model-value="fromText"
                                :disabled="group === null"
                                :error="!!fromError"
                                inputmode="numeric"
                                maxlength="12"
                                :placeholder="fromPlaceholder"
                                aria-label="From"
                                @input="onNumberInput('from', $event)"
                                @update:focused="onNumberFocus('from', $event)"
                            />
                            <small v-if="fromError" class="field-error">{{ fromError }}</small>
                            <small v-else class="hint">{{ fromHint }}</small>
                        </div>

                        <div class="fld">
                            <label for="batch-to">To</label>
                            <v-text-field
                                id="batch-to"
                                :model-value="toText"
                                :disabled="group === null"
                                :error="!!toError"
                                inputmode="numeric"
                                maxlength="12"
                                :placeholder="toPlaceholder"
                                aria-label="To"
                                @input="onNumberInput('to', $event)"
                                @update:focused="onNumberFocus('to', $event)"
                            />
                            <small v-if="toError" class="field-error">{{ toError }}</small>
                            <small v-else class="hint">{{ toHint }}</small>
                        </div>
                    </div>

                    <div class="fld">
                        <label for="batch-skip">Skip vouchers</label>
                        <v-text-field
                            id="batch-skip"
                            :class="{ 'skip-bad': !!skipError }"
                            :model-value="skipShown"
                            :disabled="group === null"
                            :error="!!skipError"
                            inputmode="numeric"
                            :placeholder="skipPlaceholder"
                            aria-label="Skip vouchers"
                            @input="onSkipInput"
                            @update:focused="onSkipFocus"
                        />
                        <small v-if="skipError" class="field-error">{{ skipError }}</small>
                        <small v-else class="hint">Last numbers separated by commas (optional)</small>
                    </div>

                    <p v-if="checkMessage" class="field-error block" role="alert">{{ checkMessage }}</p>
                    <p v-else-if="summary" class="summary" role="status">{{ summary }}</p>

                    <div v-if="isAdvise" class="banner warn" role="alert">
                        Only vouchers with a check number and check date will be forwarded.
                        <template v-if="ready && autoSkips.length">
                            {{ toProcess.length }} will be forwarded and {{ skippedCount }} skipped.
                        </template>
                    </div>

                    <div class="popup-actions">
                        <v-btn class="btn-cancel text-none" type="button" variant="outlined" :disabled="form.processing" @click="close">
                            Cancel
                        </v-btn>
                        <v-btn class="btn-go text-none" type="submit" :disabled="!canSubmit">
                            {{ form.processing ? 'Saving…' : step.confirm }}
                        </v-btn>
                    </div>
                </v-defaults-provider>
            </form>
        </v-card>
    </v-dialog>
</template>

<style scoped>
/* v-dialog moves its content outside .page, so the colors are defined here on the card
   (same variables and values as AmountDialog.vue / CancelVoucherDialog.vue). */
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
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0;
    font-size: 18px;
}

.title-icon {
    color: var(--navy);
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

.banner.warn {
    margin: 10px 0 0;
}

.fld {
    margin-bottom: 14px;
    min-width: 0;
}

.fld label {
    display: block;
    margin-bottom: 6px;
    font-size: 15px;
    font-weight: 700;
}

.two {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0 12px;
}

/* ----- v-select / v-text-field: one navy border on focus, nothing else (same as AmountDialog) ----- */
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

.popup-card :deep(.v-field--variant-outlined.v-field--error) {
    border-color: var(--danger);
}

.popup-card :deep(.v-field input),
.popup-card :deep(.v-field input:focus),
.popup-card :deep(.v-field input:focus-visible) {
    border: 0;
    border-color: transparent;
    outline: none;
    box-shadow: none;
    background: transparent;
    font-variant-numeric: tabular-nums;
}

.popup-card :deep(.v-field__input input::placeholder) {
    color: #9aa3b8;
    opacity: 1;
}

/* disabled: the light gray box with normal-size text, not Vuetify's faded look */
.popup-card :deep(.v-field--disabled) {
    opacity: 1;
    background: #f3f5fa;
    color: var(--muted);
    cursor: not-allowed;
}

/* the whole skip text turns red while a number is not on the list */
.popup-card .skip-bad :deep(input),
.popup-card .skip-bad :deep(input:focus) {
    color: var(--danger);
}

.hint {
    display: block;
    margin-top: 4px;
    color: var(--muted);
    font-size: 12px;
}

.field-error {
    display: block;
    margin-top: 4px;
    color: var(--danger);
    font-size: 12px;
    font-weight: 500;
    overflow-wrap: anywhere;
}

.field-error.block {
    margin: 0 0 8px;
}

.summary {
    margin: 0 0 4px;
    padding: 10px 14px;
    border-radius: 10px;
    background: #eef1f6;
    color: var(--navy);
    font-weight: 600;
}

/* ----- Footer ----- */
.popup-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 18px;
}

.popup-actions .v-btn {
    font-weight: 600;
    letter-spacing: normal;
    white-space: nowrap;
}

.popup-actions .btn-cancel {
    background: #fff;
    color: var(--navy);
    border-color: #cfd6e4;
}

/* keep the faded navy look of the old disabled button (Vuetify would turn it grey) */
.popup-actions .btn-go.v-btn--disabled {
    background: var(--navy);
    color: #fff;
    opacity: 0.5;
}

@media (max-width: 640px) {
    .popup-card {
        padding: 18px;
    }

    .two {
        grid-template-columns: 1fr;
    }
}
</style>
