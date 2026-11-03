<script setup>
import { computed } from 'vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { PER_PAGE_OPTIONS, useListFilters } from '@/composables/useListFilters';

// Props from Admin\VoucherLogController@index:
//   pipeline: { key, label, hint, count, total }[]
//   logs:     { id, name, role, message, type, particulars, date, ago }[]
//   today:    string
const props = defineProps({
    pipeline: { type: Array, default: () => [] },
    logs: { type: Array, default: () => [] },
    today: { type: String, default: '' },
});

const { filters, searchBox, page, matchesTerms, paginate } = useListFilters('logFilters');

// One accent color per stage (the keys are the voucher statuses)
const TONES = {
    waiting: 'var(--waiting)',
    received: 'var(--received)',
    'to be advise': 'var(--advice)',
    release: 'var(--completed)',
};

// Color of the Type badge
function badgeClass(type) {
    switch (String(type ?? '').toLowerCase().trim()) {
        case 'new voucher':
            return 'badge-waiting';
        case 'processing voucher':
            return 'badge-processing';
        case 'for advice':
        case 'to be advise':
            return 'badge-advice';
        case 'releasing':
            return 'badge-released';
        default:
            return 'badge-default';
    }
}

const money = (n) =>
    Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const rows = computed(() =>
    props.logs.map((l) => ({
        ...l,
        text: [l.name, l.message, l.type, l.particulars, l.date.split(' · ')[0]]
            .join(' ')
            .toLowerCase(),
    })),
);

const filtered = computed(() => rows.value.filter((r) => matchesTerms(r.text)));
const view = computed(() => paginate(filtered.value));
</script>

<template>
    <AdminLayout
        title="Voucher Logs"
        subtitle="Activity history of every voucher, from submission to release."
        :today="today"
        :back-href="route('display.admin_manage_accounts')"
        back-label="Manage Accounts"
    >
        <div class="tabs wrap-2">
            <div
                v-for="stage in pipeline"
                :key="stage.key"
                class="tab static"
                :style="{ '--tone': TONES[stage.key] }"
            >
                <span class="count">{{ stage.count }}</span>
                <span class="name">{{ stage.label }}</span>
                <span class="hint">{{ stage.hint }}</span>
                <div class="money">
                    &#8369;{{ money(stage.total) }}
                    <small>total amount</small>
                </div>
            </div>
        </div>

        <div v-if="logs.length" class="toolbar">
            <label class="search">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="7" />
                    <path d="m20 20-3.5-3.5" />
                </svg>
                <input
                    type="search"
                    class="search-input"
                    v-model="searchBox"
                    placeholder="Search name, message, type or voucher..."
                    aria-label="Search logs"
                    autocomplete="off"
                />
            </label>

            <label class="per-page">
                <span>Show</span>
                <select v-model.number="filters.perPage" class="per-page-select" aria-label="Rows per page">
                    <option v-for="n in PER_PAGE_OPTIONS" :key="n" :value="n">{{ n }}</option>
                </select>
                <span>per page</span>
            </label>
        </div>

        <section class="panel">
            <div class="panel-head">
                <i class="dot"></i>
                <h2>All activity</h2>
                <span>{{ logs.length }} total</span>
            </div>

            <div v-if="logs.length === 0" class="empty">No records found!</div>

            <template v-else>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th class="num">#</th>
                                <th>Name</th>
                                <th>Role</th>
                                <th>Message</th>
                                <th>Type</th>
                                <th>Voucher</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(r, i) in view.items" :key="r.id">
                                <td class="num">{{ view.start + i + 1 }}</td>
                                <td>{{ r.name }}</td>
                                <td><span class="by-system">{{ r.role }}</span></td>
                                <td>{{ r.message }}</td>
                                <td><span class="badge" :class="badgeClass(r.type)">{{ r.type }}</span></td>
                                <td>{{ r.particulars }}</td>
                                <td>
                                    <div class="date-main">{{ r.date }}</div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="filtered.length === 0" class="no-results">No logs match your search.</div>

                <Pagination
                    v-model:page="page"
                    :per-page="filters.perPage"
                    :count="filtered.length"
                    :total="rows.length"
                />
            </template>
        </section>
    </AdminLayout>
</template>

<style scoped>
.money {
    margin-top: 10px;
    padding-top: 10px;
    border-top: 1px solid var(--line);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

.money small {
    display: block;
    color: var(--muted);
    font-weight: 400;
    font-size: 12px;
}

.by-system {
    color: var(--muted);
    font-style: italic;
}

.date-main {
    font-weight: 600;
    white-space: nowrap;
}

.date-sub {
    color: var(--muted);
    font-size: 12px;
}

table {
    min-width: 900px;
}

.badge-waiting {
    background: #fdf3e0;
    color: #9a6200;
}

.badge-processing {
    background: #e6effb;
    color: #1e4fb3;
}

.badge-advice {
    background: #f1e1ff;
    color: #7a2bb0;
}

.badge-released {
    background: #e3f4ec;
    color: #23805a;
}

.badge-default {
    background: #eceff5;
    color: #55607d;
}
</style>
