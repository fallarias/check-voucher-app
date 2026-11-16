<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Swal from 'sweetalert2';

// Opened from EmployeeHomePage.vue with open(row), from the "Cancel voucher" button of the
// Processing and To Be Advise tabs. `row` is one voucher row: { id, dv_number, particulars, ... }
//
// Check number empty  -> the voucher is only marked as cancelled.
// Check number typed  -> the voucher is marked as cancelled AND a new voucher with the same data
//                        and this check number is created (all done in one transaction by
//                        VoucherController@cancel).

const show = ref(false); // v-model of the <v-dialog>
const isOpen = ref(false); // true from open() until the dialog has finished closing
const row = ref(null);
const checkInput = ref(null);

const form = useForm({ check_number: '' });

// A refused cancel (someone else already moved the voucher) is shown on top of the dialog
const banner = computed(() => form.errors.voucher || '');

/* ----- Check number: digits only, up to 20 (same rule as the other check number inputs) ----- */
function onCheckInput(e) {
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

    form.check_number = digits;
    form.clearErrors('check_number', 'voucher');
}

/* ----- Cancel ----- */
function submit() {
    form.clearErrors();

    const check = String(form.check_number ?? '').trim();

    if (check !== '' && !/^\d{1,20}$/.test(check)) {
        form.setError('check_number', 'Digits only, up to 20 characters.');
        return;
    }

    const dv = row.value.dv_number;

    form
        .transform(() => ({ check_number: check }))
        .post(route('vouchers.cancel', row.value.id), {
            preserveScroll: true,
            preserveState: true,
            only: ['groups'],
            onSuccess: () => {
                close();
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    iconColor: '#23805a',
                    title:
                        check === ''
                            ? `${dv} was cancelled.`
                            : `${dv} was cancelled. A new voucher with check number ${check} was created.`,
                    showConfirmButton: false,
                    timer: 4000,
                    timerProgressBar: true,
                    customClass: { popup: 'swal-rounded' },
                });
            },
        });
}

/* ----- Open / close the <v-dialog> (v-model="show") ----- */
function open(voucherRow) {
    row.value = voucherRow;
    form.reset();
    form.clearErrors();

    isOpen.value = true;
    show.value = true;
}

function close() {
    show.value = false;
}

// the content exists now: focus the input
function onEntered() {
    checkInput.value?.focus();
}

// runs after the dialog has finished closing (Close or after a successful cancel)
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
                    <h3 id="cancel-title">Cancel voucher</h3>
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
                        <label for="cancel-check">New check number (optional)</label>
                        <v-text-field
                            id="cancel-check"
                            ref="checkInput"
                            :model-value="form.check_number"
                            :error-messages="form.errors.check_number"
                            inputmode="numeric"
                            maxlength="20"
                            placeholder="ex. 7569"
                            aria-label="New check number (optional)"
                            @input="onCheckInput"
                        />
                        <small class="hint">
                            Leave empty to only cancel this voucher. Type a check number to also create a
                            new voucher with the same details and that check number.
                        </small>
                    </div>

                    <div class="popup-actions">
                        <v-btn
                            class="btn-cancel text-none"
                            type="button"
                            variant="outlined"
                            @click="close"
                        >
                            Close
                        </v-btn>
                        <v-btn class="btn-go text-none" type="submit" :disabled="form.processing">
                            {{ form.processing ? 'Cancelling…' : 'Cancel voucher' }}
                        </v-btn>
                    </div>
                </v-defaults-provider>
            </form>
        </v-card>
    </v-dialog>
</template>

<style scoped>
/* v-dialog moves its content outside .page, so the colors are defined here on the card
   (same variables and values as ReleaseDialog.vue / AmountDialog.vue). */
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

.fld {
    margin-bottom: 14px;
}

.fld label {
    display: block;
    margin-bottom: 6px;
    font-size: 13px;
    font-weight: 600;
}

/* ----- v-text-field: one navy border on focus, nothing else (same as the other dialogs) ----- */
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
.popup-card :deep(.v-field input:focus-visible) {
    border: 0;
    border-color: transparent;
    outline: none;
    box-shadow: none;
    background: transparent;
}

.popup-card :deep(.v-field__input input) {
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
    margin-top: 6px;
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
}
</style>
