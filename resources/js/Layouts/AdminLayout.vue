<script setup>
import { Head, router } from '@inertiajs/vue3';

const props = defineProps({
    title: { type: String, required: true },
    subtitle: { type: String, default: '' },
    today: { type: String, default: '' },
    backHref: { type: String, default: '' },
    backLabel: { type: String, default: '' },
});

// The back button keeps a real href (right-click / open in new tab still work),
// but a normal click goes through Inertia so the page does not reload.
function goBack(e) {
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button > 0) return;
    e.preventDefault();
    router.visit(props.backHref);
}

// Was <Link method="post" as="button">: same request, same result
function signOut() {
    router.post(route('logout'));
}
</script>

<template>
    <Head :title="title">
        <link rel="preconnect" href="https://fonts.googleapis.com" />
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin="anonymous" />
        <link
            href="https://fonts.googleapis.com/css2?family=Public+Sans:wght@400;500;600;700&display=swap"
            rel="stylesheet"
        />
    </Head>

    <div class="admin">
        <header class="hero">
            <div class="container">
                <div>
                    <h1>{{ title }}</h1>
                    <p>{{ subtitle }}</p>
                </div>
                <div class="today">
                    <span>{{ today }}</span>
                    <v-btn
                        v-if="backHref"
                        class="ghost text-none"
                        variant="outlined"
                        color="white"
                        rounded="lg"
                        :href="backHref"
                        @click="goBack"
                    >
                        &larr; {{ backLabel }}
                    </v-btn>
                    <v-btn
                        class="ghost text-none"
                        variant="outlined"
                        color="white"
                        rounded="lg"
                        @click="signOut"
                    >
                        Sign out
                    </v-btn>
                </div>
            </div>
        </header>

        <main class="container">
            <slot />
        </main>
    </div>
</template>

<!--
    Not scoped on purpose: the two admin pages share this look (header band, summary cards,
    toolbar, panel, table, buttons). Every rule starts with .admin so nothing leaks elsewhere.
    ManageAccounts.vue still uses the plain classes (.tab, .toolbar, .search, .per-page,
    .btn, .btn-light ...), so they stay. The block at the bottom is the Vuetify part.
-->
<style>
.admin {
    --navy: #14274e;
    --navy-deep: #0d1b38;
    --ink: #1c2540;
    --muted: #6b7694;
    --line: #e4e8f0;
    --page: #eef1f6;
    --surface: #ffffff;
    --gold: #d4a53a;
    --waiting: #c27a12;
    --received: #2563b8;
    --advice: #7a2bb0;
    --completed: #23805a;
    --completed-soft: #e3f4ec;
    --danger: #b42318;

    min-height: 100vh;
    background: var(--page);
    color: var(--ink);
    font-family: 'Public Sans', 'Segoe UI', system-ui, -apple-system, Arial, sans-serif;
    font-size: 14px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
}

.admin *,
.admin *::before,
.admin *::after {
    box-sizing: border-box;
}

.admin .container {
    max-width: 1600px;
    margin: 0 auto;
    padding: 0 24px;
}

/* ----- Header band ----- */
.admin .hero {
    background:
        radial-gradient(900px 260px at 85% -40%, rgba(212, 165, 58, 0.18), transparent 70%),
        linear-gradient(160deg, var(--navy) 0%, var(--navy-deep) 100%);
    color: #fff;
    padding: 40px 0 96px;
    border-bottom: 3px solid var(--gold);
}

.admin .hero .container {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
}

.admin h1 {
    margin: 0;
    font-size: 28px;
    font-weight: 700;
    letter-spacing: -0.01em;
}

.admin .hero p {
    margin: 6px 0 0;
    color: #b9c4de;
    font-size: 15px;
}

.admin .today {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    color: #b9c4de;
    font-size: 13px;
}

.admin .ghost {
    padding: 9px 16px;
    border: 1px solid rgba(255, 255, 255, 0.35);
    border-radius: 8px;
    background: transparent;
    color: #fff;
    font: inherit;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
    transition: background 0.15s ease;
}

.admin .ghost:hover {
    background: rgba(255, 255, 255, 0.12);
}

/* the old look has no extra hover layer, only the background above */
.admin .ghost .v-btn__overlay,
.admin .ghost .v-btn__underlay {
    display: none;
}

/* ----- Summary cards ----- */
.admin .tabs {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
    margin-top: -62px;
}

.admin .tab {
    --tone: var(--navy);
    position: relative;
    display: block;
    width: 100%;
    padding: 18px 22px;
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 14px;
    box-shadow: 0 6px 18px rgba(20, 39, 78, 0.08);
    color: var(--ink);
    font: inherit;
    text-align: left;
    overflow: hidden;
}

.admin .tab::before {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    top: 0;
    height: 4px;
    background: var(--tone);
    opacity: 0.25;
    transition: opacity 0.15s ease;
}

.admin button.tab {
    cursor: pointer;
    transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
}

.admin button.tab:hover {
    transform: translateY(-2px);
}

.admin .tab[aria-pressed='true'] {
    border-color: var(--tone);
    box-shadow: 0 10px 26px rgba(20, 39, 78, 0.14), 0 0 0 1px var(--tone);
}

.admin .tab[aria-pressed='true']::before,
.admin .tab.static::before {
    opacity: 1;
}

.admin .tab .count {
    display: block;
    font-size: 34px;
    font-weight: 700;
    line-height: 1.1;
    letter-spacing: -0.02em;
}

.admin .tab[aria-pressed='true'] .count,
.admin .tab.static .count {
    color: var(--tone);
}

.admin .tab .name {
    display: block;
    margin-top: 4px;
    font-size: 15px;
    font-weight: 600;
}

.admin .tab .hint {
    display: block;
    color: var(--muted);
    font-size: 13px;
}

/* ----- Banners ----- */
.admin .banner {
    margin-top: 18px;
    padding: 12px 18px;
    border-radius: 10px;
    background: #fff;
    box-shadow: 0 6px 18px rgba(20, 39, 78, 0.08);
    font-weight: 500;
}

.admin .banner.ok {
    border-left: 4px solid var(--completed);
    color: var(--completed);
}

.admin .banner.bad {
    border-left: 4px solid var(--danger);
    color: var(--danger);
}

/* ----- Search + rows per page ----- */
.admin .toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 18px;
    padding: 14px 22px;
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 14px;
    box-shadow: 0 6px 18px rgba(20, 39, 78, 0.06);
}

.admin .tools {
    display: flex;
    align-items: center;
    gap: 16px;
    flex-wrap: wrap;
}

.admin .search {
    position: relative;
    flex: 1 1 280px;
    max-width: 420px;
}

.admin .search svg {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--muted);
    pointer-events: none;
}

.admin .search-input {
    width: 100%;
    padding: 9px 12px 9px 38px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
}

.admin .search-input:focus,
.admin .per-page-select:focus {
    outline: none;
    border-color: var(--navy);
    box-shadow: 0 0 0 3px rgba(20, 39, 78, 0.12);
}

.admin .per-page {
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--muted);
    font-size: 13px;
}

.admin .per-page-select {
    padding: 8px 10px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #fff;
    color: var(--ink);
    font: inherit;
    cursor: pointer;
}

/* ----- Panel + table ----- */
.admin .panel {
    margin: 18px 0 48px;
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 14px;
    box-shadow: 0 6px 18px rgba(20, 39, 78, 0.06);
    overflow: hidden;
}

.admin .panel-head {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 18px 22px;
    border-bottom: 1px solid var(--line);
}

.admin .dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: var(--waiting);
}

.admin .panel-head h2 {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
}

.admin .panel-head span {
    margin-left: auto;
    color: var(--muted);
    font-size: 13px;
}

.admin .table-wrap {
    overflow-x: auto;
}

.admin table {
    width: 100%;
    min-width: 800px;
    border-collapse: collapse;
}

.admin th,
.admin td {
    padding: 14px 10px;
    border-bottom: 1px solid var(--line);
    text-align: center;
    vertical-align: middle;
}

.admin th {
    background: #f7f9fc;
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
}

.admin tbody tr:last-child td {
    border-bottom: 0;
}

.admin tbody tr:hover td {
    background: #f9fbfe;
}

.admin .num {
    width: 52px;
    color: var(--muted);
}

.admin .empty,
.admin .no-results {
    padding: 56px 24px;
    text-align: center;
    color: var(--muted);
}

.admin .badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 12px;
    border-radius: 999px;
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
}

/* ----- Buttons (plain buttons: ManageAccounts and its dialogs still use these) ----- */
.admin .btn {
    padding: 9px 16px;
    border: 0;
    border-radius: 8px;
    background: var(--navy);
    color: #fff;
    font: inherit;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.15s ease, transform 0.1s ease;
}

.admin .btn:hover:not(:disabled) {
    background: #1f3a73;
}

.admin .btn:active:not(:disabled) {
    transform: scale(0.97);
}

.admin .btn:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}

.admin .btn-light {
    background: #fff;
    color: var(--navy);
    border: 1px solid #cfd6e4;
}

.admin .btn-light:hover:not(:disabled) {
    background: #f3f5fa;
}

.admin .tab:focus-visible,
.admin .btn:focus-visible,
.admin .ghost:focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}

/* ----- Vuetify parts on admin pages (v-btn, v-card, v-data-table, fields, pagination) -----
   Same idea as app.css: plain rules, no !important. Everything starts with .admin, and the
   table selectors are written out (.v-table__wrapper > table > tbody > tr > td) so they win
   over the Vuetify cell styles. Page-specific column widths stay in each page. */
.admin .v-btn,
.admin .v-field,
.admin .v-chip,
.admin .v-input,
.admin .v-pagination,
.admin .v-table {
    font-family: inherit;
}

.admin .v-card {
    color: var(--ink);
}

.admin .v-table {
    background: transparent;
    color: var(--ink);
    font-size: 14px;
    line-height: 1.5;
}

/* Vuetify cells have no vertical padding; this restores the original 14px / 10px */
.admin .v-table__wrapper > table > thead > tr > th,
.admin .v-table__wrapper > table > tbody > tr > td {
    height: auto;
    padding: 14px 10px;
    border-bottom: 1px solid var(--line);
    vertical-align: middle;
}

.admin .v-table__wrapper > table > thead > tr > th {
    background: #f7f9fc;
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
}

.admin .v-table__wrapper > table > tbody > tr:last-child > td {
    border-bottom: 0;
}

/* disabled Vuetify buttons on admin pages (the plain .btn above already uses 0.45) */
.admin .v-btn--disabled {
    opacity: 0.45;
}

@media (max-width: 760px) {
    .admin .hero {
        padding: 28px 0 84px;
    }

    .admin h1 {
        font-size: 22px;
    }

    .admin .container {
        padding: 0 12px;
    }

    .admin .tabs {
        gap: 8px;
    }

    .admin .tabs.wrap-2 {
        grid-template-columns: repeat(2, 1fr);
    }

    .admin .tab {
        padding: 12px;
    }

    .admin .tab .count {
        font-size: 24px;
    }

    .admin .tab .name {
        font-size: 13px;
    }

    .admin .tab .hint {
        display: none;
    }

    .admin .toolbar {
        padding: 12px;
    }

    .admin .search {
        max-width: none;
    }
}

@media (prefers-reduced-motion: reduce) {
    .admin .tab,
    .admin .btn,
    .admin .ghost {
        transition: none;
    }
}
</style>
