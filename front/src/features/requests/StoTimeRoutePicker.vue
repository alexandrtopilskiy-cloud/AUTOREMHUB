<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import FormAlert from "../../components/FormAlert.vue";
import { marketplaceApi } from "../../api/marketplace.js";
import { utcDateRange, formatStoTime, offsetLabel } from "./stoTimeView.js";

const props = defineProps({
    request: { type: Object, required: true },
    busy: Boolean,
    modelValue: { type: Object, default: null },
});
const emit = defineEmits(["update:modelValue"]);
const today = new Date();
const fromDay = ref(today.toISOString().slice(0, 10));
const toDay = ref(new Date(today.getTime() + 6 * 86400000).toISOString().slice(0, 10));
const preview = ref(null);
const durations = ref({});
const dependencies = ref({});
const needsPlan = computed(() => props.request.stage === 1 && props.request.stoStageOneTiming?.state !== "held");
const configuredPlan = computed(() => props.request.stoStageOneTiming?.planningMode === 'configured');
const savedWorks = computed(() => props.request.works || []);
const selectedKey = ref("");
const loading = ref(false);
const error = ref("");
let generation = 0;

function invalidate() {
    generation++;
    loading.value = false;
    preview.value = null;
    selectedKey.value = "";
    error.value = "";
    emit("update:modelValue", null);
}

watch([fromDay, toDay, () => props.request.id, () => props.request.revision,
    () => props.request.stage, () => props.request.stoTimeRebookMode,
    () => props.request.stoStageOneTiming?.mode, () => props.request.stoStageOneTiming?.state, configuredPlan], invalidate);
watch(() => props.request.revision, () => { durations.value = {}; dependencies.value = {}; });
watch(() => props.busy, busy => { if (busy) invalidate(); });
onMounted(invalidate);
onBeforeUnmount(() => { generation++; });

async function search() {
    invalidate();
    const version = generation;
    loading.value = true;
    try {
        const operations = needsPlan.value ? savedWorks.value.map(work => ({
            operationId: work.id, durationMinutes: Number(durations.value[work.id]),
            dependsOn: configuredPlan.value ? [] : (dependencies.value[work.id] || []),
        })) : undefined;
        const result = await marketplaceApi.previewStoTime({ ...props.request },
            {...utcDateRange(fromDay.value, toDay.value), operations});
        if (version === generation) preview.value = result;
    } catch (exception) {
        if (version === generation) error.value = exception.message;
    } finally {
        if (version === generation) loading.value = false;
    }
}

function choose(event) {
    selectedKey.value = event.target.value;
    emit("update:modelValue", selectedKey.value && preview.value
        ? { preview: preview.value, selectionKey: selectedKey.value }
        : null);
}
</script>

<template>
    <div class="sto-time-picker">
        <p>Выберите свободное время из расписания СТО. Слот подтверждается расписанием после отправки запроса.</p>
        <div v-if="needsPlan">
            <p>Укажите фактическую плановую длительность всей строки работ (включая количество), в минутах. Нормо-часы не преобразуются автоматически.</p>
            <p v-if="configuredPlan">Последовательность работ рассчитает сервер по настроенным технологическим правилам.</p>
            <p v-if="!savedWorks.length">Сначала добавьте и сохраните работы в заявке.</p>
            <div v-for="work in savedWorks" :key="work.id" class="form-grid">
                <label>
                    {{ work.name }} ({{ work.qty }}) — длительность, мин.
                    <input v-model.number="durations[work.id]" type="number" min="1" max="1440" step="1" :disabled="busy || loading" @input="invalidate" />
                </label>
                <label v-if="!configuredPlan">
                    После работ (если есть технологическая зависимость)
                    <select v-model="dependencies[work.id]" multiple :disabled="busy || loading" @change="invalidate">
                        <option v-for="other in savedWorks.filter(row => row.id !== work.id)" :key="other.id" :value="other.id">{{ other.name }}</option>
                    </select>
                </label>
            </div>
        </div>
        <p v-else-if="request.stage === 1">Используется сохранённый план действующего резерва. При изменении состава работ требуется сверка плана.</p>
        <div class="form-grid">
            <label>
                Период с (UTC)
                <input v-model="fromDay" type="date" :disabled="busy || loading" />
            </label>
            <label>
                По (UTC, включительно)
                <input v-model="toDay" type="date" :disabled="busy || loading" />
            </label>
        </div>
        <button type="button" class="ghost-btn" :disabled="busy || loading || !fromDay || !toDay" @click="search">
            {{ loading ? "Поиск…" : "Найти свободное время" }}
        </button>
        <FormAlert v-if="error">{{ error }}</FormAlert>
        <p v-if="preview && !preview.routes.length" role="status">Нет свободных вариантов в выбранном периоде.</p>
        <label v-if="preview && preview.routes.length">
            Свободное время СТО ({{ offsetLabel(preview.utcOffset) }})
            <select :value="selectedKey" :disabled="busy || loading" @change="choose">
                <option value="">Выберите время</option>
                <option v-for="route in preview.routes" :key="route.selectionKey" :value="route.selectionKey">
                    {{ formatStoTime(route.start, preview.utcOffset) }} — {{ formatStoTime(route.end, preview.utcOffset) }}
                </option>
            </select>
        </label>
    </div>
</template>
