<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { PER_PAGE_OPTIONS, useListFilters } from '@/composables/useListFilters';
import Swal from 'sweetalert2';

// Props from Admin\AccountController@index:
//   users: { id, name, email, role, status, is_me }[]
//   done:  string | null   (message flashed after a successful action)
//   today: string
const props = defineProps({
    users: { type: Array, default: () => [] },
    done: { type: String, default: null },
    today: { type: String, default: '' },
});

// sessionStorage key of the saved search text + rows per page (used by useListFilters)
const FILTERS_KEY = 'accountFilters';

const { filters, searchBox, page, matchesTerms, paginate } = useListFilters(FILTERS_KEY);

/* ----- Clearing the search -----
   Empties the typed text and the applied search, so the table shows the full list again.
   Rows per page is not touched. useListFilters saves the empty search to sessionStorage. */
function clearSearch() {
    searchBox.value = '';
    filters.query = '';
}

// Leaving the page (logout, another page): forget the saved search text, keep rows per page
function forgetSearch() {
    try {
        const stored = JSON.parse(sessionStorage.getItem(FILTERS_KEY) || '{}');
        delete stored.query;
        sessionStorage.setItem(FILTERS_KEY, JSON.stringify(stored));
    } catch {
        /* nothing saved or storage unavailable */
    }
}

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

// Clicking a card works like a tab: it also empties the search
function selectCard(key) {
    card.value = key;
}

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

// pages / current page / first row index of the filtered list
const view = computed(() => paginate(filtered.value));

/* ----- Table (v-data-table gets the whole filtered list and cuts the page itself) -----
   Row numbers run down the whole result list, so page 2 starts at 11, 21, ... */
const numbered = computed(() => filtered.value.map((r, i) => ({ ...r, n: i + 1 })));

// If rows disappear (search, filter card) and the page no longer exists, step back
watch(
    () => view.value.current,
    (v) => {
        if (v !== page.value) page.value = v;
    },
    { immediate: true },
);

// The search field can send null when it is cleared; the composable expects a string
const onSearch = (v) => (searchBox.value = v ?? '');

// Sorting is off on every column: the order is exactly what the controller sent
const col = (title, key, cls) => ({
    title,
    key,
    sortable: false,
    align: 'center',
    headerProps: { class: cls },
    cellProps: { class: cls },
});

const headers = [
    col('#', 'n', 'num'),
    col('Account', 'account', 'col-account'),
    col('Role', 'role', 'col-role'),
    col('Status', 'status', 'col-status'),
    col('Action', 'actions', 'last'),
];

const info = computed(() => {
    const total = filtered.value.length;
    const to = Math.min(view.value.start + filters.perPage, total);
    let text = `Showing ${view.value.start + 1}–${to} of ${total}`;
    if (total !== rows.value.length) text += ` (filtered from ${rows.value.length})`;
    return text;
});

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

async function setStatus(user, status) {
    if (status === 'Inactive') {
        const result = await Swal.fire({
            title: 'Deactivate this account?',
            text: 'The user will no longer be able to sign in.',
            icon: 'warning',
            iconColor: '#d4a53a',                 // stronger gold icon (was pale orange)
            backdrop: 'rgba(13, 27, 56, 0.3)',
            showCancelButton: true,
            confirmButtonText: 'Yes, deactivate',
            cancelButtonText: 'Cancel',
            reverseButtons: true,
            focusCancel: true,
            confirmButtonColor: '#14274e',
            customClass: { popup: 'swal-rounded' },
        });

        if (!result.isConfirmed) return;
    }

    busyId.value = user.id;

    router.put(
        route('admin.accounts.status', user.id),
        { status },
        {
            preserveScroll: true,
            onError: (errors) =>
                showNotice('bad', errors.status || 'Something went wrong. Please try again.', 3000),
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

/* ----- Popups: Vuetify <v-dialog> -----
   Each one is opened and closed with a v-model boolean. Both are `persistent`
   (typed data), so only the Cancel button or a successful save closes them.
   @after-enter focuses the field once the content exists; @after-leave cleans up. */

/* ----- Reset password popup ----- */
const resetOpen = ref(false);
const resetUser = ref(null); // the row the popup is for
const resetForm = useForm({ new_password: '' });
const resetShow = ref(false);
const resetInput = ref(null);

function openReset(user) {
    resetUser.value = user;
    resetForm.reset();
    resetForm.clearErrors();
    resetShow.value = false;
    resetOpen.value = true;
}

function closeReset() {
    resetOpen.value = false;
}

function onResetEntered() {
    resetInput.value?.focus();
}

// Runs after the dialog finished closing (Cancel or a successful save)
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
const addOpen = ref(false);
const addForm = useForm({ name: '', email: '', password: '' });
const addShow = ref(false);
const addNameInput = ref(null);

function openAdd() {
    addForm.reset();
    addForm.clearErrors();
    addShow.value = false;
    addOpen.value = true;
}

function closeAdd() {
    addOpen.value = false;
}

function onAddEntered() {
    addNameInput.value?.focus();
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

onBeforeUnmount(() => {
    clearTimeout(noticeTimer);

    // leaving this page (logout or another page): the next visit starts with an empty search
    forgetSearch();
});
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
            <v-card
                v-for="c in cards"
                :key="c.key"
                class="filter-card"
                elevation="0"
                role="button"
                tabindex="0"
                :aria-pressed="card === c.key"
                :style="{ '--tone': c.tone }"
                @click="selectCard(c.key)"
                @keydown.enter.prevent="selectCard(c.key)"
                @keydown.space.prevent="selectCard(c.key)"
            >
                <span class="bar" aria-hidden="true"></span>
                <span class="count">{{ c.count }}</span>
                <span class="name">{{ c.label }}</span>
                <span class="hint">{{ c.hint }}</span>
            </v-card>
        </div>

        <div v-if="notice.text" class="banner" :class="notice.type" :role="notice.type === 'bad' ? 'alert' : 'status'">
            {{ notice.text }}
        </div>

        <v-card class="toolbar" elevation="0">
            <v-text-field
                :model-value="searchBox"
                class="acc-search toolbar-field"
                type="search"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="primary"
                bg-color="surface"
                hide-details
                prepend-inner-icon="mdi-magnify"
                placeholder="Search name, email or role..."
                aria-label="Search accounts"
                autocomplete="off"
                @update:model-value="onSearch"
            />

            <div class="tools">
                <div class="per-page">
                    <span>Show</span>
                    <v-select
                        v-model="filters.perPage"
                        class="acc-per-page toolbar-field toolbar-field--sm"
                        :items="PER_PAGE_OPTIONS"
                        variant="outlined"
                        density="compact"
                        rounded="lg"
                        color="primary"
                        bg-color="surface"
                        hide-details
                        aria-label="Rows per page"
                    />
                    <span>per page</span>
                </div>
                <v-btn class="text-none" color="primary" variant="flat" rounded="lg" @click="openAdd">
                    + Add account
                </v-btn>
            </div>
        </v-card>

        <v-card class="panel" elevation="0">
            <div class="panel-head">
                <i class="dot"></i>
                <h2>All accounts</h2>
                <span>{{ rows.length }} total</span>
            </div>

            <div v-if="rows.length === 0" class="empty">No records found!</div>

            <v-data-table
                v-else
                class="vtable"
                :headers="headers"
                :items="numbered"
                item-value="id"
                :page="view.current"
                :items-per-page="filters.perPage"
                :mobile="false"
                density="comfortable"
                hover
                @update:page="page = $event"
            >
                <template #item.account="{ item: r }">
                    <div class="who" :class="{ off: !r.isActive }">
                        <span class="avatar">{{ r.initials }}</span>
                        <span>
                            <strong>
                                {{ r.label }}
                                <span v-if="r.is_me" class="you">(you)</span>
                            </strong>
                            <small>{{ r.email }}</small>
                        </span>
                    </div>
                </template>

                <template #item.role="{ item: r }">
                    <span class="badge" :class="r.isAdmin ? 'role-admin' : 'role-staff'">{{ r.role }}</span>
                </template>

                <template #item.status="{ item: r }">
                    <span class="badge" :class="r.isActive ? 'badge-active' : 'badge-inactive'">
                        <i></i>{{ r.status }}
                    </span>
                </template>

                <template #item.actions="{ item: r }">
                    <div class="actions">
                        <!-- a disabled button gets no hover, so the tooltip sits on the wrapper -->
                        <span v-if="r.is_me" title="You can't deactivate your own account.">
                            <v-btn class="text-none" color="primary" variant="flat" rounded="lg" disabled>
                                Make inactive
                            </v-btn>
                        </span>
                        <v-btn
                            v-else-if="r.isActive"
                            class="text-none"
                            color="primary"
                            variant="flat"
                            rounded="lg"
                            :disabled="busyId !== null"
                            @click="setStatus(r, 'Inactive')"
                        >
                            Make Inactive
                        </v-btn>
                        <v-btn
                            v-else
                            class="text-none"
                            color="primary"
                            variant="flat"
                            rounded="lg"
                            :disabled="busyId !== null"
                            @click="setStatus(r, 'Active')"
                        >
                            Make Active
                        </v-btn>

                        <v-btn
                            class="btn-light text-none"
                            color="primary"
                            variant="outlined"
                            rounded="lg"
                            @click="openReset(r)"
                        >
                            Reset password
                        </v-btn>
                    </div>
                </template>

                <template #no-data>
                    <div class="no-results">No accounts match your search.</div>
                </template>

                <template #bottom>
                    <div v-if="filtered.length > 0" class="pager">
                        <span class="pager-info">{{ info }}</span>
                        <v-pagination
                            class="pager-nav"
                            :model-value="view.current"
                            :length="view.pages"
                            :total-visible="5"
                            density="comfortable"
                            variant="outlined"
                            rounded="lg"
                            active-color="primary"
                            active-variant="flat"
                            @update:model-value="page = $event"
                        />
                    </div>
                </template>
            </v-data-table>
        </v-card>

        <!-- Add account popup -->
        <v-dialog
            v-model="addOpen"
            persistent
            max-width="400"
            scrim="#0d1b38"
            opacity="0.55"
            @after-enter="onAddEntered"
            @after-leave="onAddClosed"
        >
            <v-card class="popup-card" rounded="xl">
                <form @submit.prevent="submitAdd" autocomplete="off" novalidate>
                    <div class="popup-head">
                        <span class="avatar">+</span>
                        <div>
                            <h3 id="add-title">Add new account</h3>
                            <p>Role: employee &middot; Status: Active</p>
                        </div>
                    </div>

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
                            <label for="add-name">Name</label>
                            <v-text-field
                                id="add-name"
                                ref="addNameInput"
                                v-model="addForm.name"
                                :error-messages="addForm.errors.name"
                                maxlength="100"
                                aria-label="Name"
                                @update:model-value="addForm.clearErrors('name')"
                            />
                        </div>

                        <div class="fld">
                            <label for="add-email">Email</label>
                            <v-text-field
                                id="add-email"
                                v-model="addForm.email"
                                :error-messages="addForm.errors.email"
                                type="email"
                                maxlength="255"
                                aria-label="Email"
                                @update:model-value="addForm.clearErrors('email')"
                            />
                        </div>

                        <div class="fld">
                            <label for="add-password">Password</label>
                            <v-text-field
                                id="add-password"
                                v-model="addForm.password"
                                :error-messages="addForm.errors.password"
                                :type="addShow ? 'text' : 'password'"
                                autocomplete="new-password"
                                aria-label="Password"
                                @update:model-value="addForm.clearErrors('password')"
                            >
                                <template #append-inner>
                                    <v-btn
                                        class="toggle text-none"
                                        type="button"
                                        variant="text"
                                        size="small"
                                        density="compact"
                                        aria-controls="add-password"
                                        @click="addShow = !addShow"
                                    >
                                        {{ addShow ? 'Hide' : 'Show' }}
                                    </v-btn>
                                </template>
                            </v-text-field>
                            <div class="hint-row">
                                <span>At least 8 characters.</span>
                                <v-btn
                                    class="link text-none"
                                    type="button"
                                    variant="text"
                                    size="small"
                                    density="compact"
                                    @click="(addForm.password = generatePassword()), (addShow = true)"
                                >
                                    Generate one
                                </v-btn>
                            </div>
                        </div>

                        <div class="popup-actions">
                            <v-btn
                                class="btn-cancel text-none"
                                type="button"
                                variant="outlined"
                                @click="closeAdd"
                            >
                                Cancel
                            </v-btn>
                            <v-btn class="btn-go text-none" type="submit" :disabled="addForm.processing">
                                {{ addForm.processing ? 'Creating…' : 'Create account' }}
                            </v-btn>
                        </div>
                    </v-defaults-provider>
                </form>
            </v-card>
        </v-dialog>

        <!-- Reset password popup (one for every row; the button fills in who it is for) -->
        <v-dialog
            v-model="resetOpen"
            persistent
            max-width="400"
            scrim="#0d1b38"
            opacity="0.55"
            @after-enter="onResetEntered"
            @after-leave="onResetClosed"
        >
            <v-card v-if="resetUser" class="popup-card" rounded="xl" width="500">
                <form @submit.prevent="submitReset" autocomplete="off" novalidate>
                    <div class="popup-head">
                        <span class="avatar">{{ resetUser.initials }}</span>
                        <div>
                            <h3 id="popup-title">Reset password</h3>
                            <p>{{ resetUser.label }}</p>
                        </div>
                    </div>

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
                        <v-text-field
                            ref="resetInput"
                            v-model="resetForm.new_password"
                            :error-messages="resetForm.errors.new_password"
                            :type="resetShow ? 'text' : 'password'"
                            placeholder="New password"
                            autocomplete="new-password"
                            aria-label="New password"
                            @update:model-value="resetForm.clearErrors('new_password')"
                        >
                            <template #append-inner>
                                <v-btn
                                    class="toggle text-none"
                                    type="button"
                                    variant="text"
                                    size="small"
                                    density="compact"
                                    @click="resetShow = !resetShow"
                                >
                                    {{ resetShow ? 'Hide' : 'Show' }}
                                </v-btn>
                            </template>
                        </v-text-field>
                        <div class="hint-row">
                            <span>At least 8 characters.</span>
                            <v-btn
                                class="link text-none"
                                type="button"
                                variant="text"
                                size="small"
                                density="compact"
                                @click="(resetForm.new_password = generatePassword()), (resetShow = true)"
                            >
                                Generate one
                            </v-btn>
                        </div>

                        <div class="popup-actions">
                            <v-btn
                                class="btn-cancel text-none"
                                type="button"
                                variant="outlined"
                                @click="closeReset"
                            >
                                Cancel
                            </v-btn>
                            <v-btn class="btn-go text-none" type="submit" :disabled="resetForm.processing">
                                {{ resetForm.processing ? 'Saving…' : 'Save password' }}
                            </v-btn>
                        </div>
                    </v-defaults-provider>
                </form>
            </v-card>
        </v-dialog>
    </AdminLayout>
</template>

<style scoped>
/* ----- Filter cards (v-card; the old button.tab look) ----- */
.filter-card {
    position: relative;
    padding: 18px 22px;
    border: 1px solid var(--line);
    border-radius: 14px;
    background: var(--surface);
    box-shadow: 0 6px 18px rgba(20, 39, 78, 0.08);
    color: var(--ink);
    text-align: left;
    overflow: hidden;
    cursor: pointer;
    transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
}

.filter-card:hover {
    transform: translateY(-2px);
}

.filter-card[aria-pressed='true'] {
    border-color: var(--tone);
    box-shadow: 0 10px 26px rgba(20, 39, 78, 0.14), 0 0 0 1px var(--tone);
}

.filter-card:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

.filter-card .bar {
    position: absolute;
    left: 0;
    right: 0;
    top: 0;
    height: 4px;
    background: var(--tone);
    opacity: 0.25;
    transition: opacity 0.15s ease;
}

.filter-card[aria-pressed='true'] .bar {
    opacity: 1;
}

.filter-card .count {
    display: block;
    font-size: 34px;
    font-weight: 700;
    line-height: 1.1;
    letter-spacing: -0.02em;
}

.filter-card[aria-pressed='true'] .count {
    color: var(--tone);
}

.filter-card .name {
    display: block;
    margin-top: 4px;
    font-size: 15px;
    font-weight: 600;
}

.filter-card .hint {
    display: block;
    color: var(--muted);
    font-size: 13px;
}

/* ----- Search and rows per page ----- */
.acc-search {
    flex: 1 1 280px;
    max-width: 420px;
}

.acc-per-page {
    width: 104px;
    flex: none;
}

/* ----- Table: Account takes the free width, Role and Status a quarter each ----- */
.vtable :deep(table) {
    min-width: 920px; /* the wrapper scrolls sideways on narrow screens */
}

.vtable :deep(th.last),
.vtable :deep(td.last) {
    width: 260px;
    white-space: nowrap;
}

.vtable :deep(th.col-account),
.vtable :deep(td.col-account) {
    width: 32%;
}

.vtable :deep(th.col-role),
.vtable :deep(td.col-role),
.vtable :deep(th.col-status),
.vtable :deep(td.col-status) {
    width: 24%;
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

/* inactive account: greyed avatar and name */
.who.off .avatar {
    background: #c9d0e0;
    color: #fff;
}

.who.off strong {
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

.actions > span {
    display: inline-flex;
}

/* "Reset password" reuses the global .admin .btn-light look; no extra hover layer */
.actions :deep(.btn-light .v-btn__overlay),
.actions :deep(.btn-light .v-btn__underlay) {
    display: none;
}

/* ----- Pager (same look as Pagination.vue) ----- */
.pager {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    padding: 14px 22px;
    border-top: 1px solid var(--line);
    background: #fbfcfe;
}

.pager-info {
    color: var(--muted);
    font-size: 13px;
}

.pager-nav {
    flex: none;
    width: auto;
}

/* With one page Vuetify disables the current button; the navy look comes from app.css,
   this only stops the admin 0.45 disabled opacity from fading it. */
.pager-nav :deep(.v-pagination__item--is-active .v-btn) {
    opacity: 1;
}

@media (max-width: 760px) {
    .filter-card {
        padding: 12px;
    }

    .filter-card .count {
        font-size: 24px;
    }

    .filter-card .name {
        font-size: 13px;
    }

    .filter-card .hint {
        display: none;
    }

    .acc-search {
        max-width: none;
    }

    .pager {
        padding: 12px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .filter-card,
    .filter-card .bar {
        transition: none;
    }
}

/* ----- Popups (<v-dialog> + <v-card>) -----
   v-dialog moves its content outside .admin, so the colors, font and the .btn look
   from AdminLayout (every rule there starts with .admin) are set here on the card. */
.popup-card {
    --navy: #14274e;
    --ink: #1c2540;
    --muted: #6b7694;
    --gold: #d4a53a;
    --danger: #b42318;

    padding: 26px;
    overflow-y: auto;
    background: #fff;
    color: var(--ink);
    border-radius: 14px;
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

.fld {
    margin-bottom: 14px;
}

.fld label {
    display: block;
    margin-bottom: 6px;
    font-size: 13px;
    font-weight: 600;
}

/* ----- v-text-field: one navy border on focus, nothing else -----
   app.css draws the focus border on .v-field itself (navy) plus a gold glow, and the
   @tailwindcss/forms rules can put a blue ring on the native <input>. Here the glow is
   switched off and the native input never draws its own border, outline or ring, so the
   only thing that changes on focus is the field border turning navy (like CheckLoginPage). */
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

.popup-card :deep(.v-field__input input::placeholder) {
    color: #9aa3b8;
    opacity: 1;
}

.popup-card :deep(.v-messages__message) {
    color: var(--danger);
    font-size: 12px;
    font-weight: 500;
}

/* ----- Show / Hide: inside the field, right end, vertically centered, no divider ----- */
.popup-card :deep(.v-field__append-inner) {
    align-self: stretch;
    align-items: center;
    padding: 0 8px 0 0; /* small gap to the right border */
    border: 0;
}

.popup-card .toggle.v-btn {
    height: 28px;
    min-width: 0;
    margin: 0;
    padding: 0 10px;
    border: 0;
    border-radius: 6px;
    box-shadow: none;
    outline: none;
    color: var(--navy);
    font-size: 13px;
    font-weight: 600;
    letter-spacing: normal;
    line-height: 1;
}

.popup-card .toggle.v-btn:hover {
    background: #eef1f6;
}

/* keyboard focus: a light gray background instead of the gold outline */
.popup-card .toggle.v-btn:focus-visible,
.popup-card .link.v-btn:focus-visible {
    outline: none;
    background: #eef1f6;
}

.popup-card .toggle.v-btn :deep(.v-btn__overlay),
.popup-card .toggle.v-btn :deep(.v-btn__underlay),
.popup-card .link.v-btn :deep(.v-btn__overlay),
.popup-card .link.v-btn :deep(.v-btn__underlay) {
    display: none;
}

/* ----- Hint row: hint on the left, "Generate one" flush with the right edge ----- */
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

.popup-card .link.v-btn {
    height: 24px;
    min-width: 0;
    margin: 0;
    padding: 0;
    border-radius: 4px;
    color: var(--navy);
    font-size: 12px;
    font-weight: 600;
    letter-spacing: normal;
    text-decoration: underline;
}

.popup-actions {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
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
    opacity: 0.45;
}
</style>
