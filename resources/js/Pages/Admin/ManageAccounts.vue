<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { PER_PAGE_OPTIONS, useListFilters } from '@/composables/useListFilters';

// Props from Admin\AccountController@index:
//   users: { id, name, email, role, status, is_me }[]
//   done:  string | null   (message flashed after a successful action)
//   today: string
const props = defineProps({
    users: { type: Array, default: () => [] },
    done: { type: String, default: null },
    today: { type: String, default: '' },
});

const { filters, searchBox, page, matchesTerms, paginate } = useListFilters('accountFilters');

/* ----- Rows ----- */
function initials(s) {
    const parts = String(s).trim().split(/[\s@._-]+/).filter(Boolean);
    return parts.slice(0, 2).map((p) => p[0].toUpperCase()).join('') || '?';
}

const rows = computed(() =>
    props.users.map((u) => {
        const label = (u.name ?? '').trim() !== '' ? u.name : u.email;
        return {
            ...u,
            label,
            initials: initials(label),
            isActive: String(u.status).toLowerCase() === 'active',
            isAdmin: String(u.role).toLowerCase() === 'admin',
            text: `${label} ${u.email} ${u.role}`.toLowerCase(),
        };
    }),
);

/* ----- Filter cards ----- */
const card = ref('all'); // all | active | inactive | admin
watch(card, () => (page.value = 1));

const cards = computed(() => {
    const total = rows.value.length;
    const active = rows.value.filter((r) => r.isActive).length;
    const admins = rows.value.filter((r) => r.isAdmin).length;

    return [
        { key: 'all', label: 'All accounts', hint: 'Every user', count: total, tone: 'var(--navy)' },
        { key: 'active', label: 'Active', hint: 'Can sign in', count: active, tone: 'var(--completed)' },
        { key: 'inactive', label: 'Inactive', hint: 'Sign-in blocked', count: total - active, tone: 'var(--muted)' },
        { key: 'admin', label: 'Admins', hint: 'Can manage accounts', count: admins, tone: 'var(--waiting)' },
    ];
});

const filtered = computed(() =>
    rows.value.filter((r) => {
        const byCard =
            card.value === 'all' ||
            (card.value === 'admin' ? r.isAdmin : card.value === 'active' ? r.isActive : !r.isActive);
        return byCard && matchesTerms(r.text);
    }),
);

const view = computed(() => paginate(filtered.value));

/* ----- Banner (green after an action, red for a problem) ----- */
const notice = ref({ type: '', text: '' });
let noticeTimer;

function showNotice(type, text, ms) {
    notice.value = { type, text };
    clearTimeout(noticeTimer);
    noticeTimer = setTimeout(() => (notice.value = { type: '', text: '' }), ms);
}

watch(
    () => props.done,
    (message) => {
        if (message) showNotice('ok', message, 3000);
    },
    { immediate: true },
);

/* ----- Activate / deactivate ----- */
const busyId = ref(null);

function setStatus(user, status) {
    if (
        status === 'Inactive' &&
        !window.confirm('Deactivate this account? The user will no longer be able to sign in.')
    ) {
        return;
    }

    busyId.value = user.id;

    router.put(
        route('admin.accounts.status', user.id),
        { status },
        {
            preserveScroll: true,
            onError: (errors) =>
                showNotice('bad', errors.status || 'Something went wrong. Please try again.', 6000),
            onFinish: () => (busyId.value = null),
        },
    );
}

/* ----- Password generator (same character set as before) ----- */
function generatePassword(len = 12) {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    const buf = new Uint32Array(len);
    crypto.getRandomValues(buf);
    return Array.from(buf, (n) => chars[n % chars.length]).join('');
}

const firstError = (form) => Object.values(form.errors)[0] || '';

/* ----- Popups: native <dialog> elements -----
   showModal() puts the dialog in the browser's top layer with its own backdrop and keeps
   Tab inside it. The @close event keeps our state in sync. Esc (@cancel), the Cancel button,
   a click outside and a successful save all go through closeWithAnimation(). */
function onBackdrop(e, close) {
    // a click on the dimmed area outside the box lands on the <dialog> element itself
    if (e.target === e.currentTarget) close();
}

const CLOSE_MS = 500; // keep in step with the 0.5s animations in the CSS below

// Plays the "pop out" animation first, then really closes the dialog
function closeWithAnimation(dialog) {
    if (!dialog || !dialog.open || dialog.classList.contains('closing')) return;

    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        dialog.close();
        return;
    }

    dialog.classList.add('closing');
    setTimeout(() => {
        dialog.classList.remove('closing');
        dialog.close();
    }, CLOSE_MS);
}

/* ----- Reset password popup ----- */
const resetDialog = ref(null);
const resetUser = ref(null); // the row the popup is for
const resetForm = useForm({ new_password: '' });
const resetShow = ref(false);
const resetInput = ref(null);

function openReset(user) {
    resetUser.value = user;
    resetForm.reset();
    resetForm.clearErrors();
    resetShow.value = false;
    resetDialog.value.showModal();
    nextTick(() => resetInput.value?.focus());
}

function closeReset() {
    closeWithAnimation(resetDialog.value);
}

// Runs after the dialog closed (Cancel, Esc, backdrop click or a successful save)
function onResetClosed() {
    resetUser.value = null;
    resetForm.reset();
}

function submitReset() {
    resetForm.put(route('admin.accounts.password', resetUser.value.id), {
        preserveScroll: true,
        onSuccess: closeReset,
    });
}

/* ----- Add account popup ----- */
const addDialog = ref(null);
const addForm = useForm({ name: '', email: '', password: '' });
const addShow = ref(false);
const addNameInput = ref(null);

function openAdd() {
    addForm.reset();
    addForm.clearErrors();
    addShow.value = false;
    addDialog.value.showModal();
    addNameInput.value?.focus();
}

function closeAdd() {
    closeWithAnimation(addDialog.value);
}

function onAddClosed() {
    addShow.value = false;
    addForm.reset();
}

function submitAdd() {
    addForm.post(route('admin.accounts.store'), {
        preserveScroll: true,
        onSuccess: closeAdd,
    });
}

onBeforeUnmount(() => clearTimeout(noticeTimer));
</script>

<template>
    <AdminLayout
        title="Manage Accounts"
        subtitle="Deactivate accounts and reset passwords."
        :today="today"
        :back-href="route('display.admin_voucher_logs')"
        back-label="Voucher Logs"
    >
        <div class="tabs" role="group" aria-label="Filter accounts">
            <button
                v-for="c in cards"
                :key="c.key"
                type="button"
                class="tab"
                :aria-pressed="card === c.key"
                :style="{ '--tone': c.tone }"
                @click="card = c.key"
            >
                <span class="count">{{ c.count }}</span>
                <span class="name">{{ c.label }}</span>
                <span class="hint">{{ c.hint }}</span>
            </button>
        </div>

        <div v-if="notice.text" class="banner" :class="notice.type" :role="notice.type === 'bad' ? 'alert' : 'status'">
            {{ notice.text }}
        </div>

        <div class="toolbar">
            <label class="search">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="7" />
                    <path d="m20 20-3.5-3.5" />
                </svg>
                <input
                    type="search"
                    class="search-input"
                    v-model="searchBox"
                    placeholder="Search name, email or role..."
                    aria-label="Search accounts"
                    autocomplete="off"
                />
            </label>

            <div class="tools">
                <label class="per-page">
                    <span>Show</span>
                    <select v-model.number="filters.perPage" class="per-page-select" aria-label="Rows per page">
                        <option v-for="n in PER_PAGE_OPTIONS" :key="n" :value="n">{{ n }}</option>
                    </select>
                    <span>per page</span>
                </label>
                <button type="button" class="btn" @click="openAdd">+ Add account</button>
            </div>
        </div>

        <section class="panel">
            <div class="panel-head">
                <i class="dot"></i>
                <h2>All accounts</h2>
                <span>{{ rows.length }} total</span>
            </div>

            <div v-if="rows.length === 0" class="empty">No records found!</div>

            <template v-else>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th class="num">#</th>
                                <th class="col-account">Account</th>
                                <th class="col-role">Role</th>
                                <th class="col-status">Status</th>
                                <th class="last">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(r, i) in view.items" :key="r.id" :class="{ off: !r.isActive }">
                                <!-- numbered down the whole result list, so page 2 starts at 11, 21, ... -->
                                <td class="num">{{ view.start + i + 1 }}</td>
                                <td class="user">
                                    <div class="who">
                                        <span class="avatar">{{ r.initials }}</span>
                                        <span>
                                            <strong>
                                                {{ r.label }}
                                                <span v-if="r.is_me" class="you">(you)</span>
                                            </strong>
                                            <small>{{ r.email }}</small>
                                        </span>
                                    </div>
                                </td>
                                <td class="col-role">
                                    <span class="badge" :class="r.isAdmin ? 'role-admin' : 'role-staff'">{{ r.role }}</span>
                                </td>
                                <td class="col-status">
                                    <span class="badge" :class="r.isActive ? 'badge-active' : 'badge-inactive'">
                                        <i></i>{{ r.status }}
                                    </span>
                                </td>
                                <td class="last">
                                    <div class="actions">
                                        <button
                                            v-if="r.is_me"
                                            type="button"
                                            class="btn"
                                            disabled
                                            title="You can't deactivate your own account."
                                        >
                                            Make inactive
                                        </button>
                                        <button
                                            v-else-if="r.isActive"
                                            type="button"
                                            class="btn"
                                            :disabled="busyId !== null"
                                            @click="setStatus(r, 'Inactive')"
                                        >
                                            Make Inactive
                                        </button>
                                        <button
                                            v-else
                                            type="button"
                                            class="btn"
                                            :disabled="busyId !== null"
                                            @click="setStatus(r, 'Active')"
                                        >
                                            Make Active
                                        </button>

                                        <button type="button" class="btn btn-light" @click="openReset(r)">
                                            Reset password
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="filtered.length === 0" class="no-results">No accounts match your search.</div>

                <Pagination
                    v-model:page="page"
                    :per-page="filters.perPage"
                    :count="filtered.length"
                    :total="rows.length"
                />
            </template>
        </section>

        <!-- Add account popup -->
        <dialog
            ref="addDialog"
            class="popup"
            aria-labelledby="add-title"
            @close="onAddClosed"
            @cancel.prevent="closeAdd"
            @click="onBackdrop($event, closeAdd)"
        >
            <div class="popup-content">
                <form @submit.prevent="submitAdd" autocomplete="off" novalidate>
                    <div class="popup-head">
                        <span class="avatar">+</span>
                        <div>
                            <h3 id="add-title">Add new account</h3>
                            <p>Role: employee &middot; Status: Active</p>
                        </div>
                    </div>

                    <div v-if="firstError(addForm)" class="modal-error" role="alert">{{ firstError(addForm) }}</div>

                    <div class="fld">
                        <label for="add-name">Name</label>
                        <input id="add-name" ref="addNameInput" type="text" maxlength="100" v-model="addForm.name" />
                    </div>

                    <div class="fld">
                        <label for="add-email">Email</label>
                        <input id="add-email" type="email" maxlength="255" v-model="addForm.email" />
                    </div>

                    <div class="fld">
                        <label for="add-password">Password</label>
                        <div class="pw">
                            <input
                                id="add-password"
                                :type="addShow ? 'text' : 'password'"
                                v-model="addForm.password"
                                autocomplete="new-password"
                            />
                            <button type="button" class="toggle" aria-controls="add-password" @click="addShow = !addShow">
                                {{ addShow ? 'Hide' : 'Show' }}
                            </button>
                        </div>
                        <div class="hint-row">
                            <span>At least 8 characters.</span>
                            <button
                                type="button"
                                class="link"
                                @click="(addForm.password = generatePassword()), (addShow = true)"
                            >
                                Generate one
                            </button>
                        </div>
                    </div>

                    <div class="popup-actions">
                        <button type="button" class="btn btn-light" @click="closeAdd">Cancel</button>
                        <button type="submit" class="btn" :disabled="addForm.processing">
                            {{ addForm.processing ? 'Creating…' : 'Create account' }}
                        </button>
                    </div>
                </form>
            </div>
        </dialog>

        <!-- Reset password popup (one for every row; the button fills in who it is for) -->
        <dialog
            ref="resetDialog"
            class="popup"
            aria-labelledby="popup-title"
            @close="onResetClosed"
            @cancel.prevent="closeReset"
            @click="onBackdrop($event, closeReset)"
        >
            <div v-if="resetUser" class="popup-content">
                <form @submit.prevent="submitReset" autocomplete="off" novalidate>
                    <div class="popup-head">
                        <span class="avatar">{{ resetUser.initials }}</span>
                        <div>
                            <h3 id="popup-title">Reset password</h3>
                            <p>{{ resetUser.label }}</p>
                        </div>
                    </div>

                    <div v-if="firstError(resetForm)" class="modal-error" role="alert">{{ firstError(resetForm) }}</div>

                    <div class="pw">
                        <input
                            ref="resetInput"
                            :type="resetShow ? 'text' : 'password'"
                            v-model="resetForm.new_password"
                            placeholder="New password"
                            autocomplete="new-password"
                        />
                        <button type="button" class="toggle" @click="resetShow = !resetShow">
                            {{ resetShow ? 'Hide' : 'Show' }}
                        </button>
                    </div>
                    <div class="hint-row">
                        <span>At least 8 characters.</span>
                        <button
                            type="button"
                            class="link"
                            @click="(resetForm.new_password = generatePassword()), (resetShow = true)"
                        >
                            Generate one
                        </button>
                    </div>

                    <div class="popup-actions">
                        <button type="button" class="btn btn-light" @click="closeReset">Cancel</button>
                        <button type="submit" class="btn" :disabled="resetForm.processing">
                            {{ resetForm.processing ? 'Saving…' : 'Save password' }}
                        </button>
                    </div>
                </form>
            </div>
        </dialog>
    </AdminLayout>
</template>

<style scoped>
table {
    min-width: 920px;
}

.last {
    width: 260px;
    white-space: nowrap;
}

/* Account (name + email) is left-aligned and takes whatever width is left.
   Role and Status each take a fifth of the table, to the right of it, with their
   headers and badges centered. */
th.col-account,
td.user {
    text-align: center;
    width: 32%;
}

th.col-role,
td.col-role,
th.col-status,
td.col-status {
    width: 24%;
    text-align: center;
}

.who {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 12px;
}

.who strong {
    display: block;
}

.who small {
    display: block;
    color: var(--muted);
}

.avatar {
    flex: none;
    display: grid;
    place-items: center;
    width: 38px;
    height: 38px;
    border-radius: 50%;
    background: var(--navy);
    color: var(--gold);
    font-size: 13px;
    font-weight: 700;
}

tr.off .avatar {
    background: #c9d0e0;
    color: #fff;
}

tr.off .who strong {
    color: var(--muted);
}

.you {
    color: var(--muted);
    font-weight: 500;
    font-size: 12px;
}

.badge i {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: currentColor;
}

.badge-active {
    background: var(--completed-soft);
    color: var(--completed);
}

.badge-inactive {
    background: #eceff5;
    color: #55607d;
}

.role-admin {
    background: #fdf3e0;
    color: #9a6200;
}

.role-staff {
    background: #e6effb;
    color: #1e4fb3;
}

.actions {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

/* ----- Popups ----- */
/* A native <dialog> sits in the top layer; its dimmed background is ::backdrop */
.popup {
    width: 400px;
    max-width: calc(100% - 32px);
    padding: 0;
    border: 0;
    background: transparent;
    overflow: visible;
}

.popup::backdrop {
    background: rgba(13, 27, 56, 0.55);
}

/* Pop in and out in 0.5s. Closing happens in two steps (see closeWithAnimation)
   so the exit animation has time to play before the dialog is really closed. */
.popup[open] .popup-content {
    animation: pop-in 0.5s cubic-bezier(0.34, 1.56, 0.64, 1) both;
}

.popup[open]::backdrop {
    animation: fade-in 0.5s ease both;
}

.popup.closing .popup-content {
    animation: pop-out 0.5s cubic-bezier(0.5, 0, 0.75, 0) both;
}

.popup.closing::backdrop {
    animation: fade-out 0.5s ease both;
}

@keyframes pop-in {
    from {
        opacity: 0;
        transform: scale(0.8) translateY(24px);
    }
    to {
        opacity: 1;
        transform: none;
    }
}

@keyframes pop-out {
    from {
        opacity: 1;
        transform: none;
    }
    to {
        opacity: 0;
        transform: scale(0.85) translateY(16px);
    }
}

@keyframes fade-in {
    from {
        opacity: 0;
    }
    to {
        opacity: 1;
    }
}

@keyframes fade-out {
    from {
        opacity: 1;
    }
    to {
        opacity: 0;
    }
}

@media (prefers-reduced-motion: reduce) {
    .popup[open] .popup-content,
    .popup[open]::backdrop,
    .popup.closing .popup-content,
    .popup.closing::backdrop {
        animation: none;
    }
}

.popup-content {
    width: 100%;
    max-height: calc(100vh - 32px);
    overflow-y: auto;
    padding: 26px;
    background: #fff;
    color: var(--ink);
    border-radius: 14px;
    border-top: 4px solid var(--gold);
    box-shadow: 0 24px 60px rgba(5, 12, 30, 0.4);
}

.popup-head {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 18px;
}

.popup-head h3 {
    margin: 0;
    font-size: 18px;
}

.popup-head p {
    margin: 0;
    color: var(--muted);
    font-size: 13px;
    word-break: break-word;
}

.modal-error {
    margin: 0 0 14px;
    padding: 10px 14px;
    border: 1px solid #f5c2be;
    border-radius: 10px;
    background: #fdeceb;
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

.fld > input,
.pw input {
    width: 100%;
    padding: 11px 12px;
    border: 1px solid #cfd6e4;
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
}

.fld > input:focus,
.pw input:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: 0 0 0 3px rgba(20, 39, 78, 0.12);
}

.pw {
    position: relative;
}

.pw input {
    padding-right: 70px;
}

.toggle {
    position: absolute;
    top: 50%;
    right: 6px;
    transform: translateY(-50%);
    padding: 6px 10px;
    border: 0;
    border-radius: 6px;
    background: transparent;
    color: var(--navy);
    font: inherit;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
}

.toggle:hover {
    background: #eef1f6;
}

.hint-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin: 8px 0 18px;
    color: var(--muted);
    font-size: 12px;
}

.fld .hint-row {
    margin-bottom: 0;
}

.link {
    padding: 0;
    border: 0;
    background: none;
    color: var(--navy);
    font: inherit;
    font-size: 12px;
    font-weight: 600;
    text-decoration: underline;
    cursor: pointer;
}

.popup-actions {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
}

.toggle:focus-visible,
.link:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}
</style>
