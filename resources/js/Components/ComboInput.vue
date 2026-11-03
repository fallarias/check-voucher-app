<script setup>
import { computed, ref } from 'vue';

const props = defineProps({
    modelValue: { type: String, default: '' },
    options: { type: Array, default: () => [] },
    id: { type: String, required: true },
    placeholder: { type: String, default: 'Type or pick from the list' },
    invalid: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue']);

const isOpen = ref(false);
const active = ref(-1);

// Options can be plain strings, or { value, label } when the list should show
// more than what ends up in the input (e.g. "12345 — Juan Dela Cruz" -> "12345").
const normalized = computed(() =>
    props.options.map((o) =>
        o !== null && typeof o === 'object'
            ? { value: String(o.value), label: String(o.label ?? o.value) }
            : { value: String(o), label: String(o) },
    ),
);

const filtered = computed(() => {
    const q = props.modelValue.trim().toLowerCase();
    return q === ''
        ? normalized.value
        : normalized.value.filter(
              (o) => o.label.toLowerCase().includes(q) || o.value.toLowerCase().includes(q),
          );
});

const listId = computed(() => `${props.id}_list`);
const showList = computed(() => isOpen.value && filtered.value.length > 0);

function open() {
    isOpen.value = true;
    active.value = -1;
}

function close() {
    isOpen.value = false;
    active.value = -1;
}

function onInput(e) {
    emit('update:modelValue', e.target.value);
    open();
}

function pick(option) {
    emit('update:modelValue', option.value);
    close();
}

function move(step) {
    if (!isOpen.value) open();
    const n = filtered.value.length;
    if (!n) return;
    active.value = (active.value + step + n) % n;
}

function onEnter(e) {
    // Pick the highlighted option instead of submitting the form
    if (showList.value && active.value >= 0) {
        e.preventDefault();
        pick(filtered.value[active.value]);
    }
}
</script>

<template>
    <div class="combo" :class="{ open: showList }">
        <input
            :id="id"
            type="text"
            autocomplete="off"
            role="combobox"
            :aria-expanded="showList"
            :aria-controls="listId"
            aria-autocomplete="list"
            :aria-invalid="invalid || undefined"
            :placeholder="placeholder"
            :value="modelValue"
            @focus="open"
            @click="open"
            @input="onInput"
            @blur="close"
            @keydown.down.prevent="move(1)"
            @keydown.up.prevent="move(-1)"
            @keydown.enter="onEnter"
            @keydown.esc="close"
        />

        <svg
            class="chev"
            width="16"
            height="16"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2.2"
            stroke-linecap="round"
            stroke-linejoin="round"
            aria-hidden="true"
        >
            <path d="m6 9 6 6 6-6" />
        </svg>

        <ul v-show="showList" :id="listId" class="combo-list" role="listbox">
            <!-- mousedown (not click) so it runs before the input loses focus -->
            <li
                v-for="(option, i) in filtered"
                :key="option.value + option.label"
                role="option"
                :class="{ active: i === active }"
                @mousedown.prevent="pick(option)"
            >
                {{ option.label }}
            </li>
        </ul>
    </div>
</template>

<style scoped>
.combo {
    position: relative;
}

.combo input {
    width: 100%;
    padding: 10px 38px 10px 12px;
    border: 1px solid #cfd6e4;
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.combo input::placeholder {
    color: #a3adc4;
}

.combo input:hover {
    border-color: #aeb8cf;
}

.combo input:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: 0 0 0 3px rgba(212, 165, 58, 0.35);
}

.combo input[aria-invalid='true'] {
    border-color: var(--danger);
}

.chev {
    position: absolute;
    right: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--muted);
    pointer-events: none;
    transition: transform 0.15s ease;
}

.combo.open .chev {
    transform: translateY(-50%) rotate(180deg);
}

.combo-list {
    position: absolute;
    top: calc(100% + 4px);
    left: 0;
    right: 0; /* exactly as wide as the input */
    z-index: 20;
    margin: 0;
    padding: 4px;
    list-style: none;
    max-height: 220px;
    overflow-y: auto;
    background: #fff;
    border: 1px solid var(--line);
    border-radius: 10px;
    box-shadow: 0 10px 26px rgba(20, 39, 78, 0.14);
}

.combo-list li {
    padding: 9px 12px;
    border-radius: 6px;
    cursor: pointer;
}

.combo-list li:hover,
.combo-list li.active {
    background: #eef1f6;
}

@media (prefers-reduced-motion: reduce) {
    .chev {
        transition: none;
    }
}
</style>
