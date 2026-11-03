<script setup>
import { computed, watch } from 'vue';

const props = defineProps({
    page: { type: Number, default: 1 },
    perPage: { type: Number, default: 10 },
    count: { type: Number, default: 0 }, // rows that match the search
    total: { type: Number, default: 0 }, // rows before searching
});

const emit = defineEmits(['update:page']);

const pages = computed(() => Math.max(1, Math.ceil(props.count / props.perPage)));
const current = computed(() => Math.min(Math.max(props.page, 1), pages.value));
const start = computed(() => (current.value - 1) * props.perPage);

// If rows disappear and the page no longer exists, step back
watch(
    current,
    (v) => {
        if (v !== props.page) emit('update:page', v);
    },
    { immediate: true },
);

// 1 ... 4 5 6 ... 20
const items = computed(() => {
    const last = pages.value;
    const cur = current.value;
    const nums = [...new Set([1, last, cur - 1, cur, cur + 1])]
        .filter((n) => n >= 1 && n <= last)
        .sort((a, b) => a - b);

    const out = [];
    nums.forEach((n, i) => {
        if (i && n - nums[i - 1] > 1) out.push('…');
        out.push(n);
    });
    return out;
});

const info = computed(() => {
    const to = Math.min(start.value + props.perPage, props.count);
    let text = `Showing ${start.value + 1}–${to} of ${props.count}`;
    if (props.count !== props.total) text += ` (filtered from ${props.total})`;
    return text;
});
</script>

<template>
    <div v-if="count > 0" class="pager">
        <span class="pager-info">{{ info }}</span>
        <div class="pager-nav">
            <button type="button" class="pg-btn" :disabled="current === 1" @click="emit('update:page', current - 1)">
                Prev
            </button>

            <template v-for="(p, i) in items" :key="i">
                <span v-if="p === '…'" class="pg-gap">…</span>
                <button
                    v-else
                    type="button"
                    class="pg-btn"
                    :class="{ active: p === current }"
                    :aria-current="p === current ? 'page' : undefined"
                    @click="emit('update:page', p)"
                >
                    {{ p }}
                </button>
            </template>

            <button type="button" class="pg-btn" :disabled="current === pages" @click="emit('update:page', current + 1)">
                Next
            </button>
        </div>
    </div>
</template>

<style scoped>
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
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}

.pg-btn {
    min-width: 36px;
    padding: 7px 10px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    transition: border-color 0.15s ease, color 0.15s ease, background 0.15s ease;
}

.pg-btn:hover:not(:disabled) {
    border-color: var(--navy);
    color: var(--navy);
}

.pg-btn.active {
    background: var(--navy);
    border-color: var(--navy);
    color: #fff;
}

.pg-btn:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}

.pg-btn:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

.pg-gap {
    color: var(--muted);
    padding: 0 4px;
}

@media (max-width: 760px) {
    .pager {
        padding: 12px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .pg-btn {
        transition: none;
    }
}
</style>
