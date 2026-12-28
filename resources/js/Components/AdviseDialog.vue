<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Swal from 'sweetalert2';

// Opened from EmployeeHomePage.vue with open(row), only when the row is missing its
// check number or check date. `row.date_check` arrives as "m/d/Y" (the table format).

const show = ref(false); // v-model of the <v-dialog>
const isOpen = ref(false); // true from open() until the dialog has finished closing
const row = ref(null);
const checkInput = ref(null);
const dateInput = ref(null);

const form = useForm({ check_number: '', check_date: '' });

// A value that is already saved is shown but never overwritten
const hasSavedCheck = computed(() => String(row.value?.check_number ?? '').trim() !== '');
const hasSavedDate = computed(() => String(row.value?.date_check ?? '') !== '');

// A refused save (someone else moved the voucher) is shown on top of the dialog
const banner = computed(() => form.errors.voucher || form.errors.action || '');

// "12/14/2026" -> "2026-12-14" (text only, so no timezone shift)
function toInputDate(mdy) {
    const m = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(mdy ?? '');
    return m ? `${m[3]}-${m[1]}-${m[2]}` : '';
}

// Check number: digits only, up to 20
function onCheckInput(e) {
    const digits = e.target.value.replace(/\D/g, '').slice(0, 20);
    if (e.target.value !== digits) e.target.value = digits;

    form.check_number = digits;
    form.clearErrors('check_number', 'voucher');
}

function submit() {
    if (form.processing) return;

    form.clearErrors();

    const check = String(form.check_number ?? '').trim();
    const date = String(form.check_date ?? '');
    let bad = false;

    if (!hasSavedCheck.value && !/^\d{1,20}$/.test(check)) {
        form.setError('check_number', 'Please input a valid check number!');
        bad = true;
    }

    if (!hasSavedDate.value && (date === '' || date < '2000-01-01' || date > '2037-12-31')) {
        form.setError('check_date', 'Please input a valid check date!');
        bad = true;
    }

    if (bad) return;

    const dv = row.value.dv_number;

    form
        .transform(() => {
            const payload = { action: 'advise' };
            if (!hasSavedCheck.value) payload.check_number = check;
            if (!hasSavedDate.value) payload.check_date = date;
            return payload;
        })
        .post(route('vouchers.status', row.value.id), {
            preserveScroll: true,
            preserveState: true,
            only: ['groups'],
            onSuccess: () => {
                close();
                Swal.fire({
                    title: 'Moved to To Be Advise',
                    text: `${dv} is now in To Be Advise.`,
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

function open(voucherRow) {
    row.value = voucherRow;
    form.clearErrors();
    form.check_number = String(voucherRow.check_number ?? '').trim();
    form.check_date = toInputDate(voucherRow.date_check);

    isOpen.value = true;
    show.value = true;
}

function close() {
    show.value = false;
}

// focus the first field that still needs a value
function onEntered() {
    (hasSavedCheck.value ? dateInput.value : checkInput.value)?.focus();
}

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
        max-width="460"
        scrim="#0d1b38"
        opacity="0.55"
        @after-enter="onEntered"
        @after-leave="onClosed"
    >
        <v-card class="popup-card" rounded="xl">
            <form v-if="row" @submit.prevent="submit" autocomplete="off" novalidate>
                <div class="popup-head">
                    <h3>Proceeding to To Be Advise</h3>
                    <p class="lead">Please put check number and check date.</p>
                    <p class="dv">{{ row.dv_number }}</p>
                    <p>{{ row.particulars }}</p>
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
                        VBtn: { color: '#14274e', variant: 'flat', rounded: 'lg' },
                    }"
                >
                    <div class="fld">
                        <label for="advise-check">Check number</label>
                        <v-text-field
                            id="advise-check"
                            ref="checkInput"
                            :model-value="form.check_number"
                            :error-messages="form.errors.check_number"
                            :readonly="hasSavedCheck"
                            inputmode="numeric"
                            maxlength="20"
                            placeholder="ex. 7569"
                            aria-label="Check number"
                            @input="onCheckInput"
                        />
                        <small v-if="hasSavedCheck" class="hint">Already saved.</small>
                    </div>

                    <div class="fld">
                        <label for="advise-date">Check date</label>
                        <v-text-field
                            id="advise-date"
                            ref="dateInput"
                            v-model="form.check_date"
                            type="date"
                            min="2000-01-01"
                            max="2037-12-31"
                            :error-messages="form.errors.check_date"
                            :readonly="hasSavedDate"
                            aria-label="Check date"
                            @update:model-value="form.clearErrors('check_date', 'voucher')"
                        />
                        <small v-if="hasSavedDate" class="hint">Already saved.</small>
                    </div>

                    <div class="popup-actions">
                        <v-btn class="btn-cancel text-none" type="button" variant="outlined" @click="close">
                            Cancel
                        </v-btn>
                        <v-btn class="btn-go text-none" type="submit" :disabled="form.processing">
                            {{ form.processing ? 'Saving…' : 'To Be Advise' }}
                        </v-btn>
                    </div>
                </v-defaults-provider>
            </form>
        </v-card>
    </v-dialog>
</template>

<style scoped>
/* v-dialog moves its content outside .page, so the colors are defined here on the card */
.popup-card {
    --navy: #14274e;
    --ink: #1c2540;
    --muted: #6b7694;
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

.popup-head .lead {
    margin-bottom: 10px;
    color: var(--ink);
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

.fld {
    margin-bottom: 14px;
}

.fld label {
    display: block;
    margin-bottom: 6px;
    font-size: 13px;
    font-weight: 600;
}

.popup-card :deep(.v-field) {
    background: #fff;
    color: var(--ink);
    font-size: 14px;
}

.popup-card :deep(.v-field__input) {
    font-variant-numeric: tabular-nums;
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

.hint {
    display: block;
    margin-top: 4px;
    color: var(--muted);
    font-size: 12px;
}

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

.popup-actions .btn-go.v-btn--disabled {
    background: var(--navy);
    color: #fff;
    opacity: 0.5;
}

@media (max-width: 640px) {
    .popup-card {
        padding: 18px;
    }
}
</style>
