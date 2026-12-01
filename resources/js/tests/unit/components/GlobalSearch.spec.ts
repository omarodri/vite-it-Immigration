import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import type { SearchResponse, SearchResult } from '@/types/search';

const push = vi.fn();
vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }));
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k: string) => k }) }));
vi.mock('@/services/searchService', () => ({ default: { search: vi.fn() } }));

import searchService from '@/services/searchService';
import GlobalSearch from '@/components/layout/GlobalSearch.vue';

const scrumTask = (overrides: Partial<SearchResult> = {}): SearchResult => ({
    id: 42,
    type: 'scrum_task',
    label: 'Renovar permiso',
    description: 'En curso · Laura',
    route: '/apps/scrumboard?task=42',
    meta: { completed: false },
    ...overrides,
});

const response = (results: SearchResult[], query = 'x'): SearchResponse => ({ query, results, totals: {} });

function deferred<T>() {
    let resolve!: (v: T) => void;
    const promise = new Promise<T>((r) => (resolve = r));
    return { promise, resolve };
}

function mountSearch() {
    return mount(GlobalSearch, {
        global: { mocks: { $t: (k: string) => k }, stubs: { IconSearch: true } },
        attachTo: document.body,
    });
}

async function type(wrapper: ReturnType<typeof mountSearch>, value: string) {
    await wrapper.find('input').setValue(value);
    vi.advanceTimersByTime(300);
    await flushPromises();
}

describe('GlobalSearch — Spec 75', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        push.mockClear();
        vi.mocked(searchService.search).mockReset();
    });

    afterEach(() => {
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('renders a scrum task with its own badge and the completed label', async () => {
        vi.mocked(searchService.search).mockResolvedValue(response([scrumTask({ meta: { completed: true } })]));
        const wrapper = mountSearch();

        await type(wrapper, 'renov');

        const option = wrapper.find('[role="option"]');
        expect(option.text()).toContain('search.types.scrum_task');
        expect(option.text()).toContain('Renovar permiso');
        expect(option.text()).toContain('En curso · Laura · search.completed');
        expect(option.find('span').classes()).toContain('bg-dark/10');
    });

    it('does not add the completed label to open tasks', async () => {
        vi.mocked(searchService.search).mockResolvedValue(response([scrumTask()]));
        const wrapper = mountSearch();

        await type(wrapper, 'renov');

        expect(wrapper.find('[role="option"]').text()).not.toContain('search.completed');
    });

    it('Enter on a scrum task navigates to the board with ?task=', async () => {
        vi.mocked(searchService.search).mockResolvedValue(response([scrumTask()]));
        const wrapper = mountSearch();
        await type(wrapper, 'renov');

        const input = wrapper.find('input');
        await input.trigger('keydown', { key: 'ArrowDown' });
        await input.trigger('keydown', { key: 'Enter' });

        expect(push).toHaveBeenCalledWith('/apps/scrumboard?task=42');
    });

    it('discards an older response that arrives after the newer one (CA24)', async () => {
        const slow = deferred<SearchResponse>();
        vi.mocked(searchService.search)
            .mockImplementationOnce(() => slow.promise) // "ab"
            .mockResolvedValueOnce(response([scrumTask({ id: 2, label: 'Resultado abc' })])); // "abc"
        const wrapper = mountSearch();

        await type(wrapper, 'ab');
        await type(wrapper, 'abc');
        slow.resolve(response([scrumTask({ id: 1, label: 'Resultado ab' })]));
        await flushPromises();

        const labels = wrapper.findAll('[role="option"]').map((o) => o.text());
        expect(labels).toHaveLength(1);
        expect(labels[0]).toContain('Resultado abc');
    });

    it('discards the previous response when it lands during the next debounce window', async () => {
        const slow = deferred<SearchResponse>();
        vi.mocked(searchService.search).mockImplementationOnce(() => slow.promise);
        const wrapper = mountSearch();

        await type(wrapper, 'smi'); // request in flight
        await wrapper.find('input').setValue('smit'); // debounce pending, not fired yet
        slow.resolve(response([scrumTask({ label: 'Resultado smi' })]));
        await flushPromises();

        expect(wrapper.findAll('[role="option"]')).toHaveLength(0);
        expect(wrapper.text()).toContain('search.loading');
    });

    it('ignores a response arriving after the search was closed (CA25)', async () => {
        const pending = deferred<SearchResponse>();
        vi.mocked(searchService.search).mockImplementationOnce(() => pending.promise);
        const wrapper = mountSearch();

        await type(wrapper, 'renov');
        await wrapper.find('input').trigger('keydown', { key: 'Escape' });
        pending.resolve(response([scrumTask()]));
        await flushPromises();

        expect(wrapper.findAll('[role="option"]')).toHaveLength(0);
        expect(wrapper.find('#global-search-listbox').isVisible()).toBe(false);
    });
});
