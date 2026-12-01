import { describe, it, expect, vi } from 'vitest';
import { parseTaskQuery, resolveTaskFromQuery } from '@/views/apps/scrumboard/scrumUi';
import type { ScrumTask } from '@/types/scrum';

const task = (id: number) => ({ id, scrum_column_id: 1, title: `T${id}` }) as unknown as ScrumTask;

describe('Spec 75 — parseTaskQuery', () => {
    it.each([
        ['12', 12],
        ['1', 1],
    ])('accepts %s', (raw, expected) => {
        expect(parseTaskQuery(raw)).toBe(expected);
    });

    it.each([[undefined], [null], [''], ['abc'], ['-1'], ['0'], ['1.5'], ['12abc'], [['1', '2']], ['99999999999999999999']])(
        'rejects %j',
        (raw) => {
            expect(parseTaskQuery(raw)).toBeNull();
        },
    );
});

describe('Spec 75 — resolveTaskFromQuery', () => {
    it('uses the loaded board first, without calling the API', async () => {
        const fetchTask = vi.fn();
        const result = await resolveTaskFromQuery('5', (id) => (id === 5 ? task(5) : undefined), fetchTask);

        expect(result).toEqual({ status: 'found', task: task(5) });
        expect(fetchTask).not.toHaveBeenCalled();
    });

    it('falls back to the API for a task not on the loaded board', async () => {
        const fetchTask = vi.fn().mockResolvedValue(task(7));
        const result = await resolveTaskFromQuery('7', () => undefined, fetchTask);

        expect(fetchTask).toHaveBeenCalledWith(7);
        expect(result).toEqual({ status: 'found', task: task(7) });
    });

    it('returns not_found when the API fails (deleted / other tenant → 404)', async () => {
        const result = await resolveTaskFromQuery('8', () => undefined, vi.fn().mockRejectedValue(new Error('404')));

        expect(result).toEqual({ status: 'not_found' });
    });

    it('ignores invalid values without touching board or API', async () => {
        const findTask = vi.fn();
        const fetchTask = vi.fn();

        expect(await resolveTaskFromQuery('abc', findTask, fetchTask)).toEqual({ status: 'ignored' });
        expect(findTask).not.toHaveBeenCalled();
        expect(fetchTask).not.toHaveBeenCalled();
    });
});
