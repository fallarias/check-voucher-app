<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Head, useForm, Link } from '@inertiajs/vue3';
import ComboInput from '@/Components/ComboInput.vue';

// Props expected from the controller:
//   offices:  string[]  (office names)
//   docTypes: string[]  (document types)
//   submitters: { id_number: string, submitted_by: string }[]  (people saved on earlier vouchers)
const props = defineProps({
    offices: { type: Array, default: () => [] },
    docTypes: { type: Array, default: () => [] },
    submitters: { type: Array, default: () => [] },
});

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
    date_check: '',
});

const form = useForm({
    id_number: '',
    submitted_by: '',
    office_name: '',
    email: '',
    title: '',
    items: [blankItem()],
});

// ----- Auto-fill from earlier vouchers -----
// The ID number box suggests ID numbers saved before ("12345 — Juan Dela Cruz").
// When the ID number matches a saved one (picked from the list or typed in full),
// the full name is filled in for you. You can still change it afterwards.
const idOptions = computed(() =>
    props.submitters.map((s) => ({
        value: s.id_number,
        label: `${s.id_number} — ${s.submitted_by}`,
    })),
);

const nameById = computed(
    () => new Map(props.submitters.map((s) => [String(s.id_number).trim(), s.submitted_by])),
);

watch(
    () => form.id_number,
    (id) => {
        const name = nameById.value.get(String(id).trim());
        if (name) form.submitted_by = name;
    },
);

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

    form.items.push({ ...blankItem(), dv_number: nextDvNumber(last?.dv_number) });
};

const removeItem = (index) => {
    if (form.items.length > 1) form.items.splice(index, 1);
};

// Errors from Laravel arrive as "items.0.amount", "items.1.document_name", ...
const itemError = (index, field) => !!form.errors[`items.${index}.${field}`];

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
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M19 12H5M12 19l-7-7 7-7" />
                    </svg>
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
            <form class="card" @submit.prevent="submit" novalidate>
                <div v-if="firstError" class="notice error" role="alert">
                    {{ firstError }}
                </div>
                <div v-else-if="saved" class="notice ok" role="status">
                    Voucher saved. It is now in the waiting list.
                </div>

                <fieldset>
                    <legend>Voucher details</legend>
                    <div class="grid">
                        <div class="field">
                            <label for="id_number">ID NUMBER</label>
                            <ComboInput
                                id="id_number"
                                v-model="form.id_number"
                                :options="idOptions"
                                placeholder="Type or pick a saved ID number"
                                :invalid="!!form.errors.id_number"
                            />
                        </div>

                        <div class="field">
                            <label for="submitted_by">SUBMITTED BY (FULL NAME)</label>
                            <input
                                id="submitted_by"
                                type="text"
                                v-model="form.submitted_by"
                                :aria-invalid="!!form.errors.submitted_by || undefined"
                            />
                        </div>

                        <div class="field">
                            <label for="office_name">OFFICE / COMPANY / DEPARTMENT</label>
                            <ComboInput
                                id="office_name"
                                v-model="form.office_name"
                                :options="offices"
                                :invalid="!!form.errors.office_name"
                            />
                        </div>

                        <div class="field">
                            <label for="email">EMAIL</label>
                            <input
                                id="email"
                                type="email"
                                v-model="form.email"
                                :aria-invalid="!!form.errors.email || undefined"
                            />
                        </div>

                        <div class="field full">
                            <label for="title">TITLE</label>
                            <input
                                id="title"
                                type="text"
                                v-model="form.title"
                                :aria-invalid="!!form.errors.title || undefined"
                            />
                        </div>
                    </div>
                </fieldset>

                <fieldset>
                    <legend>Documents</legend>

                    <div class="items">
                        <div v-for="(item, i) in form.items" :key="item.key" class="item">
                            <div v-if="form.items.length > 1" class="item-head">
                                <span>Document {{ i + 1 }}</span>
                                <button
                                    type="button"
                                    class="remove"
                                    :aria-label="`Remove document ${i + 1}`"
                                    @click="removeItem(i)"
                                >
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M18 6 6 18M6 6l12 12" />
                                    </svg>
                                </button>
                            </div>

                            <div class="grid">
                                <div class="field">
                                    <label :for="`date_check_${item.key}`">Date Check</label>
                                    <input
                                        :id="`date_check_${item.key}`"
                                        v-model="item.date_check"
                                        type="date"
                                        :invalid="itemError(i, 'date_check')"
                                    />
                                </div>

                                <div class="field">
                                    <label :for="`dv_number_${item.key}`">DV No. Responsibility Center</label>
                                    <input
                                        :id="`dv_number_${item.key}`"
                                        v-model="item.dv_number"
                                        :invalid="itemError(i, 'dv_number')"
                                    />
                                </div>

                                <div class="field">
                                    <label :for="`document_name_${item.key}`">DOCUMENT TYPE</label>
                                    <ComboInput
                                        :id="`document_name_${item.key}`"
                                        v-model="item.document_name"
                                        :options="docTypes"
                                        :invalid="itemError(i, 'document_name')"
                                    />
                                </div>

                                <div class="field">
                                    <label :for="`amount_${item.key}`">AMOUNT</label>
                                    <div class="peso">
                                        <span>&#8369;</span>
                                        <input
                                            :id="`amount_${item.key}`"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            placeholder="0.00"
                                            v-model="item.amount"
                                            :aria-invalid="itemError(i, 'amount') || undefined"
                                        />
                                    </div>
                                </div>

                                <div class="field">
                                    <label :for="`payee_name_${item.key}`">PAYEE NAME</label>
                                    <input
                                        :id="`payee_name_${item.key}`"
                                        type="text"
                                        v-model="item.payee_name"
                                        :aria-invalid="itemError(i, 'payee_name') || undefined"
                                    />
                                </div>

                                <div class="field">
                                    <label :for="`payee_email_${item.key}`">PAYEE EMAIL</label>
                                    <input
                                        :id="`payee_email_${item.key}`"
                                        type="email"
                                        v-model="item.payee_email"
                                        :aria-invalid="itemError(i, 'payee_email') || undefined"
                                    />
                                </div>

                                <div class="field full">
                                    <label :for="`particulars_${item.key}`">PARTICULARS</label>
                                    <textarea
                                        :id="`particulars_${item.key}`"
                                        v-model="item.particulars"
                                        :aria-invalid="itemError(i, 'particulars') || undefined"
                                    ></textarea>
                                </div>
                            </div>
                        </div>
                    </div>

                    <button type="button" class="add" @click="addItem">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 5v14M5 12h14" />
                        </svg>
                        Add another document
                    </button>
                </fieldset>

                <div class="actions">
                    <button type="submit" class="btn" :disabled="form.processing">
                        {{ form.processing ? 'Saving…' : 'Save voucher' }}
                    </button>
                </div>
            </form>
        </main>
    </div>
</template>

<style scoped>
.page {
    --navy: #14274e;
    --navy-deep: #0d1b38;
    --ink: #1c2540;
    --muted: #6b7694;
    --line: #e4e8f0;
    --page: #eef1f6;
    --surface: #ffffff;
    --gold: #d4a53a;
    --danger: #b42318;
    --danger-soft: #fdeceb;
    --ok: #23805a;
    --ok-soft: #e3f4ec;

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

/* ----- Header band ----- */
.hero {
    background:
        radial-gradient(900px 260px at 85% -40%, rgba(212, 165, 58, 0.18), transparent 70%),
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
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 14px;
    box-shadow: 0 10px 26px rgba(20, 39, 78, 0.1);
    padding: 28px 32px 32px;
}

.notice {
    margin: 0 0 22px;
    padding: 12px 16px;
    border-radius: 10px;
    font-weight: 500;
}

.notice.error {
    background: var(--danger-soft);
    color: var(--danger);
    border: 1px solid #f5c2be;
}

.notice.ok {
    background: var(--ok-soft);
    color: var(--ok);
    border: 1px solid #b5e0cb;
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
    font-weight: 600;
}

input,
textarea {
    width: 100%;
    padding: 10px 12px;
    border: 1px solid #cfd6e4;
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

textarea {
    min-height: 96px;
    resize: vertical;
}

input::placeholder,
textarea::placeholder {
    color: #a3adc4;
}

input:hover,
textarea:hover {
    border-color: #aeb8cf;
}

input:focus,
textarea:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: 0 0 0 3px rgba(212, 165, 58, 0.35);
}

input[aria-invalid='true'],
textarea[aria-invalid='true'] {
    border-color: var(--danger);
}

.peso {
    position: relative;
}

.peso span {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--muted);
    font-weight: 600;
}

.peso input {
    padding-left: 28px;
    font-variant-numeric: tabular-nums;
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
    display: grid;
    place-items: center;
    width: 30px;
    height: 30px;
    border: 0;
    border-radius: 6px;
    background: transparent;
    color: var(--muted);
    cursor: pointer;
    transition: background 0.15s ease, color 0.15s ease;
}

.remove:hover {
    background: var(--danger-soft);
    color: var(--danger);
}

.remove:focus-visible,
.add:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

.add {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    margin-top: 14px;
    padding: 9px 14px;
    border: 1px dashed #aeb8cf;
    border-radius: 8px;
    background: transparent;
    color: var(--navy);
    font: inherit;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.15s ease, border-color 0.15s ease;
}

.add:hover {
    background: #eef1f6;
    border-color: var(--navy);
}

.actions {
    display: flex;
    justify-content: flex-end;
    padding-top: 4px;
}

.btn {
    padding: 11px 28px;
    border: 0;
    border-radius: 8px;
    background: var(--navy);
    color: #fff;
    font: inherit;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.15s ease, transform 0.1s ease;
}

.btn:hover {
    background: #1f3a73;
}

.btn:active {
    transform: scale(0.97);
}

.btn:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

.btn:disabled {
    opacity: 0.6;
    cursor: not-allowed;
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

    .actions .btn {
        width: 100%;
    }
}
</style>
