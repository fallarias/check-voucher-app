import { onBeforeUnmount, reactive, ref, watch } from 'vue';

export const PER_PAGE_OPTIONS = [10, 20, 50, 100, 200, 500];

/**
 * Search box + rows-per-page + current page for a table that is filtered in the browser.
 * The search text and page size are remembered only while this browser tab stays open.
 */
export function useListFilters(storageKey) {
    let saved = {};
    try {
        saved = JSON.parse(sessionStorage.getItem(storageKey) || '{}');
    } catch {
        saved = {};
    }

    const filters = reactive({
        query: typeof saved.query === 'string' ? saved.query : '',
        perPage: PER_PAGE_OPTIONS.includes(saved.perPage) ? saved.perPage : 10,
    });

    const searchBox = ref(filters.query); // what is typed
    const page = ref(1);

    // Apply the typed text 150ms after the last key press
    let timer;
    watch(searchBox, (v) => {
        clearTimeout(timer);
        timer = setTimeout(() => (filters.query = v.trim()), 150);
    });

    watch(
        () => [filters.query, filters.perPage],
        () => {
            try {
                sessionStorage.setItem(storageKey, JSON.stringify(filters));
            } catch {
                /* storage can be unavailable */
            }
            page.value = 1;
        },
    );

    onBeforeUnmount(() => clearTimeout(timer));

    /** `text` must already be lower case. Every word typed has to appear in it. */
    const matchesTerms = (text) =>
        filters.query
            .toLowerCase()
            .split(/\s+/)
            .filter(Boolean)
            .every((t) => text.includes(t));

    /** Slice one page out of an already filtered list. */
    function paginate(list) {
        const pages = Math.max(1, Math.ceil(list.length / filters.perPage));
        const current = Math.min(Math.max(page.value, 1), pages);
        const start = (current - 1) * filters.perPage;

        return { items: list.slice(start, start + filters.perPage), pages, current, start };
    }

    return { filters, searchBox, page, matchesTerms, paginate };
}
