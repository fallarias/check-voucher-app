<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import Swal from 'sweetalert2';

// Opened from EmployeeHomePage.vue with open(row), from the "Edit" button of the
// Waiting, Processing and To Be Advise tabs.
//   options (lazy prop `editOptions`, loaded every time the dialog opens):
//     offices:    string[]
//     docTypes:   string[]
//     submitters: { id_number, submitted_by, office, email }[]
// Saves with VoucherEditController@update. The server compares old and new values,
// writes the log and answers with `editResult` ('saved' | 'unchanged').
// Check number / check date can be typed only while they are not saved yet.
// `row.date_check` arrives as "m/d/Y" (the table format).
const props = defineProps({
    options: { type: Object, default: () => ({}) },
});

const show = ref(false); // v-model of the <v-dialog>
const isOpen = ref(false); // true from open() until the dialog has finished closing
const alerting = ref(false); // true while a SweetAlert2 popup is on screen
const row = ref(null);
const idInput = ref(null);

const form = useForm({
    id_number: '',
    submitted_by: '',
    office_name: '',
    email: '',
    date_voucher: '',
    dv_number: '',
    document_name: '',
    amount: '',
    payee_name: '',
    payee_email: '',
    particulars: '',
    check_number: '',
    check_date: '',
});

// A refused save (released or cancelled meanwhile) is shown on top of the dialog
const banner = computed(() => form.errors.voucher || '');

// A combobox sends null when it is emptied; the form keeps ''
const text = (v) => v ?? '';

/* ----- Check number and check date -----
   Locked from the SAVED values of the row (not from what is typed), each one on its own. */
const hasSavedCheck = computed(() => String(row.value?.check_number ?? '').trim() !== '');
const hasSavedDate = computed(() => String(row.value?.date_check ?? '') !== '');

const NEED_BOTH = 'Check number and check date are both needed.';

// "12/14/2026" -> "2026-12-14" (text only, so no timezone shift)
function toInputDate(mdy) {
    const m = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(mdy ?? '');
    return m ? `${m[3]}-${m[1]}-${m[2]}` : '';
}

// Digits only, up to 20. It stays text, so leading zeros are kept.
function onCheckInput(e) {
    if (hasSavedCheck.value) return;

    const digits = e.target.value.replace(/\D/g, '').slice(0, 20);
    if (e.target.value !== digits) e.target.value = digits;

    form.check_number = digits;
    form.clearErrors('check_number', 'check_date');
}

/* ----- Auto-fill from earlier vouchers (same behavior as voucher login) -----
   It runs only when YOU change the ID number, never when the dialog opens,
   so the voucher's current values are not overwritten. */
const idOptions = computed(() =>
    (props.options.submitters ?? []).map((s) => ({
        title: String(s.id_number),
        value: String(s.id_number),
        label: `${s.id_number} —  ${s.submitted_by}`,
    })),
);

// The list is searched by ID number and by name
const idFilter = (value, query, item) => {
    const q = String(query ?? '').trim().toLowerCase();
    // the box already holds the saved ID: show the whole list, not only that one
    if (q === '' || q === String(row.value?.id_number ?? '').toLowerCase()) return true;
    return (
        String(value ?? '').toLowerCase().includes(q) ||
        String(item?.raw?.label ?? '').toLowerCase().includes(q)
    );
};

function onIdChange(v) {
    const id = String(text(v !== null && typeof v === 'object' ? v.value : v));
    if (id === form.id_number) return;

    form.id_number = id;
    form.clearErrors('id_number');

    const s = (props.options.submitters ?? []).find((x) => String(x.id_number).trim() === id.trim());
    if (!s) return; // no match: leave the fields as they are

    form.submitted_by = s.submitted_by ?? '';
    form.office_name = s.office ?? '';
    form.email = s.email ?? '';
    form.clearErrors('submitted_by', 'office_name', 'email');
}

/* ----- Amount with thousands separators (same rule as voucher login) ----- */
function formatAmount(raw) {
    const s = String(raw ?? '').replace(/[^\d.]/g, '');
    const dot = s.indexOf('.');
    const whole = (dot === -1 ? s : s.slice(0, dot))
        .replace(/^0+(?=\d)/, '')
        .replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    if (dot === -1) return whole;

    return `${whole}.${s.slice(dot + 1).replace(/\./g, '').slice(0, 2)}`;
}

function onAmountInput(e) {
    const formatted = formatAmount(e.target.value);
    e.target.value = formatted;
    form.amount = formatted;
    form.clearErrors('amount');
}

/* ----- SweetAlert2 above the Vuetify dialog ----- */
const aboveDialog = (popup) => {
    if (popup.parentElement) popup.parentElement.style.zIndex = '3000';
};

/* ----- Save ----- */
async function submit() {
    if (form.processing || alerting.value) return;

    form.clearErrors();

    // Both are optional, but they go together (a saved value counts as filled)
    const hasCheck = hasSavedCheck.value || String(form.check_number ?? '').trim() !== '';
    const hasDate = hasSavedDate.value || String(form.check_date ?? '') !== '';
    const typedSomething =
        (!hasSavedCheck.value && hasCheck) || (!hasSavedDate.value && hasDate);

    if (typedSomething && hasCheck !== hasDate) {
        form.setError(hasCheck ? 'check_date' : 'check_number', NEED_BOTH);
        return;
    }

    alerting.value = true;
    const result = await Swal.fire({
        title: 'Save changes?',
        text: `Update the details of ${row.value.dv_number}.`,
        icon: 'question',
        iconColor: '#d4a53a',
        backdrop: 'rgba(13, 27, 56, 0.3)',
        showCancelButton: true,
        confirmButtonText: 'Yes, save',
        cancelButtonText: 'Cancel',
        reverseButtons: true,
        confirmButtonColor: '#14274e',
        customClass: { popup: 'swal-rounded' },
        didOpen: aboveDialog,
    });
    alerting.value = false;

    if (!result.isConfirmed) return;

    const dv = form.dv_number.trim();

    form
        // saved check values are never sent back
        .transform((data) => {
            const payload = { ...data };
            if (hasSavedCheck.value) delete payload.check_number;
            if (hasSavedDate.value) delete payload.check_date;
            return payload;
        })
        .put(route('vouchers.update', row.value.id), {
            preserveScroll: true,
            preserveState: true,
            only: ['groups', 'editResult'],
            onSuccess: (page) => {
                const unchanged = page.props.editResult === 'unchanged';
                close();
                Swal.fire({
                    title: unchanged ? 'No changes' : 'Voucher updated',
                    text: unchanged ? 'Nothing was changed, so no log was added.' : `${dv} was updated.`,
                    icon: unchanged ? 'info' : 'success',
                    iconColor: unchanged ? '#d4a53a' : '#23805a',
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
function open(voucherRow) {
    row.value = voucherRow;
    form.clearErrors();

    form.id_number = String(voucherRow.id_number ?? '');
    form.submitted_by = voucherRow.submitted_by ?? '';
    form.office_name = voucherRow.office_name ?? '';
    form.email = voucherRow.email ?? '';
    form.date_voucher = voucherRow.date_voucher ?? '';
    form.dv_number = voucherRow.dv_number ?? '';
    form.document_name = voucherRow.document_type ?? '';
    form.amount = formatAmount(Number(voucherRow.amount).toFixed(2));
    form.payee_name = voucherRow.payee_name ?? '';
    form.payee_email = voucherRow.payee_email ?? '';
    form.particulars = voucherRow.particulars ?? '';
    form.check_number = String(voucherRow.check_number ?? '').trim();
    form.check_date = toInputDate(voucherRow.date_check);

    isOpen.value = true;
    show.value = true;

    router.reload({ only: ['editOptions'], preserveScroll: true, preserveState: true });
}

function close() {
    show.value = false;
}

// the content exists now: focus the first field
function onEntered() {
    idInput.value?.focus();
}

// runs after the dialog has finished closing (Cancel or after a successful save)
function onClosed() {
    isOpen.value = false;
    row.value = null;
    form.reset();
    form.clearErrors();
}

// the page pauses its auto-refresh while isOpen is true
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
        :retain-focus="!alerting"
        @after-enter="onEntered"
        @after-leave="onClosed"
    >
        <v-card class="popup-card" rounded="xl">
            <form v-if="row" @submit.prevent="submit" autocomplete="off" novalidate>
                <div class="popup-head">
                    <h3 id="edit-title">Edit voucher</h3>
                    <p class="dv">{{ row.dv_number }}</p>
                    <p>The status stays as it is. A saved check number or check date cannot be changed.</p>
                </div>

                <div v-if="banner" class="banner" role="alert">{{ banner }}</div>

                <v-defaults-provider
                    :defaults="{
                        VTextField: {
                            variant: 'outlined',
                            density: 'compact',
                            rounded: 'lg',
                            color: '#14274e',
                            hideDetails: 'auto',
                        },
                        VTextarea: {
                            variant: 'outlined',
                            density: 'compact',
                            rounded: 'lg',
                            color: '#14274e',
                            hideDetails: 'auto',
                        },
                        VSelect: {
                            variant: 'outlined',
                            density: 'compact',
                            rounded: 'lg',
                            color: '#14274e',
                            hideDetails: 'auto',
                        },
                        VCombobox: {
                            variant: 'outlined',
                            density: 'compact',
                            rounded: 'lg',
                            color: '#14274e',
                            hideDetails: 'auto',
                        },
                        VBtn: { color: '#14274e', variant: 'flat', rounded: 'lg' },
                    }"
                >
                    <div class="grid">
                        <div class="fld">
                            <label for="edit-id">ID Number</label>
                            <v-combobox
                                id="edit-id"
                                ref="idInput"
                                :model-value="form.id_number"
                                :items="idOptions"
                                :custom-filter="idFilter"
                                :error-messages="form.errors.id_number"
                                hide-no-data
                                placeholder="Type or pick a saved ID number"
                                @update:model-value="onIdChange"
                            >
                                <template #item="{ props: itemProps, item }">
                                    <v-list-item v-bind="itemProps" :title="item.raw.label" />
                                </template>
                            </v-combobox>
                        </div>

                        <div class="fld">
                            <label for="edit-name">Submitted by (full name)</label>
                            <v-text-field
                                id="edit-name"
                                v-model="form.submitted_by"
                                :error-messages="form.errors.submitted_by"
                                @update:model-value="form.clearErrors('submitted_by')"
                            />
                        </div>

                        <div class="fld">
                            <label for="edit-office">Office / Company / Department</label>
                            <v-combobox
                                id="edit-office"
                                :model-value="form.office_name"
                                :items="options.offices ?? []"
                                :error-messages="form.errors.office_name"
                                hide-no-data
                                placeholder="Type or pick from the list"
                                @update:model-value="
                                    (v) => {
                                        form.office_name = text(v);
                                        form.clearErrors('office_name');
                                    }
                                "
                            />
                        </div>

                        <div class="fld">
                            <label for="edit-email">Email</label>
                            <v-text-field
                                id="edit-email"
                                v-model="form.email"
                                type="email"
                                :error-messages="form.errors.email"
                                @update:model-value="form.clearErrors('email')"
                            />
                        </div>

                        <div class="fld">
                            <label for="edit-date">Date Voucher</label>
                            <v-text-field
                                id="edit-date"
                                v-model="form.date_voucher"
                                type="date"
                                :error-messages="form.errors.date_voucher"
                                @update:model-value="form.clearErrors('date_voucher')"
                            />
                        </div>

                        <div class="fld">
                            <label for="edit-dv">DV No. Responsibility Center</label>
                            <v-text-field
                                id="edit-dv"
                                v-model="form.dv_number"
                                :error-messages="form.errors.dv_number"
                                @update:model-value="form.clearErrors('dv_number')"
                            />
                        </div>

                        <div class="fld">
                            <label for="edit-doc">Document Type</label>
                            <!-- pick only: nothing can be typed here -->
                            <v-select
                                id="edit-doc"
                                v-model="form.document_name"
                                :items="options.docTypes ?? []"
                                :error-messages="form.errors.document_name"
                                placeholder="Select a document type"
                                @update:model-value="form.clearErrors('document_name')"
                            />
                        </div>

                        <div class="fld">
                            <label for="edit-amount">Amount</label>
                            <v-text-field
                                id="edit-amount"
                                :model-value="form.amount"
                                :error-messages="form.errors.amount"
                                inputmode="decimal"
                                maxlength="18"
                                placeholder="0.00"
                                @input="onAmountInput"
                            >
                                <template #prepend-inner>
                                    <span class="peso" aria-hidden="true">&#8369;</span>
                                </template>
                            </v-text-field>
                        </div>

                        <div class="fld">
                            <label for="edit-payee">Payee Name</label>
                            <v-text-field
                                id="edit-payee"
                                v-model="form.payee_name"
                                :error-messages="form.errors.payee_name"
                                @update:model-value="form.clearErrors('payee_name')"
                            />
                        </div>

                        <div class="fld">
                            <label for="edit-payee-email">Payee Email</label>
                            <v-text-field
                                id="edit-payee-email"
                                v-model="form.payee_email"
                                type="email"
                                :error-messages="form.errors.payee_email"
                                @update:model-value="form.clearErrors('payee_email')"
                            />
                        </div>

                        <div class="fld" :class="{ saved: hasSavedCheck }">
                            <label for="edit-check">Check Number</label>
                            <v-text-field
                                id="edit-check"
                                :model-value="form.check_number"
                                :error-messages="form.errors.check_number"
                                :readonly="hasSavedCheck"
                                inputmode="numeric"
                                maxlength="20"
                                :placeholder="hasSavedCheck ? '' : 'ex. 0012345'"
                                @input="onCheckInput"
                            />
                            <small v-if="hasSavedCheck" class="hint">Already saved.</small>
                        </div>

                        <div class="fld" :class="{ saved: hasSavedDate }">
                            <label for="edit-check-date">Check Date</label>
                            <v-text-field
                                id="edit-check-date"
                                v-model="form.check_date"
                                type="date"
                                min="2000-01-01"
                                max="2037-12-31"
                                :error-messages="form.errors.check_date"
                                :readonly="hasSavedDate"
                                @update:model-value="form.clearErrors('check_number', 'check_date')"
                            />
                            <small v-if="hasSavedDate" class="hint">Already saved.</small>
                        </div>

                        <div class="fld full">
                            <label for="edit-particulars">Particulars</label>
                            <v-textarea
                                id="edit-particulars"
                                v-model="form.particulars"
                                rows="3"
                                auto-grow
                                :error-messages="form.errors.particulars"
                                @update:model-value="form.clearErrors('particulars')"
                            />
                        </div>
                    </div>

                    <div class="popup-actions">
                        <v-btn
                            class="btn-cancel text-none"
                            type="button"
                            variant="outlined"
                            :disabled="form.processing"
                            @click="close"
                        >
                            Cancel
                        </v-btn>
                        <v-btn class="btn-go text-none" type="submit" :disabled="form.processing">
                            {{ form.processing ? 'Saving…' : 'Save' }}
                        </v-btn>
                    </div>
                </v-defaults-provider>
            </form>
        </v-card>
    </v-dialog>
</template>

<style scoped>
/* v-dialog moves its content outside .page, so the colors are defined here on the card
   (same variables and values as CancelVoucherDialog.vue / ReleaseDialog.vue). */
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
    overflow-wrap: anywhere;
}

.popup-head .dv {
    color: var(--navy);
    font-weight: 600;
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

.grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px 16px;
}

.fld {
    min-width: 0;
}

.fld.full {
    grid-column: 1 / -1;
}

.fld label {
    display: block;
    margin-bottom: 6px;
    font-size: 13px;
    font-weight: 600;
}

/* ----- Fields: one navy border on focus, nothing else (same as the other dialogs) ----- */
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

.popup-card :deep(.v-field--variant-outlined.v-field--focused) {
    border-color: #14274e;
    box-shadow: none;
}

.popup-card :deep(.v-field input),
.popup-card :deep(.v-field input:focus),
.popup-card :deep(.v-field input:focus-visible),
.popup-card :deep(.v-field textarea),
.popup-card :deep(.v-field textarea:focus),
.popup-card :deep(.v-field textarea:focus-visible) {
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

.popup-card :deep(.v-messages__message) {
    color: var(--danger);
    font-size: 12px;
    font-weight: 500;
}

.peso {
    color: var(--muted);
    font-weight: 600;
}

/* saved check number / check date: gray, read-only */
.fld.saved :deep(.v-field) {
    background: #f3f5fa;
    color: var(--muted);
}

.hint {
    display: block;
    margin-top: 4px;
    color: var(--muted);
    font-size: 12px;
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

    .grid {
        grid-template-columns: 1fr;
    }
}
</style>
