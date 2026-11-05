<script setup>
import { computed, ref } from 'vue';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    maxWidth: {
        type: String,
        default: '2xl',
    },
    closeable: {
        type: Boolean,
        default: true,
    },
});

const emit = defineEmits(['close']);
const card = ref(null);

// Same sizes as the old Tailwind sm:max-w-* classes
const maxWidthPx = computed(
    () => ({ sm: 384, md: 448, lg: 512, xl: 576, '2xl': 672 })[props.maxWidth] ?? 672,
);

// Click outside / Esc: ask the parent to close (it owns `show`), like before
function onUpdate(value) {
    if (!value && props.closeable) {
        emit('close');
    }
}

// Focus the first field once the content exists (the old <dialog> did this on its own)
function onEntered() {
    const el = card.value?.$el;
    if (!el) return;

    const active = document.activeElement;
    if (active && el.contains(active) && active.matches('input, textarea, select')) return;

    el.querySelector('input, textarea, select')?.focus();
}
</script>

<template>
    <v-dialog
        :model-value="show"
        :max-width="maxWidthPx"
        :persistent="!closeable"
        scrollable
        scrim="#6b7280"
        opacity="0.75"
        @update:model-value="onUpdate"
        @after-enter="onEntered"
    >
        <v-card ref="card" class="!overflow-y-auto" rounded="lg">
            <slot />
        </v-card>
    </v-dialog>
</template>
