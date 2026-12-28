<script setup>
// Pill switch of the Processing tab: processing vouchers <-> cancelled vouchers.
//   on = false : navy, "PROCESSING", document icon, knob on the left
//   on = true  : red,  "CANCELLED",  X icon,        knob on the right
// Display only: the parent owns the state and does the request when `toggle` is emitted.
defineProps({
    on: { type: Boolean, default: false },
});

const emit = defineEmits(['toggle']);
</script>

<template>
    <button
        type="button"
        class="switch"
        :class="{ on }"
        role="switch"
        :aria-checked="on"
        aria-label="Show cancelled vouchers"
        @click="emit('toggle')"
    >
        <span class="label" aria-hidden="true">{{ on ? 'CANCELLED' : 'PROCESSING' }}</span>
        <span class="knob" aria-hidden="true">
            <v-icon :icon="on ? 'mdi-close' : 'mdi-file-document-outline'" size="18" />
        </span>
    </button>
</template>

<style scoped>
.switch {
    --w: 150px;
    --h: 38px;
    --knob: 30px;
    --gap: 4px;

    position: relative;
    flex: none;
    width: var(--w);
    height: var(--h);
    padding: 0;
    border: 0;
    border-radius: 999px;
    background: #14274e;
    color: #fff;
    font-family: 'Public Sans', 'Segoe UI', system-ui, -apple-system, Arial, sans-serif;
    cursor: pointer;
    transition: background-color 0.25s ease;
}

.switch.on {
    background: #b42318;
}

.switch:focus-visible {
    outline: 3px solid #d4a53a;
    outline-offset: 2px;
}

/* the label fills the side the knob is not on */
.label {
    position: absolute;
    top: 0;
    bottom: 0;
    left: calc(var(--knob) + var(--gap));
    right: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.04em;
}

.switch.on .label {
    left: 0;
    right: calc(var(--knob) + var(--gap));
}

.knob {
    position: absolute;
    top: var(--gap);
    left: var(--gap);
    display: grid;
    place-items: center;
    width: var(--knob);
    height: var(--knob);
    border-radius: 50%;
    background: #fff;
    color: #14274e;
    box-shadow: 0 2px 6px rgba(5, 12, 30, 0.35);
    transition: transform 0.25s ease, color 0.25s ease;
}

.switch.on .knob {
    color: #b42318;
    transform: translateX(calc(var(--w) - var(--knob) - var(--gap) * 2));
}

@media (prefers-reduced-motion: reduce) {
    .switch,
    .knob {
        transition: none;
    }
}
</style>
