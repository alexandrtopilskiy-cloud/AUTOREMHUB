<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from "vue";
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
    () => props.request.stoStageOneTiming?.mode, () => props.request.stoStageOneTiming?.state], invalidate);
watch(() => props.busy, busy => { if (busy) invalidate(); });
onMounted(invalidate);
onBeforeUnmount(() => { generation++; });

async function search() {
    invalidate();
    const version = generation;
    loading.value = true;
    try {
        const result = await marketplaceApi.previewStoTime({ ...props.request }, utcDateRange(fromDay.value, toDay.value));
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
