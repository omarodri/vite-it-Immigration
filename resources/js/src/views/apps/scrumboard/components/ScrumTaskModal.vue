<template>
    <TransitionRoot appear :show="isOpen" as="template">
        <Dialog as="div" @close="guardClose" class="relative z-[51]">
            <TransitionChild
                as="template"
                enter="duration-300 ease-out"
                enter-from="opacity-0"
                enter-to="opacity-100"
                leave="duration-200 ease-in"
                leave-from="opacity-100"
                leave-to="opacity-0"
            >
                <DialogOverlay class="fixed inset-0 bg-[black]/60" />
            </TransitionChild>

            <div class="fixed inset-0 overflow-y-auto">
                <div class="flex min-h-full items-center justify-center px-4 py-8">
                    <TransitionChild
                        as="template"
                        enter="duration-300 ease-out"
                        enter-from="opacity-0 scale-95"
                        enter-to="opacity-100 scale-100"
                        leave="duration-200 ease-in"
                        leave-from="opacity-100 scale-100"
                        leave-to="opacity-0 scale-95"
                    >
                        <DialogPanel class="panel border-0 p-0 rounded-lg overflow-hidden w-full max-w-lg text-black dark:text-white-dark">
                            <button
                                type="button"
                                class="absolute top-4 ltr:right-4 rtl:left-4 text-gray-400 hover:text-gray-800 dark:hover:text-gray-600 outline-none"
                                @click="guardClose"
                            >
                                <icon-x />
                            </button>
                            <div class="text-lg font-medium bg-[#fbfbfb] dark:bg-[#121c2c] ltr:pl-5 rtl:pr-5 py-3 ltr:pr-[50px] rtl:pl-[50px]">
                                {{ task ? $t('scrum_edit_task') : $t('scrum_add_task') }}
                            </div>
                            <div class="p-5 max-h-[80vh] overflow-y-auto">
                                <form @submit.prevent="submit">
                                    <div class="grid gap-5">
                                        <!-- Title -->
                                        <div>
                                            <label for="taskTitle">{{ $t('scrum_task_title') }} <span class="text-red-500">*</span></label>
                                            <input id="taskTitle" v-model="form.title" type="text" class="form-input mt-1" required maxlength="255" />
                                        </div>

                                        <!-- Description -->
                                        <div>
                                            <label for="taskDesc">{{ $t('scrum_task_description') }}</label>
                                            <textarea id="taskDesc" v-model="form.description" class="form-textarea min-h-[100px] mt-1" maxlength="5000"></textarea>
                                        </div>

                                        <!-- Tags -->
                                        <div>
                                            <label for="taskTags">{{ $t('scrum_task_tags') }}</label>
                                            <input id="taskTags" v-model="tagsInput" type="text" class="form-input mt-1" :placeholder="$t('scrum_task_tags_hint')" />
                                            <div v-if="parsedTags.length" class="flex flex-wrap gap-1 mt-2">
                                                <span v-for="tag in parsedTags" :key="tag" class="badge bg-primary/20 text-primary text-xs">{{ tag }}</span>
                                            </div>
                                        </div>

                                        <!-- Category -->
                                        <div>
                                            <label for="taskCategory">{{ $t('scrum_task_category') }}</label>
                                            <input id="taskCategory" v-model="form.category" type="text" class="form-input mt-1" maxlength="100" />
                                        </div>

                                        <!-- Due Date -->
                                        <div>
                                            <label for="taskDueDate">{{ $t('scrum_task_due_date') }}</label>
                                            <input id="taskDueDate" v-model="form.due_date" type="date" class="form-input mt-1" />
                                        </div>

                                        <!-- Assigned To -->
                                        <div>
                                            <label for="taskAssignee">{{ $t('scrum_task_assigned_to') }}</label>
                                            <select id="taskAssignee" v-model="form.assigned_to_id" class="form-select mt-1">
                                                <option :value="null">&mdash;</option>
                                                <option v-for="user in store.assignees" :key="user.id" :value="user.id">{{ user.name }}</option>
                                            </select>
                                        </div>

                                        <!-- Related Case -->
                                        <div>
                                            <label for="taskCase">{{ $t('scrum_task_case') }}</label>
                                            <Multiselect
                                                id="taskCase"
                                                v-model="selectedCase"
                                                :options="caseOptions"
                                                :loading="isLoadingCases"
                                                :internal-search="false"
                                                label="label"
                                                track-by="id"
                                                :placeholder="$t('scrum_task_case_search')"
                                                :allow-empty="true"
                                                :show-labels="false"
                                                :clear-on-select="false"
                                                class="custom-multiselect mt-1 dark:bg-gray-900 dark:text-white"
                                                @search-change="onCaseSearch"
                                                @select="onCaseSelected"
                                                @remove="onCaseCleared"
                                            >
                                                <template #noResult>
                                                    <span class="text-sm text-gray-400">{{ $t('scrum_task_case_no_results') }}</span>
                                                </template>
                                                <template #noOptions>
                                                    <span class="text-sm text-gray-400">{{ $t('scrum_task_case_search') }}</span>
                                                </template>
                                            </Multiselect>
                                        </div>

                                        <!-- Created at (readonly in edit mode) -->
                                        <div v-if="task">
                                            <label class="text-gray-500 dark:text-gray-400">{{ $t('scrum_task_created_at') }}</label>
                                            <p class="text-sm text-gray-600 dark:text-gray-300 mt-1">{{ formatDate(task.created_at) }}</p>
                                        </div>
                                    </div>

                                    <div class="flex justify-end items-center mt-8">
                                        <button type="button" class="btn btn-outline-danger" @click="guardClose">{{ $t('cancel') }}</button>
                                        <button type="submit" class="btn btn-primary ltr:ml-4 rtl:mr-4" :disabled="loading">
                                            <span v-if="loading" class="animate-spin border-2 border-white border-l-transparent rounded-full w-4 h-4 inline-block align-middle ltr:mr-2 rtl:ml-2"></span>
                                            {{ $t('save') }}
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </DialogPanel>
                    </TransitionChild>
                </div>
            </div>
        </Dialog>
    </TransitionRoot>
</template>

<script lang="ts" setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import { TransitionRoot, TransitionChild, Dialog, DialogPanel, DialogOverlay } from '@headlessui/vue';
import { useI18n } from 'vue-i18n';
import IconX from '@/components/icon/icon-x.vue';
import { useModalGuard } from '@/composables/useModalGuard';
import { useScrumStore } from '@/stores/scrum';
import scrumService from '@/services/scrumService';
import api from '@/services/api';
import Multiselect from '@suadelabs/vue3-multiselect';
import '@suadelabs/vue3-multiselect/dist/vue3-multiselect.css';
import type { ScrumTask } from '@/types/scrum';

interface CaseOption {
    id: number;
    case_number: string;
    client_name: string;
    label: string;
}

const props = defineProps<{
    isOpen: boolean;
    task?: ScrumTask | null;
    columnId?: number;
}>();

const emit = defineEmits<{
    close: [];
    saved: [task: ScrumTask];
}>();

const store = useScrumStore();
const { t: _t } = useI18n();
const loading = ref(false);
const caseOptions = ref<CaseOption[]>([]);
const selectedCase = ref<CaseOption | null>(null);
const isLoadingCases = ref(false);
let caseSearchDebounce: ReturnType<typeof setTimeout> | null = null;
let caseSearchSeq = 0;

const form = ref({
    title: '',
    description: '',
    category: '',
    due_date: '',
    assigned_to_id: null as number | null,
    case_id: null as number | null,
});
const tagsInput = ref('');

const { captureSnapshot, handleClose: guardClose, forceClose } = useModalGuard(
    () => ({ ...form.value }),
    () => emit('close'),
);

// Spec 75 — lets the board switch to another task (?task=) through the unsaved-changes guard.
defineExpose({ requestClose: guardClose });

function toCaseOption(id: number, caseNumber: string | number | null | undefined, clientName?: string | null): CaseOption {
    const number = String(caseNumber ?? id);
    const name = clientName?.trim() ?? '';
    return {
        id,
        case_number: number,
        client_name: name,
        label: `#${number}${name ? ' — ' + name : ''}`,
    };
}

function resetCaseSelection(initial: CaseOption | null) {
    if (caseSearchDebounce) clearTimeout(caseSearchDebounce);
    caseSearchSeq++; // invalidate any in-flight search from a previous session
    isLoadingCases.value = false;
    selectedCase.value = initial;
    caseOptions.value = initial ? [initial] : [];
}

function onCaseSearch(query: string) {
    if (caseSearchDebounce) clearTimeout(caseSearchDebounce);
    const term = query.trim();
    if (term.length < 2) {
        isLoadingCases.value = false;
        caseOptions.value = selectedCase.value ? [selectedCase.value] : [];
        return;
    }
    isLoadingCases.value = true;
    const requestId = ++caseSearchSeq;
    caseSearchDebounce = setTimeout(async () => {
        try {
            const res = await api.get('/cases', {
                params: { search: term, status: 'active', per_page: 20, sort_by: 'client_last_name', sort_direction: 'asc' },
            });
            if (requestId !== caseSearchSeq) return; // stale response
            caseOptions.value = (res.data.data ?? []).map((c: any) => toCaseOption(c.id, c.case_number, c.client?.full_name));
        } catch {
            if (requestId === caseSearchSeq) caseOptions.value = [];
        } finally {
            if (requestId === caseSearchSeq) isLoadingCases.value = false;
        }
    }, 350);
}

function onCaseSelected(option: CaseOption) {
    form.value.case_id = option.id;
}

function onCaseCleared() {
    form.value.case_id = null;
}

const parsedTags = computed(() => {
    return tagsInput.value
        .split(',')
        .map((t) => t.trim())
        .filter((t) => t.length > 0);
});

watch(
    () => props.isOpen,
    async (val) => {
        if (val) {
            store.fetchAssignees();
            resetCaseSelection(null);
            if (props.task) {
                // Load full task detail to get complete description
                let fullTask = props.task;
                try {
                    const res = await scrumService.getTask(props.task.id);
                    fullTask = res.data as unknown as ScrumTask;
                } catch {}
                form.value = {
                    title: fullTask.title,
                    description: fullTask.description ?? '',
                    category: fullTask.category ?? '',
                    due_date: fullTask.due_date ?? '',
                    assigned_to_id: fullTask.assigned_to?.id ?? null,
                    case_id: fullTask.case?.id ?? null,
                };
                tagsInput.value = (fullTask.tags ?? []).join(', ');
                resetCaseSelection(fullTask.case ? toCaseOption(fullTask.case.id, fullTask.case.case_number, fullTask.case.client_name) : null);
            } else {
                form.value = { title: '', description: '', category: '', due_date: '', assigned_to_id: null, case_id: null };
                tagsInput.value = '';
            }
            captureSnapshot();
        }
    }
);

onBeforeUnmount(() => {
    if (caseSearchDebounce) clearTimeout(caseSearchDebounce);
});

function formatDate(iso: string): string {
    return new Date(iso).toLocaleDateString();
}

function close() {
    emit('close');
}

async function submit() {
    loading.value = true;
    try {
        const data = {
            ...form.value,
            tags: parsedTags.value,
            description: form.value.description || undefined,
            category: form.value.category || undefined,
            due_date: form.value.due_date || undefined,
        };

        let savedTask: ScrumTask | null = null;
        if (props.task) {
            savedTask = await store.updateTask(props.task.id, data);
        } else {
            savedTask = await store.createTask({ ...data, scrum_column_id: props.columnId! });
        }

        if (savedTask) emit('saved', savedTask);
        forceClose();
    } finally {
        loading.value = false;
    }
}
</script>
