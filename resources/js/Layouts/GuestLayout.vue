<script setup>
import { Head, Link } from '@inertiajs/vue3';
</script>

<template>
    <Head>
        <link rel="preconnect" href="https://fonts.googleapis.com" />
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin="anonymous" />
        <link
            href="https://fonts.googleapis.com/css2?family=Public+Sans:wght@400;500;600;700&display=swap"
            rel="stylesheet"
        />
    </Head>

    <div class="guest">
        <div class="guest-card">
            <Link href="/" class="mark" aria-label="Home">
                <svg
                    width="26"
                    height="26"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.8"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                >
                    <path d="M7 3h8l4 4v14H7z" />
                    <path d="M15 3v4h4" />
                    <path d="m10 14 2 2 3.5-4" />
                </svg>
            </Link>

            <slot />
        </div>
    </div>
</template>

<style scoped>
.guest {
    --navy: #14274e;
    --navy-deep: #0d1b38;
    --ink: #1c2540;
    --muted: #6b7694;
    --line: #e4e8f0;
    --surface: #ffffff;
    --gold: #d4a53a;
    --danger: #b42318;
    --danger-soft: #fdeceb;
    --success: #067647;
    --success-soft: #ecfdf3;

    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px 16px;
    background:
        radial-gradient(900px 420px at 80% -10%, rgba(212, 165, 58, 0.2), transparent 70%),
        linear-gradient(160deg, var(--navy) 0%, var(--navy-deep) 100%);
    color: var(--ink);
    font-family: 'Public Sans', 'Segoe UI', system-ui, -apple-system, Arial, sans-serif;
    font-size: 14px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
}

.guest-card {
    width: 100%;
    max-width: 400px;
    background: var(--surface);
    border-radius: 16px;
    border-top: 4px solid var(--gold);
    box-shadow: 0 24px 60px rgba(5, 12, 30, 0.45);
    padding: 36px 32px 32px;
}

.mark {
    display: grid;
    place-items: center;
    width: 52px;
    height: 52px;
    margin: 0 0 18px;
    border-radius: 14px;
    background: var(--navy);
    color: var(--gold);
}

.mark:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

@media (max-width: 420px) {
    .guest-card {
        padding: 28px 20px 24px;
    }
}
</style>
