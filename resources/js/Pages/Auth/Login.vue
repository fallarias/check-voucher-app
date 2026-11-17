<script setup>
import { ref } from 'vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

defineProps({
    canResetPassword: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const showPassword = ref(false);

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Log in" />

        <h1>Sign in</h1>
        <p class="sub">Use your account to manage vouchers.</p>

        <div v-if="status" class="notice notice-success" role="status">
            {{ status }}
        </div>

        <div v-if="form.errors.email || form.errors.password" class="notice" role="alert">
            {{ form.errors.email || form.errors.password }}
        </div>

        <form @submit.prevent="submit" novalidate>
            <div class="field">
                <label for="email">Email</label>
                <input
                    id="email"
                    type="email"
                    v-model="form.email"
                    autocomplete="username"
                    autofocus
                    required
                />
            </div>

            <div class="field">
                <label for="password">Password</label>
                <div class="pw">
                    <input
                        id="password"
                        :type="showPassword ? 'text' : 'password'"
                        v-model="form.password"
                        autocomplete="current-password"
                        required
                    />
                    <button
                        type="button"
                        class="toggle"
                        aria-controls="password"
                        @click="showPassword = !showPassword"
                    >
                        {{ showPassword ? 'Hide' : 'Show' }}
                    </button>
                </div>
            </div>

            <!-- <div class="row">
                <label class="remember">
                    <input type="checkbox" name="remember" v-model="form.remember" />
                    <span>Remember me</span>
                </label>

                <Link v-if="canResetPassword" :href="route('password.request')" class="forgot">
                    Forgot your password?
                </Link>
            </div> -->

            <button type="submit" class="btn" :disabled="form.processing">
                {{ form.processing ? 'Signing in…' : 'Sign in' }}
            </button>
        </form>

        <div class="divider"><span>or</span></div>

        <!-- Change 'display.check_login' to the name of your voucher form route -->
        <Link :href="route('display.check_login')" class="alt">Submit a voucher</Link>
    </GuestLayout>
</template>

<style scoped>
h1 {
    margin: 0;
    font-size: 24px;
    font-weight: 700;
    letter-spacing: -0.01em;
}

.sub {
    margin: 6px 0 24px;
    color: var(--muted);
    font-size: 14px;
}

.notice {
    margin: 0 0 18px;
    padding: 11px 14px;
    border: 1px solid #f5c2be;
    border-radius: 10px;
    background: var(--danger-soft);
    color: var(--danger);
    font-weight: 500;
}

.notice-success {
    border-color: #abefc6;
    background: var(--success-soft);
    color: var(--success);
}

.field {
    margin-bottom: 18px;
}

label {
    display: block;
    margin-bottom: 6px;
    font-size: 13px;
    font-weight: 600;
}

input[type='email'],
input[type='text'],
input[type='password'] {
    width: 100%;
    padding: 11px 12px;
    border: 1px solid #cfd6e4;
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

input[type='email']:hover,
input[type='text']:hover,
input[type='password']:hover {
    border-color: #aeb8cf;
}

input[type='email']:focus,
input[type='text']:focus,
input[type='password']:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: 0 0 0 3px rgba(212, 165, 58, 0.35);
}

.pw {
    position: relative;
}

.pw input {
    padding-right: 64px;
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

.toggle:focus-visible,
.btn:focus-visible,
.forgot:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

.row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 18px;
}

.remember {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0;
    font-weight: 500;
    color: var(--muted);
    cursor: pointer;
}

.remember input {
    width: 16px;
    height: 16px;
    margin: 0;
    accent-color: var(--navy);
}

.forgot {
    color: var(--navy);
    font-size: 13px;
    font-weight: 600;
    text-decoration: underline;
    border-radius: 4px;
}

.forgot:hover {
    color: #1f3a73;
}

.btn {
    width: 100%;
    padding: 12px 16px;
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
    transform: scale(0.98);
}

.btn:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

/* ----- "or" divider and the secondary button under Sign in ----- */
.divider {
    display: flex;
    align-items: center;
    gap: 12px;
    margin: 18px 0;
    color: var(--muted);
    font-size: 13px;
}

.divider::before,
.divider::after {
    content: '';
    flex: 1;
    height: 1px;
    background: var(--line);
}

.alt {
    display: block;
    width: 100%;
    padding: 12px 16px;
    border: 1px solid #cfd6e4;
    border-radius: 8px;
    background: #fff;
    color: var(--navy);
    font: inherit;
    font-weight: 600;
    text-align: center;
    text-decoration: none;
    transition: background 0.15s ease, border-color 0.15s ease, transform 0.1s ease;
}

.alt:hover {
    background: #f3f5fa;
    border-color: var(--navy);
}

.alt:active {
    transform: scale(0.98);
}

.alt:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}
</style>
