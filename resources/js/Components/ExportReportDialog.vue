<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import Swal from 'sweetalert2';

// Opened from EmployeeHomePage.vue with open(), from the Excel button of the Released and Cancelled tab.
//   docTypes: { name, count, min_check, max_check, min_date, max_date }[]
//                       every document type with its number of exportable (Released or Cancelled) vouchers
//                       and the first / last check number and check date of those vouchers. They give the
//                       placeholders and hints, and they are also the limits: From / To cannot be below the
//                       first or above the last value of the selected type (no limit when the type has none).
//                       (from PageController), shown like "GENERAL (90)". No fund names here:
//                       the fund name is free text typed by the user, never a list.
//
// Range: pick "Date Check" (From/To dates, filters date_check) or "Check Number"
// (digits only, compared as numbers, both ends included). Released vouchers and cancelled vouchers
// (any status) of the selected document type are exported; anything else inside the range is skipped.
//
// Export button  -> GET reports.checks_issued.check (validates + counts, writes nothing)
//                -> when it passes, a normal browser download of reports.checks_issued.download
// The download route writes the log entry, so a failed or empty export is never logged.

const props = defineProps({
    docTypes: { type: Array, default: () => [] },
});

const show = ref(false); // v-model of the <v-dialog>
const isOpen = ref(false); // true from open() until the dialog has finished closing
const alerting = ref(false); // true while the "no records" message is on screen
const fundInput = ref(null);

const form = useForm({
    fund_name: '',
    document_type: '',
    range_by: '', // '' (nothing picked yet) | 'date' | 'check'
    from: '',
    to: '',
    check_from: '',
    check_to: '',
});

// Guides only: the first and last check number / check date of the selected document type.
// They are never put in an input, and they play no part in validation or in the export.
const selectedType = computed(() => props.docTypes.find((d) => d.name === form.document_type) ?? null);

const checkFromHint = computed(() => selectedType.value?.min_check ?? null);
const checkToHint = computed(() => selectedType.value?.max_check ?? null);

// 'Y-m-d' -> 'd/m/Y' (text only, no Date object, so no timezone shift)
function dmy(iso) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso ?? '');
    return m ? `${m[3]}/${m[2]}/${m[1]}` : null;
}

const fromDateHint = computed(() => dmy(selectedType.value?.min_date));
const toDateHint = computed(() => dmy(selectedType.value?.max_date));

// Limits of the selected document type (null = no limit)
const minDate = computed(() => selectedType.value?.min_date ?? null);
const maxDate = computed(() => selectedType.value?.max_date ?? null);

function outsideDates(value) {
    return (minDate.value && value < minDate.value) || (maxDate.value && value > maxDate.value);
}

function outsideChecks(value) {
    const min = selectedType.value?.min_check ?? null;
    const max = selectedType.value?.max_check ?? null;

    return (min !== null && BigInt(value) < BigInt(min)) || (max !== null && BigInt(value) > BigInt(max));
}

// the allowed range changed: forget the typed values and their errors
function onTypeChange() {
    form.from = '';
    form.to = '';
    form.check_from = '';
    form.check_to = '';
    form.clearErrors('document_type', 'from', 'to', 'check_from', 'check_to');
}

// digits only, as the user types or pastes
function digitsOnly(field) {
    form[field] = form[field].replace(/\D/g, '');
    form.clearErrors('check_from', 'check_to');
}

function pickRange() {
    form.clearErrors('range_by', 'from', 'to', 'check_from', 'check_to');
}

/* ----- Submit ----- */
function submit() {
    if (form.processing) return;

    form.clearErrors();

    // Only the spaces around the fund name are removed; its letters stay exactly as typed
    form.fund_name = form.fund_name.trim();

    const errors = {};
    if (form.fund_name === '') errors.fund_name = 'Please input a fund name.';
    if (form.document_type === '') errors.document_type = 'Please select a document type.';

    if (form.range_by === '') {
        errors.range_by = 'Please choose Date Check or Check Number.';
    } else if (form.range_by === 'date') {
        if (form.from === '') errors.from = 'Please select a From date.';
        if (form.to === '') errors.to = 'Please select a To date.';

        const dateMsg = `Date must be between ${dmy(minDate.value)} and ${dmy(maxDate.value)}.`;
        if (form.from !== '' && outsideDates(form.from)) errors.from = dateMsg;
        if (form.to !== '' && outsideDates(form.to)) errors.to = dateMsg;

        if (!errors.to && form.from !== '' && form.to !== '' && form.from > form.to) {
            errors.to = 'The From date cannot be after the To date.';
        }
    } else {
        if (form.check_from === '') errors.check_from = 'Please input the Check number from.';
        if (form.check_to === '') errors.check_to = 'Please input the Check number to.';

        const checkMsg = `Check number must be between ${selectedType.value?.min_check} and ${selectedType.value?.max_check}.`;
        if (form.check_from !== '' && outsideChecks(form.check_from)) errors.check_from = checkMsg;
        if (form.check_to !== '' && outsideChecks(form.check_to)) errors.check_to = checkMsg;

        if (!errors.check_to && form.check_from !== '' && form.check_to !== ''
            && BigInt(form.check_from) > BigInt(form.check_to)) {
            errors.check_to = 'Check number from cannot be bigger than Check number to.';
        }
    }

    if (Object.keys(errors).length > 0) {
        form.setError(errors);
        return;
    }

    form.get(route('reports.checks_issued.check'), {
        preserveScroll: true,
        preserveState: true,
        only: ['docTypes'],
        onSuccess: startDownload,
        onError: (e) => {
            // the dialog stays open so the filters can be changed
            if (e.range) showNoRecords(e.range);
        },
    });
}

// A normal browser download of a GET route (no axios)
function startDownload() {
    // only the inputs of the picked option are sent
    const params = {
        fund_name: form.fund_name,
        document_type: form.document_type,
        range_by: form.range_by,
        ...(form.range_by === 'date'
            ? { from: form.from, to: form.to }
            : { check_from: form.check_from, check_to: form.check_to }),
    };

    window.location.href = route('reports.checks_issued.download', params);

    close();
}

function showNoRecords(text) {
    alerting.value = true;

    Swal.fire({
        title: 'No records found',
        text,
        icon: 'info',
        iconColor: '#d4a53a',
        confirmButtonText: 'OK',
        confirmButtonColor: '#14274e',
        backdrop: 'rgba(13, 27, 56, 0.3)',
        customClass: { popup: 'swal-rounded' },
        // the Vuetify dialog sits above SweetAlert2's default layer
        didOpen: (popup) => {
            if (popup.parentElement) popup.parentElement.style.zIndex = '3000';
        },
    }).then(() => {
        alerting.value = false;
    });
}

/* ----- Open / close the <v-dialog> (v-model="show") ----- */
function open() {
    form.reset();
    form.clearErrors();
    form.document_type = props.docTypes[0]?.name ?? ''; // the first document type is selected by default

    isOpen.value = true;
    show.value = true;

    // fresh counts: vouchers may have been released or cancelled since the page was loaded
    router.reload({ only: ['docTypes'], preserveScroll: true, preserveState: true });
}

function close() {
    show.value = false;
}

// the content exists now: focus the first field (Fund name)
function onEntered() {
    fundInput.value?.focus();
}

// runs after the dialog has finished closing
function onClosed() {
    isOpen.value = false;
    form.reset();
    form.clearErrors();
}

// the page pauses its auto-refresh while this is true
defineExpose({ open, isOpen });
</script>

<template>
    <v-dialog
        v-model="show"
        persistent
        max-width="480"
        scrim="#0d1b38"
        opacity="0.55"
        :retain-focus="!alerting"
        @after-enter="onEntered"
        @after-leave="onClosed"
    >
        <v-card class="popup-card" rounded="xl">
            <form @submit.prevent="submit" autocomplete="off" novalidate>
                <div class="popup-head">
                    <h3 id="export-title">
                        <v-icon icon="mdi-file-excel" size="22" class="title-icon" />
                        Export to Excel
                    </h3>
                    <p>Report of Checks Issued. Released and Cancelled vouchers are exported.</p>
                </div>

                <div class="fld">
                    <label for="export-fund">Fund name</label>
                    <input
                        id="export-fund"
                        ref="fundInput"
                        type="text"
                        maxlength="255"
                        placeholder="ex. GENERAL"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        v-model="form.fund_name"
                        :aria-invalid="form.errors.fund_name ? 'true' : undefined"
                        @input="form.clearErrors('fund_name')"
                    />
                    <small v-if="form.errors.fund_name" class="field-error">
                        {{ form.errors.fund_name }}
                    </small>
                </div>

                <div class="fld">
                    <label for="export-doc">Document type</label>
                    <select
                        id="export-doc"
                        v-model="form.document_type"
                        :disabled="docTypes.length === 0"
                        :aria-invalid="form.errors.document_type ? 'true' : undefined"
                        @change="onTypeChange"
                    >
                        <option v-if="docTypes.length === 0" value="" disabled>No document types yet</option>
                        <option v-for="d in docTypes" :key="d.name" :value="d.name">{{ d.name }} ({{ d.count }})</option>
                    </select>
                    <small v-if="form.errors.document_type" class="field-error">
                        {{ form.errors.document_type }}
                    </small>
                </div>

                <div class="fld">
                    <span class="group-label" id="export-range-label">Filter range by</span>
                    <div class="radios" role="radiogroup" aria-labelledby="export-range-label">
                        <label class="radio">
                            <input type="radio" name="range_by" value="date" v-model="form.range_by" @change="pickRange" />
                            <span>Date Check</span>
                        </label>
                        <label class="radio">
                            <input type="radio" name="range_by" value="check" v-model="form.range_by" @change="pickRange" />
                            <span>Check Number</span>
                        </label>
                    </div>
                    <small v-if="form.errors.range_by" class="field-error">{{ form.errors.range_by }}</small>
                </div>

                <div v-if="form.range_by === 'date'" class="dates">
                    <div class="fld">
                        <label for="export-from">From date</label>
                        <input
                            id="export-from"
                            type="date"
                            :min="minDate ?? undefined"
                            :max="maxDate ?? undefined"
                            v-model="form.from"
                            :aria-invalid="form.errors.from ? 'true' : undefined"
                            @input="form.clearErrors('from', 'to')"
                        />
                        <small class="hint">Start: {{ fromDateHint ?? 'ex. 12/11/2026' }}</small>
                        <small v-if="form.errors.from" class="field-error">{{ form.errors.from }}</small>
                    </div>

                    <div class="fld">
                        <label for="export-to">To date</label>
                        <input
                            id="export-to"
                            type="date"
                            :min="minDate ?? undefined"
                            :max="maxDate ?? undefined"
                            v-model="form.to"
                            :aria-invalid="form.errors.to ? 'true' : undefined"
                            @input="form.clearErrors('from', 'to')"
                        />
                        <small class="hint">End: {{ toDateHint ?? 'ex. 12/12/2026' }}</small>
                        <small v-if="form.errors.to" class="field-error">{{ form.errors.to }}</small>
                    </div>
                </div>

                <div v-else-if="form.range_by === 'check'" class="dates">
                    <div class="fld">
                        <label for="export-check-from">Check number from</label>
                        <input
                            id="export-check-from"
                            type="text"
                            inputmode="numeric"
                            maxlength="18"
                            autocomplete="off"
                            v-model="form.check_from"
                            :aria-invalid="form.errors.check_from ? 'true' : undefined"
                            @input="digitsOnly('check_from')"
                        />
                        <small class="hint">Start: {{ checkFromHint ?? '000001' }}</small>
                        <small v-if="form.errors.check_from" class="field-error">{{ form.errors.check_from }}</small>
                    </div>

                    <div class="fld">
                        <label for="export-check-to">Check number to</label>
                        <input
                            id="export-check-to"
                            type="text"
                            inputmode="numeric"
                            maxlength="18"
                            autocomplete="off"
                            v-model="form.check_to"
                            :aria-invalid="form.errors.check_to ? 'true' : undefined"
                            @input="digitsOnly('check_to')"
                        />
                        <small class="hint">End: {{ checkToHint ?? '100000' }}</small>
                        <small v-if="form.errors.check_to" class="field-error">{{ form.errors.check_to }}</small>
                    </div>
                </div>

                <div class="popup-actions">
                    <button type="button" class="btn btn-light" @click="close">Cancel</button>
                    <button type="submit" class="btn" :disabled="form.processing">
                        {{ form.processing ? 'Checking…' : 'Export' }}
                    </button>
                </div>
            </form>
        </v-card>
    </v-dialog>
</template>

<style scoped>
/* v-dialog moves its content outside .page, so the colors are defined here on the card
   (same variables and values as ReleaseDialog.vue / AmountDialog.vue / CheckNumberDialog.vue). */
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
    color: #23805a;
}

.popup-head p {
    margin: 2px 0 0;
    color: var(--muted);
    font-size: 13px;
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

.fld input[type='text'] {
    background-image: none;
    text-decoration: none;
}

.fld select:focus,
.fld input:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: 0 0 0 3px rgba(20, 39, 78, 0.18); /* navy glow; gold stays on the dialog's top border only */
}

.fld select:disabled {
    background: #f3f5fa;
}

.fld select {
    appearance: auto;
    -webkit-appearance: auto;
}

.fld select[aria-invalid='true'],
.fld input[aria-invalid='true'] {
    border-color: var(--danger);
}

.group-label {
    display: block;
    margin-bottom: 6px;
    font-size: 13px;
    font-weight: 600;
}

.radios {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 20px;
}

.fld .radio {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    margin: 0;
    font-weight: 500;
    cursor: pointer;
}

.fld .radio input[type='radio'] {
    flex: none;
    width: 16px;
    height: 16px;
    margin: 0;
    padding: 0;
    appearance: none;
    -webkit-appearance: none;
    border: 1.5px solid #9aa3b8; /* unselected: plain gray circle */
    border-radius: 50%;
    background: #fff;
    background-image: none;
    color: var(--navy);
    box-shadow: none;
    outline: none;
}

/* selected: navy circle with a small white dot, no ring */
.fld .radio input[type='radio']:checked {
    border-color: var(--navy);
    background-color: var(--navy);
    background-image: radial-gradient(circle, #fff 0 30%, transparent 34%);
}

/* the shared input focus glow (.fld input:focus) must not reach the radios */
.fld .radio input[type='radio']:focus {
    border-color: #9aa3b8;
    box-shadow: none;
    outline: none;
}

.fld .radio input[type='radio']:checked:focus {
    border-color: var(--navy);
}

/* keyboard focus (Tab): a navy outline */
.fld .radio input[type='radio']:focus-visible {
    outline: 2px solid var(--navy);
    outline-offset: 2px;
}

.dates {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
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
}

/* ----- Footer ----- */
.popup-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 18px;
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
    outline: 3px solid var(--navy);
    outline-offset: 2px;
}

@media (max-width: 640px) {
    .popup-card {
        padding: 18px;
    }

    .dates {
        grid-template-columns: 1fr;
        gap: 0;
    }
}

@media (prefers-reduced-motion: reduce) {
    .btn {
        transition: none;
    }
}
</style>
