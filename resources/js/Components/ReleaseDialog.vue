<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Swal from 'sweetalert2';

// Opened from EmployeeHomePage.vue with open(row). `row` is one voucher row of the
// "To Be Advise" tab: { id, dv_number, particulars, amount, check_number, ... }
//   amount       = what the tables show now (new_amount if set, else the original)
//   check_number = the saved check number (empty / null when there is none)

const show = ref(false); // v-model of the <v-dialog>
const isOpen = ref(false); // true from open() until the dialog has finished closing
const row = ref(null);
const checkInput = ref(null);
const amountInput = ref(null);

// Only the fields that are shown are sent (see submit)
const form = useForm({ check_number: '', new_amount: '' });

const money = (n) =>
    Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

// The check number input is shown only when the voucher has no check number yet
const needsCheck = computed(
    () => row.value !== null && String(row.value.check_number ?? '').trim() === '',
);

// A refused release (someone else moved the voucher) is shown on top of the dialog
const banner = computed(() => form.errors.voucher || form.errors.action || '');

/* ----- Check number: digits only, up to 20 (same rule as the Add Check Number dialog) ----- */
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
    form.clearErrors('check_number');
}

/* ----- Amount with thousands separators: "1234567.5" -> "1,234,567.5" ----- */
function formatAmount(raw) {
    const s = String(raw ?? '').replace(/[^\d.]/g, '');
    const dot = s.indexOf('.');
    const whole = (dot === -1 ? s : s.slice(0, dot))
        .replace(/^0+(?=\d)/, '')
        .replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    if (dot === -1) return whole;

    return `${whole}.${s.slice(dot + 1).replace(/\./g, '').slice(0, 2)}`;
}

// `keep` = how many digits / dots sit before the cursor (commas are not counted)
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

function onAmountInput(e) {
    const input = e.target;
    const keep = input.value
        .slice(0, input.selectionStart ?? input.value.length)
        .replace(/[^\d.]/g, '').length;

    const formatted = formatAmount(input.value);
    if (input.value !== formatted) {
        input.value = formatted;
        placeCursor(input, Math.min(keep, formatted.replace(/,/g, '').length));
    }

    form.new_amount = formatted;
    form.clearErrors('new_amount');
}

/* ----- Release ----- */
function submit() {
    form.clearErrors();

    const check = String(form.check_number ?? '').trim();
    const amount = String(form.new_amount ?? '').trim().replace(/,/g, '');
    let bad = false;

    if (needsCheck.value) {
        if (check === '') {
            form.setError('check_number', 'Please input a valid check number!');
            bad = true;
        } else if (!/^\d{1,20}$/.test(check)) {
            form.setError('check_number', 'Digits only, up to 20 characters.');
            bad = true;
        }
    }

    // Empty = keep the current amount. Filled = a number above 0, up to 2 decimals.
    if (amount !== '') {
        if (!/^\d{1,12}(\.\d{1,2})?$/.test(amount) || !(Number(amount) > 0)) {
            form.setError('new_amount', 'Enter an amount greater than 0 (up to 2 decimals).');
            bad = true;
        }
    }

    if (bad) return;

    const dv = row.value.dv_number;

    form
        .transform(() => {
            const payload = { action: 'release' };
            if (needsCheck.value) payload.check_number = check; // only when the input was shown
            if (amount !== '') payload.new_amount = amount; // only when filled
            return payload;
        })
        .post(route('vouchers.status', row.value.id), {
            preserveScroll: true,
            preserveState: true,
            only: ['groups'],
            onSuccess: () => {
                close();
                Swal.fire({
                    title: 'Voucher released',
                    text: `${dv} was released.`,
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

// the content exists now: focus the first field that is shown
function onEntered() {
    (needsCheck.value ? checkInput.value : amountInput.value)?.focus();
}

// runs after the dialog has finished closing (Cancel or after a successful release)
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
                    <h3 id="release-title">Release voucher</h3>
                    <p class="dv">{{ row.dv_number }}</p>
                    <p>{{ row.particulars }}</p>
                </div>

                <div v-if="banner" class="banner" role="alert">{{ banner }}</div>

                <!-- Only when the voucher has no check number yet -->
                <div v-if="needsCheck" class="fld">
                    <label for="release-check">Check number</label>
                    <input
                        id="release-check"
                        ref="checkInput"
                        type="text"
                        inputmode="numeric"
                        maxlength="20"
                        placeholder="ex. 7569"
                        :value="form.check_number"
                        :aria-invalid="form.errors.check_number ? 'true' : undefined"
                        @input="onCheckInput"
                    />
                    <small v-if="form.errors.check_number" class="field-error">
                        {{ form.errors.check_number }}
                    </small>
                </div>

                <div class="fld">
                    <label for="release-amount">Update amount (optional)</label>
                    <div class="money-in">
                        <span aria-hidden="true">&#8369;</span>
                        <input
                            id="release-amount"
                            ref="amountInput"
                            type="text"
                            inputmode="decimal"
                            maxlength="18"
                            placeholder="0.00"
                            :value="form.new_amount"
                            :aria-invalid="form.errors.new_amount ? 'true' : undefined"
                            @input="onAmountInput"
                        />
                    </div>
                    <small class="hint">
                        Current amount: &#8369;{{ money(row.amount) }}. Leave empty to keep it.
                    </small>
                    <small v-if="form.errors.new_amount" class="field-error">
                        {{ form.errors.new_amount }}
                    </small>
                </div>

                <div class="popup-actions">
                    <button type="button" class="btn btn-light" @click="close">Cancel</button>
                    <button type="submit" class="btn" :disabled="form.processing">
                        {{ form.processing ? 'Releasing…' : 'Release' }}
                    </button>
                </div>
            </form>
        </v-card>
    </v-dialog>
</template>

<style scoped>
/* v-dialog moves its content outside .page, so the colors are defined here on the card
   (same variables and values as AmountDialog.vue / CheckNumberDialog.vue). */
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

.fld input {
    width: 100%;
    padding: 10px 12px;
    border: 1px solid #cfd6e4;
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
    font-variant-numeric: tabular-nums;
}

.fld input:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: 0 0 0 3px rgba(212, 165, 58, 0.35);
}

.fld input[aria-invalid='true'] {
    border-color: var(--danger);
}

/* the peso sign sits inside the input box, like the amount field of the voucher form */
.money-in {
    position: relative;
}

.money-in span {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--muted);
    font-weight: 600;
    pointer-events: none;
}

.money-in input {
    padding-left: 28px;
}

.hint {
    display: block;
    margin-top: 4px;
    color: var(--muted);
    font-size: 12px;
    font-variant-numeric: tabular-nums;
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
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

@media (max-width: 640px) {
    .popup-card {
        padding: 18px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .btn {
        transition: none;
    }
}
</style>
