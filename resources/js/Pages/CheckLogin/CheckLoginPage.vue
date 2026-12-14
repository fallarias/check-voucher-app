<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Head, useForm, Link } from '@inertiajs/vue3';

// Props expected from the controller:
//   offices:  string[]  (office names)
//   docTypes: string[]  (document types)
//   submitters: { id_number: string, submitted_by: string, office_name: string, email: string }[]  (people saved on earlier vouchers)
const props = defineProps({
    offices: { type: Array, default: () => [] },
    docTypes: { type: Array, default: () => [] },
    submitters: { type: Array, default: () => [] },
});

// Same look for every field on this page (set once instead of on each field)
const fieldDefaults = {
    variant: 'outlined',
    density: 'compact',
    rounded: 'lg',
    color: 'primary',
    bgColor: 'surface',
    hideDetails: true,
};
const defaults = {
    VTextField: fieldDefaults,
    VTextarea: fieldDefaults,
    VCombobox: fieldDefaults,
};

// Each line is one document: type, amount and particulars.
// `key` only gives Vue a stable identity for each line (it is not sent to the controller).
let nextKey = 1;
const blankItem = () => ({
    key: nextKey++,
    document_name: '',
    amount: '',
    particulars: '',
    payee_name: '',
    payee_email: '',
    dv_number: '',
    date_voucher: '',
});

const form = useForm({
    id_number: '',
    submitted_by: '',
    office_name: '',
    email: '',
    fund: '',
    items: [blankItem()],
});

// A combobox sends null when it is emptied; the form keeps '' like before
const text = (v) => v ?? '';

// ----- Auto-fill from earlier vouchers -----
// The ID number box suggests ID numbers saved before ("12345 — Juan Dela Cruz").
// When the ID number matches a saved one (picked from the list or typed in full),
// the full name is filled in for you. You can still change it afterwards.
// `title` is what ends up in the box (the ID number), `label` is what the list shows.
const idOptions = computed(() =>
    props.submitters.map((s) => ({
        title: String(s.id_number),
        value: String(s.id_number),
        label: `${s.id_number} —  ${s.submitted_by}`,
    })),
);

// The list is searched by ID number and by name
const idFilter = (value, query, item) => {
    const q = String(query ?? '').trim().toLowerCase();
    if (q === '') return true;
    return (
        String(value ?? '').toLowerCase().includes(q) ||
        String(item?.raw?.label ?? '').toLowerCase().includes(q)
    );
};

const submitterById = computed(
    () => new Map(props.submitters.map((s) => [String(s.id_number).trim(), s])),
);

// One place that fills the fields
const fillFromId = (id) => {
    const s = submitterById.value.get(String(id ?? '').trim());
    if (!s) return; // no match: leave the fields as they are
    form.submitted_by = s.submitted_by ?? '';
    form.office_name  = s.office ?? '';
    form.email        = s.email ?? '';
};

watch(() => form.id_number, fillFromId);

// The combobox sends the whole option object when an option is picked,
// a plain string when typed, and null when cleared. Always store a string.
const onIdChange = (v) => {
    const id = String(text(v !== null && typeof v === 'object' ? v.value : v));
    form.id_number = id;
};

// "200-2026-12-0058" -> "200-2026-12-0059"  (last number +1, zeros kept)
const nextDvNumber = (dv) => {
    const match = String(dv ?? '').trim().match(/^(.*?)(\d+)(\D*)$/);
    if (!match) return '';

    const [, head, digits, tail] = match;
    const next = String(Number(digits) + 1).padStart(digits.length, '0');

    return head + next + tail;
};

// The new line starts from the DV number of the line above it
const addItem = () => {
    const last = form.items[form.items.length - 1];

    form.items.push({ ...blankItem(), dv_number: nextDvNumber(last?.dv_number), document_name: last?.document_name ?? '', });
};

const removeItem = (index) => {
    if (form.items.length > 1) form.items.splice(index, 1);
};

// ----- Amount with thousands separators: "1234567.5" -> "1,234,567.5" -----
// Digits and one dot only, up to 2 decimals. The controller removes the commas
// before it validates the amount.
function formatAmount(raw) {
    const s = String(raw ?? '').replace(/[^\d.]/g, '');
    const dot = s.indexOf('.');
    const whole = (dot === -1 ? s : s.slice(0, dot))
        .replace(/^0+(?=\d)/, '')
        .replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    if (dot === -1) return whole;

    return `${whole}.${s.slice(dot + 1).replace(/\./g, '').slice(0, 2)}`;
}

function onAmountInput(item, e) {
    const formatted = formatAmount(e.target.value);
    e.target.value = formatted;
    item.amount = formatted;
}

// Errors from Laravel arrive as "items.0.amount", "items.1.document_name", ...
const itemError = (index, field) => !!form.errors[`items.${index}.${field}`];

// The message itself (used under the DV number input)
const itemErrorText = (index, field) => form.errors[`items.${index}.${field}`] || '';

const saved = ref(false);
let hideTimer = null;

// Show the first validation error in one notice at the top
const firstError = computed(() => Object.values(form.errors)[0] || '');

const submit = () => {
    // Change 'vouchers.store' to your real route name
    form.post(route('check_login.store'), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.items = [blankItem()];
            saved.value = true;
            clearTimeout(hideTimer);
            hideTimer = setTimeout(() => (saved.value = false), 3000);
        },
    });
};

onBeforeUnmount(() => clearTimeout(hideTimer));
</script>

<template>
    <Head title="Login Voucher">
        <link rel="preconnect" href="https://fonts.googleapis.com" />
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin="anonymous" />
        <link
            href="https://fonts.googleapis.com/css2?family=Public+Sans:wght@400;500;600;700&display=swap"
            rel="stylesheet"
        />
    </Head>

    <div class="page">
        <header class="hero">
            <div class="hero-top">
                <Link :href="route('login')" class="back">
                    <v-icon icon="mdi-arrow-left" size="18" />
                    Back to Login
                </Link>
            </div>

            <div class="inner">
                <div>
                    <h1>Login voucher</h1>
                    <p>Fill in the details below to submit a new voucher.</p>
                </div>
            </div>
        </header>

        <main>
            <v-defaults-provider :defaults="defaults">
                <v-card class="card" tag="form" elevation="3" novalidate @submit.prevent="submit">
                    <v-alert
                        v-if="firstError"
                        class="notice"
                        type="error"
                        variant="tonal"
                        density="comfortable"
                        rounded="lg"
                    >
                        {{ firstError }}
                    </v-alert>
                    <v-alert
                        v-else-if="saved"
                        class="notice"
                        type="success"
                        variant="tonal"
                        density="comfortable"
                        rounded="lg"
                        role="status"
                    >
                        Voucher saved. It is now in the waiting list.
                    </v-alert>

                    <fieldset>
                        <legend>Voucher details</legend>
                        <div class="grid">
                            <div class="field">
                                <label for="id_number">ID NUMBER</label>
                                <v-combobox
                                    id="id_number"
                                    :model-value="form.id_number"
                                    :items="idOptions"
                                    :custom-filter="idFilter"
                                    hide-no-data
                                    placeholder="Type or pick a saved ID number"
                                    :error="!!form.errors.id_number"
                                    @update:model-value="onIdChange"
                                >
                                    <template #item="{ props: itemProps, item }">
                                        <v-list-item v-bind="itemProps" :title="item.raw.label" />
                                    </template>
                                </v-combobox>
                            </div>

                            <div class="field">
                                <label for="submitted_by">SUBMITTED BY (FULL NAME)</label>
                                <v-text-field
                                    id="submitted_by"
                                    v-model="form.submitted_by"
                                    :error="!!form.errors.submitted_by"
                                />
                            </div>

                            <div class="field">
                                <label for="office_name">OFFICE / COMPANY / DEPARTMENT</label>
                                <v-combobox
                                    id="office_name"
                                    :model-value="form.office_name"
                                    :items="offices"
                                    hide-no-data
                                    placeholder="Type or pick from the list"
                                    :error="!!form.errors.office_name"
                                    @update:model-value="(v) => (form.office_name = text(v))"
                                />
                            </div>

                            <div class="field">
                                <label for="email">EMAIL</label>
                                <v-text-field
                                    id="email"
                                    v-model="form.email"
                                    type="email"
                                    :error="!!form.errors.email"
                                />
                            </div>

                            <!-- <div class="field full">
                                <label for="fund">FUND NAME</label>
                                <v-text-field
                                    id="fund"
                                    v-model="form.fund"
                                    :error="!!form.errors.fund"
                                />
                            </div> -->
                        </div>
                    </fieldset>

                    <fieldset>
                        <legend>Documents</legend>

                        <div class="items">
                            <div v-for="(item, i) in form.items" :key="item.key" class="item">
                                <div v-if="form.items.length > 1" class="item-head">
                                    <span>Document {{ i + 1 }}</span>
                                    <v-btn
                                        class="remove"
                                        icon="mdi-close"
                                        variant="text"
                                        size="small"
                                        density="comfortable"
                                        :aria-label="`Remove document ${i + 1}`"
                                        @click="removeItem(i)"
                                    />
                                </div>

                                <div class="grid">
                                    <div class="field">
                                        <label :for="`date_voucher_${item.key}`">Date Voucher</label>
                                        <v-text-field
                                            :id="`date_voucher_${item.key}`"
                                            v-model="item.date_voucher"
                                            type="date"
                                            :error="itemError(i, 'date_voucher')"
                                        />
                                    </div>

                                    <div class="field">
                                        <label :for="`dv_number_${item.key}`">DV No. Responsibility Center</label>
                                        <v-text-field
                                            :id="`dv_number_${item.key}`"
                                            v-model="item.dv_number"
                                            hide-details="auto"
                                            :error-messages="itemErrorText(i, 'dv_number')"
                                            :error="itemError(i, 'dv_number')"
                                        />
                                    </div>

                                    <div class="field">
                                        <label :for="`document_name_${item.key}`">DOCUMENT TYPE</label>
                                        <v-combobox
                                            :id="`document_name_${item.key}`"
                                            :model-value="item.document_name"
                                            :items="docTypes"
                                            hide-no-data
                                            placeholder="Type or pick from the list"
                                            :error="itemError(i, 'document_name')"
                                            @update:model-value="(v) => (item.document_name = text(v))"
                                        />
                                    </div>

                                    <div class="field">
                                        <label :for="`amount_${item.key}`">AMOUNT</label>
                                        <v-text-field
                                            :id="`amount_${item.key}`"
                                            v-model="item.amount"
                                            class="amount"
                                            type="text"
                                            inputmode="decimal"
                                            prefix="₱"
                                            placeholder="0.00"
                                            persistent-placeholder
                                            autocomplete="off"
                                            :error="itemError(i, 'amount')"
                                            @input="onAmountInput(item, $event)"
                                        />
                                    </div>

                                    <div class="field">
                                        <label :for="`payee_name_${item.key}`">PAYEE NAME</label>
                                        <v-text-field
                                            :id="`payee_name_${item.key}`"
                                            v-model="item.payee_name"
                                            :error="itemError(i, 'payee_name')"
                                        />
                                    </div>

                                    <div class="field">
                                        <label :for="`payee_email_${item.key}`">PAYEE EMAIL</label>
                                        <v-text-field
                                            :id="`payee_email_${item.key}`"
                                            v-model="item.payee_email"
                                            type="email"
                                            :error="itemError(i, 'payee_email')"
                                        />
                                    </div>

                                    <div class="field full">
                                        <label :for="`particulars_${item.key}`">PARTICULARS</label>
                                        <v-textarea
                                            :id="`particulars_${item.key}`"
                                            v-model="item.particulars"
                                            rows="3"
                                            auto-grow
                                            :error="itemError(i, 'particulars')"
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>

                        <v-btn
                            class="add text-none"
                            variant="outlined"
                            color="primary"
                            rounded="lg"
                            prepend-icon="mdi-plus"
                            @click="addItem"
                        >
                            Add another document
                        </v-btn>
                    </fieldset>

                    <div class="actions">
                        <v-btn
                            class="text-none"
                            type="submit"
                            color="primary"
                            variant="flat"
                            rounded="lg"
                            size="large"
                            :disabled="form.processing"
                        >
                            {{ form.processing ? 'Saving…' : 'Save voucher' }}
                        </v-btn>
                    </div>
                </v-card>
            </v-defaults-provider>
        </main>
    </div>
</template>

<style scoped>
.page {
    /* colors come from the Vuetify theme (app.js); the neutrals are not part of it */
    --navy: rgb(var(--v-theme-primary));
    --gold: rgb(var(--v-theme-secondary));
    --danger: rgb(var(--v-theme-error));

    --navy-deep: #0d1b38;
    --ink: #1c2540;
    --muted: #6b7694;
    --line: #e4e8f0;
    --page: #eef1f6;

    min-height: 100vh;
    background: var(--page);
    color: var(--ink);
    font-family: 'Public Sans', 'Segoe UI', system-ui, -apple-system, Arial, sans-serif;
    font-size: 14px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
}

.page * {
    box-sizing: border-box;
}

/* Vuetify controls use the page font */
.page :deep(.v-btn),
.page :deep(.v-field),
.page :deep(.v-alert),
.page :deep(.v-input) {
    font-family: inherit;
}

/* No blue ring/border around the typed text when an input is focused (this page only).
   The field's own border and gold glow (.v-field--focused in app.css) stay as they are. */
.page :deep(.v-field input:focus),
.page :deep(.v-field input:focus-visible),
.page :deep(.v-field textarea:focus),
.page :deep(.v-field textarea:focus-visible) {
    outline: none;
    box-shadow: none;
    border-color: transparent;
}

/* ----- Header band ----- */
.hero {
    background:
        radial-gradient(900px 260px at 85% -40%, rgba(var(--v-theme-secondary), 0.18), transparent 70%),
        linear-gradient(160deg, var(--navy) 0%, var(--navy-deep) 100%);
    color: #fff;
    padding: 40px 0 96px;
    border-bottom: 3px solid var(--gold);
}

.hero .inner {
    max-width: 860px;
    margin: 0 auto;
    padding: 0 16px;
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
}

.hero-top {
    max-width: 860px;
    margin: 0 auto 22px;
    padding: 0 16px;
}

.back {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: #b9c4de;
    font-weight: 600;
    text-decoration: none;
    transition: color 0.15s ease;
}

.back:hover {
    color: var(--gold);
}

.back:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 4px;
    border-radius: 4px;
}

h1 {
    margin: 0;
    font-size: 28px;
    font-weight: 700;
    letter-spacing: -0.01em;
}

.hero p {
    margin: 6px 0 0;
    color: #b9c4de;
    font-size: 15px;
}

/* ----- Form card ----- */
main {
    max-width: 860px;
    margin: -62px auto 48px;
    padding: 0 16px;
}

.card {
    border: 1px solid var(--line);
    border-radius: 14px;
    padding: 28px 32px 32px;
}

.notice {
    margin: 0 0 22px;
    font-weight: 500;
}

fieldset {
    margin: 0 0 26px;
    padding: 0;
    border: 0;
    min-width: 0;
}

legend {
    width: 100%;
    margin-bottom: 14px;
    padding: 0 0 8px;
    border-bottom: 1px solid var(--line);
    color: var(--navy);
    font-size: 16px;
    font-weight: 600;
}

.grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px 20px;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
}

.field.full {
    grid-column: 1 / -1;
}

label {
    font-size: 13px;
    margin-left: 10px;
    font-weight: 600;
}

.amount :deep(input) {
    font-variant-numeric: tabular-nums;
}

.amount :deep(.v-text-field__prefix) {
    margin-left: 10px !important;
}

/* ----- Document lines ----- */
.items {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.item {
    padding: 16px 18px 18px;
    border: 1px solid var(--line);
    border-radius: 10px;
    background: #f8f9fc;
}

.item-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 12px;
    color: var(--navy);
    font-weight: 600;
}

.remove {
    color: var(--muted);
}

.remove:hover {
    color: var(--danger);
}

.add:hover:not(:disabled) {
    background: #eef1f6;
    border-color: var(--navy);
}

.add {
    margin-top: 14px;
    padding: 9px 14px;
    border-style: dashed;
    border-color: #aeb8cf;
    font-weight: 600;
    letter-spacing: normal;
}

.actions {
    display: flex;
    justify-content: flex-end;
    padding-top: 4px;
}

.actions .v-btn {
    font-weight: 600;
    letter-spacing: normal;
}

@media (max-width: 640px) {
    .hero {
        padding: 28px 0 84px;
    }

    h1 {
        font-size: 22px;
    }

    .card {
        padding: 22px 18px 24px;
    }

    .item {
        padding: 14px 12px 16px;
    }

    .grid {
        grid-template-columns: 1fr;
    }

    .actions .v-btn {
        width: 100%;
    }
}
</style>
