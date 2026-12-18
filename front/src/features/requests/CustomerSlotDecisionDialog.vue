<script>
import ConfirmedDateTimeInput from "../../components/ConfirmedDateTimeInput.vue";
import FormAlert from "../../components/FormAlert.vue";
import StoTimeRoutePicker from "./StoTimeRoutePicker.vue";
import { stoTimeRebookMode } from "../../api/stoScheduling.js";
import { VISIT_TIME_END, VISIT_TIME_START } from "../../data/schedule.js";

export default {
    name: "CustomerSlotDecisionDialog",
    components: { FormAlert, ConfirmedDateTimeInput, StoTimeRoutePicker },
    props: {
        request: {
            type: Object,
            required: true,
        },
        busy: {
            type: Boolean,
            default: false,
        },
        perform: {
            type: Function,
            required: true,
        },
    },
    emits: ["close"],
    data() {
        return {
            slot: "",
            selectedRoute: null,
            comment: "",
            error: "",
            visitTimeStart: VISIT_TIME_START,
            visitTimeEnd: VISIT_TIME_END,
        };
    },
    computed: {
        timeMode() { return stoTimeRebookMode(this.request); },
        canSubmit() {
            return !this.busy && ((this.timeMode === 'legacy' && !!this.slot)
                || (this.timeMode === 'select' && this.selectedRoute !== null));
        },
    },
    mounted() {
        this.$refs.dialog?.showModal();
    },
    methods: {
        close() {
            this.$emit("close");
        },
        async submit() {
            if (!this.canSubmit) {
                this.error = "Выберите другую дату и время";
                return;
            }

            this.error = "";

            try {
                if (this.timeMode === "select") {
                    await this.perform("stoTimeRebook", this.selectedRoute.preview, this.selectedRoute.selectionKey, this.comment);
                } else await this.perform("customerSlotDecision", "rescheduled", {
                    slot: this.slot,
                    comment: this.comment,
                });
                this.$emit("close");
            } catch (error) {
                this.error = error.message;
            }
        },
    },
};
</script>

<template>
    <dialog
        ref="dialog"
        class="action-dialog"
        @cancel.prevent="close"
    >
        <form @submit.prevent="submit">
            <h2>Предложить другую дату и время</h2>
            <FormAlert v-if="error" class="error-message">{{ error }}</FormAlert>
            <p>{{ request.number }}</p>

            <ConfirmedDateTimeInput
                v-if="timeMode === 'legacy'"
                v-model="slot"
                title="Желаемая дата и время визита"
                :disabled="busy"
                :min-time="visitTimeStart"
                :max-time="visitTimeEnd"
            />

            <StoTimeRoutePicker v-else-if="timeMode === 'select'" v-model="selectedRoute" :request="request" :busy="busy" />
            <FormAlert v-else>Перенос времени недоступен. Закройте окно и обновите заявку.</FormAlert>

            <label>
                Комментарий (необязательно)
                <textarea v-model="comment" :disabled="busy" />
            </label>


            <div class="action-buttons">
                <button
                    type="button"
                    class="ghost-btn"
                    :disabled="busy"
                    @click="close"
                >
                    Отмена
                </button>
                <button class="primary-btn" :disabled="!canSubmit">
                    Отправить на повторное согласование в УК
                </button>
            </div>
        </form>
    </dialog>
</template>
