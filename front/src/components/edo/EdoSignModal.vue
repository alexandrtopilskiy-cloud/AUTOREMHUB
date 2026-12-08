<script>
import { marketplaceApi } from "../../api/marketplace.js";
import {
    cryptoProErrorMessage,
    listCertificates,
    signAttachments,
} from "../../utils/cryptoProSign.js";

/**
 * Подписание документа СБИС УКЕП с носителя (КриптоПро ЭЦП Browser plug-in):
 * выбор сертификата → ПодготовитьДействие → подпись вложений в браузере →
 * ВыполнитьДействие (отправка получателю или утверждение получателем).
 */
export default {
    name: "EdoSignModal",
    props: {
        document: { type: Object, required: true },
    },
    emits: ["close", "signed", "checked"],
    data() {
        return {
            certificates: [],
            thumbprint: "",
            loading: true,
            busy: false,
            step: "",
            error: "",
            check: null,
            operationId: "",
            diagnosticId: "",
        };
    },
    computed: {
        selected() {
            return this.certificates.find((item) => item.thumbprint === this.thumbprint) || null;
        },
        stub() {
            return Boolean(this.document.signingStub);
        },
        title() {
            if (this.stub) return "Проверка отправки в СБИС (без УКЕП)";
            return this.document.direction === "outgoing"
                ? "Подписать и отправить"
                : "Подписать входящий документ";
        },
    },
    async mounted() {
        this.operationId = globalThis.crypto?.randomUUID?.() || "";
        if (this.stub) {
            this.loading = false;
            return;
        }
        try {
            this.certificates = await listCertificates();
            this.thumbprint = this.certificates.find((item) => item.valid)?.thumbprint || "";
            if (!this.certificates.length) {
                this.error = "Сертификаты не найдены. Вставьте носитель с УКЕП и нажмите «Обновить список».";
            }
        } catch (error) {
            this.error = cryptoProErrorMessage(error);
            void this.reportBrowserFailure(error, "certificate_lookup");
        } finally {
            this.loading = false;
        }
    },
    methods: {
        beginOperation() {
            this.operationId = globalThis.crypto?.randomUUID?.() || "";
            this.diagnosticId = "";
        },
        captureDiagnostic(error) {
            this.diagnosticId = error?.details?.error?.diagnosticId || "";
        },
        async reportBrowserFailure(error, phase) {
            const operationId = this.operationId;
            const code = /0x[a-f0-9]{8}/i.exec(String(error?.message || ""))?.[0]?.toUpperCase() || "CRYPTO_PRO_ERROR";
            try {
                const result = await marketplaceApi.reportSbisClientError(this.document.id, phase, code, operationId);
                if (this.operationId === operationId) this.diagnosticId = result.diagnosticId || "";
            } catch {
                // Диагностика не должна мешать работе и не передаёт текст исключения/сертификат.
            }
        },
        async reloadCertificates() {
            this.beginOperation();
            this.loading = true;
            this.error = "";
            try {
                this.certificates = await listCertificates();
                this.thumbprint = this.certificates.find((item) => item.valid)?.thumbprint || "";
                if (!this.certificates.length) this.error = "Сертификаты не найдены.";
            } catch (error) {
                this.error = cryptoProErrorMessage(error);
                void this.reportBrowserFailure(error, "certificate_lookup");
            } finally {
                this.loading = false;
            }
        },
        formatDate(value) {
            return value ? new Date(value).toLocaleDateString("ru-RU") : "—";
        },
        /** Заглушка подписи: запрос ПодготовитьДействие в СБИС без подписи и отправки. */
        async runCheck() {
            if (this.busy) return;
            this.busy = true;
            this.beginOperation();
            this.error = "";
            this.step = "Отправляем запрос в СБИС…";
            try {
                const response = await marketplaceApi.prepareSbisSigning(this.document.id, "", this.operationId);
                if (response.alreadyCompleted) {
                    this.$emit("signed", response.document);
                    return;
                }
                this.check = response.check || null;
                if (response.document) this.$emit("checked", response.document);
            } catch (error) {
                this.error = error.message || "Ошибка СБИС";
                this.captureDiagnostic(error);
            } finally {
                this.busy = false;
                this.step = "";
            }
        },
        async sign() {
            if (!this.selected || this.busy) return;
            this.busy = true;
            this.beginOperation();
            this.error = "";
            let phase = "prepare";
            try {
                this.step = "Готовим документ в СБИС…";
                const prepared = await marketplaceApi.prepareSbisSigning(this.document.id, this.selected.thumbprint, this.operationId);
                if (prepared.alreadyCompleted) {
                    this.$emit("signed", prepared.document);
                    return;
                }
                if (!Array.isArray(prepared.attachments) || prepared.attachments.length === 0) {
                    throw new Error("Нет вложений для подписи. Документ не отправлен.");
                }
                phase = "browser_sign";
                this.step = `Подписываем вложения (${prepared.attachments.length})… Подтвердите доступ к ключу, если КриптоПро спросит`;
                const signatures = await signAttachments(this.selected, prepared.attachments);
                phase = "execute";
                this.step = "Проверяем УКЭП в СБИС и завершаем действие…";
                const response = await marketplaceApi.executeSbisSigning(this.document.id, signatures, this.operationId);
                this.$emit("signed", response.data || response);
            } catch (error) {
                this.error = error?.status ? error.message : cryptoProErrorMessage(error);
                this.captureDiagnostic(error);
                if (phase === "browser_sign" && error?.name !== "ApiError") {
                    void this.reportBrowserFailure(error, "browser_sign");
                }
            } finally {
                this.busy = false;
                this.step = "";
            }
        },
    },
};
</script>

<template>
    <div class="modal-backdrop" @click.self="!busy && $emit('close')">
        <div class="modal edo-sign-modal" role="dialog" aria-modal="true" :aria-label="title">
            <header class="edo-sign-head">
                <h2>{{ title }}</h2>
                <button class="ghost-btn" :disabled="busy" aria-label="Закрыть" @click="$emit('close')">✕</button>
            </header>
            <p class="edo-sign-doc">
                <strong>{{ document.typeLabel }} {{ document.number }}</strong>
                <span v-if="document.request"> · {{ document.request.number }}</span>
                <span> · {{ document.counterparty }}</span>
            </p>
            <div v-if="!stub" class="edo-sign-policy">
                <span>Отправитель: {{ document.signatures?.sender?.confirmed ? "УКЭП подтверждена" : "требуется УКЭП" }}</span>
                <span>Получатель: {{ document.signatures?.receiver?.confirmed ? "УКЭП подтверждена" : "отдельное подписание в своём ЛК" }}</span>
                <small>Документ отправляется только после подтверждения подписи отправителя.</small>
            </div>
            <template v-if="stub">
                <p class="edo-sign-muted">
                    Подписание УКЕП отключено на время отладки ЭДО. Будет выполнен
                    только запрос «ПодготовитьДействие» в СБИС: так видно, что документ
                    дошёл и СБИС готов его отправить. Документ не подписывается и
                    не уходит получателю.
                </p>
                <div v-if="check" class="edo-sign-check">
                    <strong>СБИС ответил: действие «{{ check.action }}»<template v-if="check.stage">, этап «{{ check.stage }}»</template></strong>
                    <ul>
                        <li v-for="item in check.attachments" :key="item.id">
                            {{ item.name }} · {{ Math.max(1, Math.round(item.bytes / 1024)) }} КБ
                        </li>
                    </ul>
                </div>
            </template>
            <p v-else-if="loading" class="edo-sign-muted">Ищем сертификаты КриптоПро…</p>
            <template v-else-if="certificates.length">
                <label class="edo-sign-label" for="edo-sign-cert">Сертификат подписи</label>
                <select id="edo-sign-cert" v-model="thumbprint" :disabled="busy">
                    <option v-for="item in certificates" :key="item.thumbprint" :value="item.thumbprint" :disabled="!item.valid">
                        {{ item.name }} · до {{ formatDate(item.validTo) }}{{ item.valid ? "" : " (истёк)" }}
                    </option>
                </select>
                <p v-if="selected" class="edo-sign-muted">Издатель: {{ selected.issuer }}</p>
            </template>
            <p v-if="step" class="edo-sign-step">{{ step }}</p>
            <p v-if="error" class="edo-sign-error">
                {{ error }}
                <small v-if="diagnosticId || operationId" class="edo-sign-diagnostic">
                    Код диагностики: <code>{{ diagnosticId || operationId }}</code>
                </small>
            </p>
            <footer v-if="stub" class="edo-sign-actions">
                <button class="ghost-btn" :disabled="busy" @click="$emit('close')">Закрыть</button>
                <button class="primary-btn" :disabled="busy" @click="runCheck">
                    {{ busy ? "Проверяем…" : check ? "Проверить ещё раз" : "Проверить в СБИС" }}
                </button>
            </footer>
            <footer v-else class="edo-sign-actions">
                <button class="ghost-btn" :disabled="loading || busy" @click="reloadCertificates">Обновить список</button>
                <button class="primary-btn" :disabled="!selected || busy" @click="sign">
                    {{ busy ? "Подписываем…" : document.signLabel || "Подписать" }}
                </button>
            </footer>
        </div>
    </div>
</template>

<style scoped>
.modal-backdrop {
    position: fixed;
    inset: 0;
    z-index: 1000;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 16px;
    background: rgba(15, 30, 55, 0.45);
}

.edo-sign-modal {
    width: min(560px, 100%);
    padding: 20px;
    border-radius: 8px;
    background: #fff;
    box-shadow: 0 12px 40px rgba(0, 0, 0, 0.2);
}

.edo-sign-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.edo-sign-head h2 {
    margin: 0;
    font-size: 18px;
}

.edo-sign-doc {
    margin: 10px 0 16px;
}

.edo-sign-label {
    display: block;
    margin-bottom: 6px;
    font-size: 13px;
    font-weight: 650;
}

.edo-sign-modal select {
    width: 100%;
    min-height: 38px;
}

.edo-sign-policy {
    display: grid;
    gap: 5px;
    margin-bottom: 14px;
    color: var(--muted);
    font-size: 13px;
}

.edo-sign-muted {
    color: var(--muted);
    font-size: 13px;
}

.edo-sign-step {
    color: #1f5fbf;
}

.edo-sign-error {
    padding: 10px 12px;
    border-radius: 4px;
    background: #fbe3e2;
    color: #a32d29;
    white-space: pre-line;
}

.edo-sign-diagnostic {
    display: block;
    margin-top: 6px;
    overflow-wrap: anywhere;
    user-select: text;
}

.edo-sign-check {
    margin-top: 12px;
    padding: 10px 12px;
    border-radius: 4px;
    background: #dcf1e8;
    color: #267353;
}

.edo-sign-check ul {
    margin: 6px 0 0;
    padding-left: 18px;
}

.edo-sign-actions {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 16px;
}
</style>
