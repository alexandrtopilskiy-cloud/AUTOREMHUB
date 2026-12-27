/**
 * API-клиент маркетплейса СТО.
 *
 * Все методы возвращают нормализованные данные (см. readUser, readRequest)
 * или бросают ApiError.
 */

import { http, ApiError, apiConfig } from "./client.js";
import { createStoSchedulingApi } from "./stoScheduling.js";
import { roleLabels, requestFields } from "../data/permissions.js";

/* ─── Константы ─── */

/** Таймаут для загрузки файлов — 3 минуты. */
const UPLOAD_TIMEOUT_MS = 180_000;
/** Подготовка/подпись СБИС выполняет несколько последовательных RPC и скачивает файлы. */
const EDO_RPC_TIMEOUT_MS = 180_000;

/** Формат номера заявки: ZR-000001 и более. */
const REQUEST_NUMBER_PATTERN = /^ZR-\d{6,}$/;

/** Максимальный номер этапа (11 — «Заявка закрыта»). */
const MAX_STAGE = 11;

/** Ключ для сохранения токена только в текущей вкладке браузера. */
const TOKEN_STORAGE_KEY = "api_token";
/** Служебные операции меню «Разработчик» (массовое удаление) идут дольше обычных запросов. */
const DEVELOPER_TIMEOUT_MS = 300_000;

/**
 * @param {string|number} value
 * @returns {string}
 */
const encodeId = (value) => encodeURIComponent(String(value));

/* ─── Нормализация ответов ─── */

/**
 * Нормализует пользователя из ответа API.
 *
 * @param {object} data
 * @returns {object}
 */
function readUser(data) {
    if (!data?.user?.id || !roleLabels[data.user.role]) {
        throw new ApiError("Некорректный ответ входа");
    }

    return {
        ...data.user,
        label: roleLabels[data.user.role],
    };
}

/**
 * Применяет токен из ответа API: сохраняет в клиенте и sessionStorage.
 *
 * @param {object} data
 */
function applyToken(data) {
    if (typeof data?.token !== "string" || data.token === "") {
        return;
    }

    http.setToken(data.token);

    try {
        sessionStorage.setItem(TOKEN_STORAGE_KEY, data.token);
    } catch {
        // sessionStorage может быть недоступен (private mode).
    }
}

/**
 * Очищает токен в клиенте и хранилище текущей вкладки.
 */
export function clearToken() {
    http.setToken("");

    try {
        sessionStorage.removeItem(TOKEN_STORAGE_KEY);
    } catch {
        // Игнорируем недоступность sessionStorage.
    }

    try {
        // Удаляем токен старых версий, чтобы новая вкладка его не наследовала.
        localStorage.removeItem(TOKEN_STORAGE_KEY);
    } catch {
        // Игнорируем недоступность localStorage.
    }
}

/**
 * Восстанавливает токен текущей вкладки. Вызывается при старте приложения.
 *
 * @returns {boolean} true, если токен восстановлен.
 */
export function restoreToken() {
    let saved = "";

    try {
        saved = sessionStorage.getItem(TOKEN_STORAGE_KEY) || "";
    } catch {
        saved = "";
    }

    try {
        localStorage.removeItem(TOKEN_STORAGE_KEY);
    } catch {
        // Игнорируем недоступность localStorage.
    }

    if (saved === "") {
        return false;
    }

    http.setToken(saved);

    return true;
}

/**
 * Нормализует заявку: проверяет формат и фильтрует editableFields
 * по актуальному whitelist (requestFields).
 *
 * @param {object} request
 * @returns {object}
 */
export function readRequest(request) {
    if (!isValidRequest(request)) {
        throw new ApiError(
            "Ожидается формат заявки API v2 с номером ZR-000001",
        );
    }

    return {
        ...request,
        permissions: {
            ...request.permissions,
            editableFields: (request.permissions?.editableFields || []).filter(
                (key) => requestFields.includes(key),
            ),
        },
    };
}

/**
 * @param {unknown} request
 * @returns {boolean}
 */
function isValidRequest(request) {
    return (
        request !== null &&
        typeof request === "object" &&
        typeof request.id === "string" &&
        Number.isInteger(request.revision) &&
        Number.isInteger(request.stage) &&
        request.stage >= 0 &&
        request.stage <= MAX_STAGE &&
        REQUEST_NUMBER_PATTERN.test(request.number || "")
    );
}

/**
 * Выполняет команду (POST-переход) и нормализует ответ.
 *
 * @param {string} key
 * @param {string} path
 * @param {number} revision
 * @param {object} [body]
 * @returns {Promise<object>}
 */
async function command(key, path, revision, body = {}, method = "POST") {
    const response = await http.request(`/requests/${encodeId(key)}${path}`, {
        method,
        body: { revision, ...body },
    });

    return readRequest(response.request);
}

/* ─── Публичный API ─── */

export const marketplaceApi = {
    ...createStoSchedulingApi(http),
    /* ─── Аутентификация ─── */

    /**
     * @param {string} login
     * @param {string} password
     * @param {boolean} [force]
     * @returns {Promise<object>}
     */
    async login(login, password, force = false) {
        const data = await http.request("/login", {
            method: "POST",
            body: { login, password, force },
        });

        applyToken(data);

        return readUser(data);
    },

    /**
     * @returns {Promise<object>}
     */
    async getSession() {
        const data = await http.request("/session");

        return readUser(data);
    },

    async logout() {
        try {
            await http.request("/logout", { method: "POST", body: {} });
        } finally {
            clearToken();
        }
    },

    /* ─── Заявки ─── */

    /**
     * Страница реестра ЗР: лёгкие строки, фильтры колонок применяет сервер.
     *
     * @param {{scope?: string, page?: number, perPage?: number, document?: string, vehicle?: string, status?: string, amount?: string}} [params]
     * @returns {Promise<{requests: object[], meta: {page: number, perPage: number, total: number, lastPage: number}, counts: {all: number, action: number}}>}
     */
    async listRequests(params = {}) {
        const query = new URLSearchParams();

        for (const [key, value] of Object.entries(params)) {
            if (value !== undefined && value !== null && String(value).trim() !== "") {
                query.set(key, String(value).trim());
            }
        }

        const search = query.toString();
        const data = await http.request("/requests" + (search ? "?" + search : ""));
        const requests = data.requests.map(readRequest);

        return {
            requests,
            meta: data.meta || { page: 1, perPage: requests.length, total: requests.length, lastPage: 1 },
            counts: data.counts || { all: requests.length, action: 0 },
        };
    },

    /**
     * Полные ЗР по идентификаторам (открытые вкладки), не более 50 за запрос.
     *
     * @param {string[]} ids
     * @returns {Promise<object[]>}
     */
    async getRequests(ids) {
        const unique = [...new Set(ids)].filter(Boolean);
        const result = [];

        for (let index = 0; index < unique.length; index += 50) {
            const chunk = unique.slice(index, index + 50);
            const data = await http.request(
                "/requests?ids=" + chunk.map(encodeURIComponent).join(","),
            );
            result.push(...data.requests.map(readRequest));
        }

        return result;
    },

    /**
     * @param {string} key
     * @returns {Promise<object>}
     */
    async getRequest(key) {
        const data = await http.request(`/requests/${encodeId(key)}`);

        return readRequest(data.request);
    },

    /**
     * @returns {Promise<object>}
     */
    async createRequest() {
        const data = await http.request("/requests", {
            method: "POST",
            body: {},
        });

        return readRequest(data.request);
    },

    /**
     * @param {string[]} ids
     * @returns {Promise<string[]>}
     */
    async deleteDrafts(ids) {
        const data = await http.request("/requests/drafts/delete", {
            method: "POST",
            body: { ids },
        });

        return data.deletedIds || [];
    },

    /**
     * @param {string} key
     * @param {number} revision
     * @param {object} patch
     * @returns {Promise<object>}
     */
    async updateRequest(key, revision, patch) {
        const data = await http.request(`/requests/${encodeId(key)}`, {
            method: "PATCH",
            body: { revision, ...patch },
        });

        return readRequest(data.request);
    },

    /**
     * @param {string} key
     * @param {number} revision
     * @param {string} action
     * @param {object} body
     * @returns {Promise<object>}
     */
    transition(key, revision, action, body) {
        return command(key, `/${action}`, revision, body);
    },

    /**
     * @param {string} key
     * @param {number} revision
     * @param {string} decision
     * @param {{comment: string, stationSlot?: string}} body
     * @returns {Promise<object>}
     */
    stationDecision(key, revision, decision, body) {
        return command(key, "/station-decision", revision, {
            decision,
            ...body,
        });
    },

    /**
     * @param {string} key
     * @param {number} revision
     * @param {'accepted'|'rescheduled'} decision
     * @param {{slot?: string, comment?: string}} body
     * @returns {Promise<object>}
     */
    customerSlotDecision(key, revision, decision, body = {}) {
        return command(key, "/customer-slot-decision", revision, {
            decision,
            ...body,
        });
    },

    /**
     * @param {string} key
     * @param {number} revision
     * @param {object} body
     * @returns {Promise<object>}
     */
    acceptVehicle(key, revision, body) {
        return command(key, "/acceptance-act", revision, body);
    },

    /**
     * «Принять ЗЧ от УК»: СТО принимает ЗЧ, перемещаемые со склада УК
     * на «Склад от УК» (документ Перемещение PRM-).
     *
     * @param {string} key
     * @param {number} revision
     * @returns {Promise<object>}
     */
    acceptManagerParts(key, revision) {
        return command(key, "/manager-parts/accept", revision);
    },

    /* ─── Изменение работ и ЗЧ на стадии «В работе» ─── */

    /**
     * СТО отправляет изменения на согласование (УК → Заказчик).
     *
     * @param {string} key
     * @param {number} revision
     * @param {Record<string, string>} removedNotes примечания к удалённым строкам
     * @returns {Promise<object>}
     */
    workChangeSubmit(key, revision, removedNotes = {}) {
        return command(key, "/work-change/submit", revision, { removedNotes });
    },

    /**
     * Решение УК или Заказчика по изменениям.
     *
     * @param {string} key
     * @param {number} revision
     * @param {'approved'|'rejected'} decision
     * @param {string} comment
     * @returns {Promise<object>}
     */
    workChangeDecision(key, revision, decision, comment = "") {
        return command(key, "/work-change/decision", revision, { decision, comment });
    },

    /**
     * СТО отменяет изменения и возвращает согласованную смету.
     *
     * @param {string} key
     * @param {number} revision
     * @returns {Promise<object>}
     */
    workChangeDiscard(key, revision) {
        return command(key, "/work-change/discard", revision);
    },

    /* ─── Уведомления ─── */

    /**
     * @returns {Promise<object[]>}
     */
    async listNotifications() {
        const data = await http.request("/notifications");

        return data.notifications;
    },

    /**
     * @param {string} id
     * @returns {Promise<object>}
     */
    async readNotification(id) {
        const data = await http.request(`/notifications/${encodeId(id)}/read`, {
            method: "POST",
            body: {},
        });

        return data.notification;
    },

    /* ─── Чат заявки ─── */

    async chatSummary() {
        return http.request("/chats/summary");
    },

    async getChat(requestId, cursor = {}) {
        const query = cursor.before
            ? `?before=${encodeURIComponent(cursor.before)}`
            : cursor.after
              ? `?after=${encodeURIComponent(cursor.after)}`
              : "";

        return http.request(`/requests/${encodeId(requestId)}/chat${query}`);
    },

    async createChat(requestId) {
        return http.request(`/requests/${encodeId(requestId)}/chat`, {
            method: "POST",
            body: {},
        });
    },

    async sendChatMessage(requestId, text, files = []) {
        const body = new FormData();
        body.append("text", text);
        for (const file of files) body.append("files[]", file);

        const data = await http.request(
            `/requests/${encodeId(requestId)}/chat/messages`,
            { method: "POST", body, timeoutMs: UPLOAD_TIMEOUT_MS },
        );

        return data.message;
    },

    async readChat(requestId, lastMessageId) {
        return http.request(`/requests/${encodeId(requestId)}/chat/read`, {
            method: "POST",
            body: { lastMessageId },
        });
    },

    async downloadChatFile(fileId) {
        const response = await fetch(
            `${apiConfig.baseUrl}/chat-files/${encodeId(fileId)}/download`,
            { headers: { Authorization: `Bearer ${http.getToken()}` } },
        );

        if (!response.ok) {
            throw new ApiError("Не удалось открыть файл чата", response.status);
        }

        return response.blob();
    },

    /* ─── Справочники ─── */

    /**
     * @returns {Promise<object[]>}
     */
    async listCatalogs() {
        const data = await http.request("/catalogs");

        return data.records;
    },

    /**
     * @returns {Promise<object>}
     */
    references() {
        return http.request("/reference-data");
    },

    /**
     * Справочники «только если изменились»: сервер сравнивает версию из
     * прошлого ответа и при совпадении не собирает записи.
     *
     * @param {string} [version]
     * @returns {Promise<{unchanged: boolean, version: string, records?: object[]}>}
     */
    async catalogDelta(version = "") {
        const data = await http.request(`/catalogs?version=${encodeURIComponent(version)}`);

        return { unchanged: data.unchanged === true, version: data.version || "", records: data.records };
    },

    /**
     * @param {string} [version]
     * @returns {Promise<{unchanged: boolean, version: string, data?: object}>}
     */
    async referencesDelta(version = "") {
        const data = await http.request(`/reference-data?version=${encodeURIComponent(version)}`);

        return { unchanged: data.unchanged === true, version: data.version || "", data: data.data };
    },

    /**
     * @param {string} key
     * @param {object} patch
     * @returns {Promise<object>}
     */
    async updateCatalog(key, patch) {
        const data = await http.request(`/catalogs/${encodeId(key)}`, {
            method: "PATCH",
            body: { patch },
        });

        return data.record;
    },

    /**
     * @param {string} kind
     * @param {object} record
     * @returns {Promise<object>}
     */
    async createCatalog(kind, record) {
        const data = await http.request(`/catalogs/${encodeId(kind)}`, {
            method: "POST",
            body: { record },
        });

        return data.record;
    },

    /**
     * @param {object} record
     * @returns {Promise<object>}
     */
    async createVehicleCatalog(record) {
        return http.request("/catalogs/vehicles", {
            method: "POST",
            body: { record },
        });
    },

    /**
     * @param {string} id
     * @param {object} patch
     * @returns {Promise<object>}
     */
    async updateVehicleCatalog(id, patch) {
        return http.request(`/catalogs/vehicles/${encodeId(id)}`, {
            method: "PATCH",
            body: { patch },
        });
    },

    /**
     * @param {string} id
     * @returns {Promise<object>}
     */
    async deleteVehicleCatalog(id) {
        return http.request(`/catalogs/vehicles/${encodeId(id)}`, {
            method: "DELETE",
        });
    },

    /**
     * @param {object} record
     * @returns {Promise<object>}
     */
    async createOrganizationPerson(record) {
        const data = await http.request("/catalogs/people", {
            method: "POST",
            body: { record },
        });

        return data.record;
    },

    /**
     * @param {string} id
     * @param {object} patch
     * @returns {Promise<object>}
     */
    async updateOrganizationPerson(id, patch) {
        const data = await http.request(`/catalogs/people/${encodeId(id)}`, {
            method: "PATCH",
            body: { patch },
        });

        return data.record;
    },

    /**
     * @param {string} id
     * @returns {Promise<object>}
     */
    deleteOrganizationPerson(id) {
        return http.request(`/catalogs/people/${encodeId(id)}`, {
            method: "DELETE",
        });
    },

    /**
     * @param {string} id
     * @param {'approved'|'rejected'} decision
     * @param {string} comment
     * @returns {Promise<object>}
     */
    async reviewVehicleChange(id, decision, comment) {
        const data = await http.request(
            `/catalogs/vehicle-approvals/${encodeId(id)}/decision`,
            {
                method: "POST",
                body: { decision, comment },
            },
        );

        return data.record;
    },

    /**
     * @returns {Promise<object[]>}
     */
    async changeRegistry() {
        const data = await http.request("/change-registry");

        return data.records;
    },

    /**
     * @param {string} kind
     * @param {string} [recordId]
     * @returns {Promise<object[]>}
     */
    async catalogHistory(kind, recordId = "") {
        const query = new URLSearchParams({ kind });

        if (recordId) {
            query.set("recordId", recordId);
        }

        const data = await http.request(`/catalogs/history?${query}`);

        return data.events;
    },

    /**
     * @param {File} file
     * @returns {Promise<object>}
     */
    async reviewManufacturer(id, decision, revision) {
        const data = await http.request(
            `/catalogs/part-manufacturers/${id}/decision`,
            { method: "POST", body: { decision, revision } },
        );
        return data.record;
    },
    async importTimeNorms(file) {
        const body = new FormData();
        body.append("file", file);

        const data = await http.request("/catalogs/time-norms/import", {
            method: "POST",
            body,
            timeoutMs: UPLOAD_TIMEOUT_MS,
        });

        return data.result;
    },

    /**
     * Выполняет полную сверку нового справочника работ без изменения БД.
     *
     * @param {File} file
     * @returns {Promise<object>}
     */
    async restoreRecommendationSelection(
        documents,
        requestId = null,
        requestRevision = null,
    ) {
        const result = await http.request("/recommendations/restore", {
            method: "POST",
            body: { documents, requestId, requestRevision },
        });
        return { ...result, request: readRequest(result.request) };
    },

    async previewWorkCatalog(file) {
        const body = new FormData();
        body.append("file", file);

        const data = await http.request(
            "/catalogs/work-catalog/import/preview",
            {
                method: "POST",
                body,
                timeoutMs: UPLOAD_TIMEOUT_MS,
            },
        );

        return data.result;
    },

    /**
     * Атомарно применяет ранее проверенный справочник работ.
     *
     * @param {File} file
     * @param {string} checksum
     * @returns {Promise<object>}
     */
    async applyWorkCatalog(file, checksum) {
        const body = new FormData();
        body.append("file", file);
        body.append("checksum", checksum);

        const data = await http.request("/catalogs/work-catalog/import/apply", {
            method: "POST",
            body,
            timeoutMs: UPLOAD_TIMEOUT_MS,
        });

        return data.result;
    },

    /**
     * Подбирает наиболее узкую норму и рассчитывает стоимость строки.
     *
     * @param {string} workTypeId
     * @param {string} vehicleId
     * @param {number|string} quantity
     * @returns {Promise<object>}
     */
    async resolveTimeNorm(
        workTypeId,
        vehicleId,
        quantity = 1,
        laborRateType = "general",
    ) {
        const query = new URLSearchParams({
            workTypeId,
            vehicleId,
            quantity: String(quantity || 1),
            laborRateType,
        });
        const data = await http.request(`/time-norms/resolve?${query}`);

        return data.result;
    },

    /**
     * @param {string} kind
     * @returns {Promise<{blob: Blob, filename: string}>}
     */
    async downloadCatalogTemplate(kind) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), apiConfig.timeoutMs);

        try {
            const response = await fetch(
                `${apiConfig.baseUrl}/catalogs/${encodeId(kind)}/import/template`,
                {
                    signal: controller.signal,
                    headers: {
                        Accept: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
                        ...(http.getToken()
                            ? { Authorization: `Bearer ${http.getToken()}` }
                            : {}),
                    },
                },
            );

            if (!response.ok) {
                let data = null;

                try {
                    data = await response.json();
                } catch {
                    data = null;
                }

                throw new ApiError(
                    data?.error?.message ||
                        `Не удалось скачать шаблон (HTTP ${response.status})`,
                    response.status,
                    data,
                );
            }

            const disposition =
                response.headers.get("Content-Disposition") || "";
            const match = disposition.match(
                /filename\*?=(?:UTF-8''|\")?([^\";]+)/i,
            );

            return {
                blob: await response.blob(),
                filename: match
                    ? decodeURIComponent(match[1].replace(/^\"|\"$/g, ""))
                    : `template-${kind}.xlsx`,
            };
        } catch (error) {
            if (error instanceof ApiError) throw error;

            if (controller.signal.aborted) {
                throw new ApiError(
                    "API не ответил вовремя. Повторите скачивание шаблона.",
                );
            }

            throw new ApiError(
                "Не удалось скачать шаблон. Проверьте соединение с API.",
            );
        } finally {
            clearTimeout(timer);
        }
    },

    /**
     * @param {string} kind
     * @param {File} file
     * @returns {Promise<object>}
     */
    async importCatalogExcel(kind, file) {
        const body = new FormData();
        body.append("file", file);

        const data = await http.request(`/catalogs/${encodeId(kind)}/import`, {
            method: "POST",
            body,
            timeoutMs: UPLOAD_TIMEOUT_MS,
        });

        return data.result;
    },

    /**
     * @param {string} search
     * @returns {Promise<object[]>}
     */
    async vehicleSelection(makeId, step, filters = {}) {
        const query = new URLSearchParams({ makeId, step });
        for (const [key, value] of Object.entries(filters))
            query.set(`filters[${key}]`, value);
        return http.request(`/vehicle-reference/selection?${query}`);
    },

    async vehicleMakes(search = "") {
        const query = new URLSearchParams({ search, limit: "100" });
        const data = await http.request(`/vehicle-reference/makes?${query}`);

        return data.makes || [];
    },

    /**
     * @param {string} makeId
     * @param {string} search
     * @returns {Promise<object[]>}
     */
    async vehicleModels(makeId, search = "", uniqueNames = false) {
        const query = new URLSearchParams({
            makeId,
            search,
            limit: "100",
        });
        if (uniqueNames) query.set("uniqueNames", "1");
        const data = await http.request(`/vehicle-reference/models?${query}`);

        return data.models || [];
    },

    /**
     * @param {string} modelId
     * @param {string} search
     * @returns {Promise<object[]>}
     */
    async vehicleGenerations(modelId, search = "") {
        const query = new URLSearchParams({
            modelId,
            search,
            limit: "100",
        });
        const data = await http.request(
            `/vehicle-reference/generations?${query}`,
        );

        return data.generations || [];
    },

    /**
     * @param {string} modelId
     * @param {string} generationId
     * @param {string} search
     * @returns {Promise<object[]>}
     */
    async vehicleEngines(modelId, generationId = "", search = "") {
        const query = new URLSearchParams({
            modelId,
            search,
            limit: "100",
        });

        if (generationId) query.set("generationId", generationId);

        const data = await http.request(`/vehicle-reference/engines?${query}`);

        return data.engines || [];
    },

    /**
     * @param {string} search
     * @returns {Promise<object[]>}
     */
    async vehicleTransmissions(search = "") {
        const query = new URLSearchParams({ search, limit: "100" });
        const data = await http.request(
            `/vehicle-reference/transmissions?${query}`,
        );

        return data.transmissions || [];
    },

    /**
     * @param {string} search
     * @returns {Promise<object[]>}
     */
    async vehicleDrives(search = "") {
        const query = new URLSearchParams({ search, limit: "100" });
        const data = await http.request(`/vehicle-reference/drives?${query}`);

        return data.drives || [];
    },

    /**
     * @param {Record<string, string>} filters
     * @param {number} page
     * @param {number} perPage
     * @returns {Promise<object>}
     */
    async vehicleReferenceCatalog(filters = {}, page = 1, perPage = 100) {
        const query = new URLSearchParams({
            page: String(page),
            perPage: String(perPage),
        });

        Object.entries(filters).forEach(([key, value]) => {
            if (String(value || "").trim()) {
                query.set(key, String(value).trim());
            }
        });

        return http.request(`/vehicle-reference/catalog?${query}`);
    },

    /**
     * @param {object} record
     * @returns {Promise<object>}
     */
    async createVehicleCatalogVariant(record) {
        const data = await http.request("/vehicle-reference/catalog", {
            method: "POST",
            body: { record },
        });
        return data.model;
    },
    async createVehicleModel(record) {
        const data = await http.request("/vehicle-reference/models", {
            method: "POST",
            body: { record },
        });

        return data.model;
    },

    /* ─── Автомобили ─── */

    /**
     * @param {string} query
     * @param {string} [excludeRequest]
     * @returns {Promise<object[]>}
     */
    async searchVehicles(query, excludeRequest = "") {
        const suffix = excludeRequest
            ? `&excludeRequest=${encodeId(excludeRequest)}`
            : "";
        const data = await http.request(
            `/vehicles?q=${encodeId(query)}${suffix}`,
        );

        return data.vehicles;
    },

    /**
     * @param {string} key
     * @returns {Promise<object[]>}
     */
    async vehicleContacts(key) {
        const data = await http.request(`/vehicles/${encodeId(key)}/contacts`);

        return data.contacts;
    },

    /**
     * @param {string} key
     * @returns {Promise<object[]>}
     */
    async vehicleDrivers(key) {
        const data = await http.request(`/vehicles/${encodeId(key)}/drivers`);

        return data.drivers;
    },

    /* ─── Блокировки совместного открытия ─── */

    /**
     * @param {string} resourceType
     * @param {string} resourceKey
     * @param {string} label
     * @returns {Promise<object>}
     */
    async acquireDocumentLock(resourceType, resourceKey, label = "") {
        const data = await http.request("/document-locks", {
            method: "POST",
            body: { resourceType, resourceKey, label },
        });

        return data.lock;
    },

    /**
     * @param {string} id
     * @returns {Promise<object>}
     */
    async heartbeatDocumentLock(id) {
        const data = await http.request(
            `/document-locks/${encodeId(id)}/heartbeat`,
            { method: "POST", body: {} },
        );

        return data.lock;
    },

    /**
     * @param {string} id
     * @returns {Promise<void>}
     */
    releaseDocumentLock(id) {
        return http.request(`/document-locks/${encodeId(id)}`, {
            method: "DELETE",
        });
    },

    /**
     * @param {string} field
     * @param {string} value
     * @returns {Promise<object>}
     */
    async lookupVehicle(field, value) {
        const data = await http.request(
            `/vehicles/lookup?${field}=${encodeId(value)}`,
        );

        return data.vehicle;
    },

    /**
     * @param {string} key
     * @returns {Promise<object>}
     */
    vehicleStatistics(key) {
        return http.request(`/vehicles/${encodeId(key)}/statistics`);
    },

    /* ─── Диагностика и запчасти ─── */

    /**
     * @param {string} key
     * @param {number} revision
     * @param {object} body
     * @returns {Promise<object>}
     */
    diagnosis(key, revision, body) {
        return command(key, "/diagnostics", revision, body);
    },

    async allRecommendations() {
        const result = await http.request("/recommendations");
        return result.recommendations;
    },
    /**
     * @param {string} key
     * @param {number} revision
     * @param {object} body
     * @param {string} [partId]
     * @returns {Promise<object>}
     */
    async vehicleRecommendations(vehicleId) {
        const result = await http.request(
            `/recommendations?vehicleId=${encodeId(vehicleId)}`,
        );
        return result.recommendations;
    },
    async deferRecommendations(key, revision, selection) {
        const result = await http.request(
            `/requests/${encodeId(key)}/recommendations`,
            { method: "POST", body: { revision, ...selection } },
        );
        return { ...result, request: readRequest(result.request) };
    },
    async deleteRecommendationItems(id, revision, itemIds) {
        const result = await http.request(
            `/recommendations/${encodeId(id)}/delete-items`,
            { method: "POST", body: { revision, itemIds } },
        );
        return result.recommendation;
    },
    async restoreRecommendations(
        id,
        revision,
        itemIds,
        requestId = null,
        requestRevision = null,
    ) {
        const result = await http.request(
            `/recommendations/${encodeId(id)}/restore`,
            {
                method: "POST",
                body: { revision, itemIds, requestId, requestRevision },
            },
        );
        return { ...result, request: readRequest(result.request) };
    },
    async savePart(key, revision, body, partId) {
        if (partId) {
            const data = await http.request(
                `/requests/${encodeId(key)}/parts/${encodeId(partId)}`,
                { method: "PATCH", body: { revision, ...body } },
            );

            return readRequest(data.request);
        }

        return command(key, "/parts", revision, body);
    },

    /**
     * @param {string} key
     * @param {number} revision
     * @param {string} partId
     * @returns {Promise<object>}
     */
    removePart(key, revision, partId) {
        return command(key, `/parts/${encodeId(partId)}/remove`, revision);
    },

    /**
     * @param {string} key
     * @param {number} revision
     * @param {string} partId
     * @param {object} body
     * @returns {Promise<object>}
     */
    partStatus(key, revision, partId, body) {
        return command(
            key,
            `/parts/${encodeId(partId)}/status`,
            revision,
            body,
        );
    },

    /**
     * @param {string} key
     * @param {number} revision
     * @param {string} partId
     * @param {object} body
     * @returns {Promise<object>}
     */
    partMovement(key, revision, partId, body) {
        return command(
            key,
            `/parts/${encodeId(partId)}/movements`,
            revision,
            body,
        );
    },

    /* ─── Закрытие ЗР: акт передачи ТС, документы, оплаты ─── */

    /**
     * Переформировать документы: СТО — акт передачи ТС, УК — комплект документов.
     *
     * @param {string} key
     * @param {number} revision
     * @returns {Promise<object>}
     */
    generateDocuments(key, revision) {
        return command(key, "/documents/generate", revision);
    },

    /**
     * СТО: подписанный водителем акт передачи ТС и сверка с доверенностью.
     *
     * @param {string} key
     * @param {number} revision
     * @param {{attachmentId: string, driverDocumentsVerified: boolean}} body
     * @returns {Promise<object>}
     */
    signTransferAct(key, revision, body) {
        return command(key, "/transfer-act/signed", revision, body);
    },

    /**
     * УК: отметка об оплате Заказчика.
     *
     * @param {string} key
     * @param {number} revision
     * @param {{paidAt: string, amount: number|string, comment?: string}} body
     * @returns {Promise<object>}
     */
    markCustomerPayment(key, revision, body) {
        return command(key, "/payments/customer", revision, body);
    },

    /**
     * УК: отметка об оплате в пользу СТО.
     *
     * @param {string} key
     * @param {number} revision
     * @param {{paidAt: string, amount: number|string, comment?: string}} body
     * @returns {Promise<object>}
     */
    markStationPayment(key, revision, body) {
        return command(key, "/payments/station", revision, body);
    },

    /**
     * УК: удалить принятую оплату Заказчика (только этап 8).
     *
     * @param {string} key
     * @param {number} revision
     * @returns {Promise<object>}
     */
    deleteCustomerPayment(key, revision) {
        return command(key, "/payments/customer", revision, {}, "DELETE");
    },

    /**
     * УК: удалить принятую оплату в пользу СТО (только этап 9).
     *
     * @param {string} key
     * @param {number} revision
     * @returns {Promise<object>}
     */
    deleteStationPayment(key, revision) {
        return command(key, "/payments/station", revision, {}, "DELETE");
    },

    /**
     * Предзаполненный «Лист приёма-передачи ТС» (PDF для печати и подписи).
     *
     * @param {string} key ЗР
     * @param {"in"|"out"} direction in — приём ТС на СТО, out — передача ТС Заказчику
     * @returns {Promise<Blob>}
     */
    async handoverSheetPdf(key, direction) {
        const response = await fetch(
            `${apiConfig.baseUrl}/requests/${encodeId(key)}/handover-sheet/${encodeId(direction)}`,
            { headers: { Authorization: `Bearer ${http.getToken()}` } },
        );

        if (!response.ok) {
            throw new ApiError("Не удалось сформировать лист приёма-передачи ТС", response.status);
        }

        return response.blob();
    },

    /**
     * PDF документа по заявке.
     *
     * @param {string} documentId
     * @returns {Promise<Blob>}
     */
    async requestDocumentPdf(documentId) {
        const response = await fetch(
            `${apiConfig.baseUrl}/request-documents/${encodeId(documentId)}/pdf`,
            { headers: { Authorization: `Bearer ${http.getToken()}` } },
        );

        if (!response.ok) {
            throw new ApiError("Не удалось скачать документ", response.status);
        }

        return response.blob();
    },

    /* ─── Отчёт ─── */

    /**
     * ЗР на этапах «Подтверждение оплаты Заказчика», «Оплата в СТО»,
     * «Заявка на ремонт закрыта» (по видимости ЛК).
     *
     * @returns {Promise<{rows: object[], stages: {value: number, label: string}[]}>}
     */
    async reportRequests() {
        return http.request("/reports/requests");
    },

    async reportCashFlow() {
        return http.request("/reports/cash-flow");
    },

    /* ─── Меню «Разработчик» (ЛК УК) ─── */

    /** @returns {Promise<{requests: object[], maxDelete: number}>} */
    developerRequests() {
        return http.request("/developer/requests");
    },

    /**
     * Удаляет ЗР со всеми файлами и связанными записями.
     *
     * @param {string[]} ids
     * @returns {Promise<{deletedIds: string[], files: number, removed: object}>}
     */
    developerDeleteRequests(ids) {
        return http.request("/developer/requests/delete", { method: "POST", body: { ids }, timeoutMs: DEVELOPER_TIMEOUT_MS });
    },

    /** @returns {Promise<{documents: object[], maxDelete: number}>} */
    developerStockDocuments() {
        return http.request("/developer/stock-documents");
    },

    /**
     * Удаляет Приходы и Реализации с оплатами и движениями по складу.
     *
     * @param {string[]} ids
     * @returns {Promise<{deletedIds: string[], movements: number, payments: number}>}
     */
    developerDeleteStockDocuments(ids) {
        return http.request("/developer/stock-documents/delete", { method: "POST", body: { ids }, timeoutMs: DEVELOPER_TIMEOUT_MS });
    },

    /** @returns {Promise<{users: object[], total: number}>} */
    developerNotifications() {
        return http.request("/developer/notifications");
    },

    /** @returns {Promise<{read: number}>} */
    developerReadAllNotifications() {
        return http.request("/developer/notifications/read-all", { method: "POST", body: {}, timeoutMs: DEVELOPER_TIMEOUT_MS });
    },

    /* ─── Склад ─── */

    warehouseSettings() {
        return http.request("/warehouse/settings");
    },
    saveWarehouseCostMethod(method) {
        return http.request("/warehouse/settings/cost-method", { method: "PUT", body: { method } });
    },
    saveWarehouseMarkup(markup) {
        return http.request("/warehouse/settings/markup", { method: "PUT", body: markup });
    },
    createWarehouse(name) {
        return http.request("/warehouse/warehouses", { method: "POST", body: { name } });
    },
    updateWarehouse(id, name) {
        return http.request(`/warehouse/warehouses/${encodeId(id)}`, { method: "PATCH", body: { name } });
    },
    deleteWarehouse(id) {
        return http.request(`/warehouse/warehouses/${encodeId(id)}`, { method: "DELETE" });
    },
    warehouseCounterparties() {
        return http.request("/warehouse/counterparties");
    },
    stockDocuments(type) {
        return http.request(`/warehouse/documents?type=${encodeURIComponent(type)}`);
    },
    stockDocument(id) {
        return http.request(`/warehouse/documents/${encodeId(id)}`);
    },
    saveStockDocument(id, body) {
        return id
            ? http.request(`/warehouse/documents/${encodeId(id)}`, { method: "PATCH", body })
            : http.request("/warehouse/documents", { method: "POST", body });
    },
    postStockDocument(id) {
        return http.request(`/warehouse/documents/${encodeId(id)}/post`, { method: "POST" });
    },
    unpostStockDocument(id) {
        return http.request(`/warehouse/documents/${encodeId(id)}/unpost`, { method: "POST" });
    },
    addStockDocumentPayment(id, payment) {
        return http.request(`/warehouse/documents/${encodeId(id)}/payments`, { method: "POST", body: payment });
    },
    deleteStockDocumentPayment(id, paymentId) {
        return http.request(`/warehouse/documents/${encodeId(id)}/payments/${encodeId(paymentId)}`, { method: "DELETE" });
    },
    deleteStockDocument(id) {
        return http.request(`/warehouse/documents/${encodeId(id)}`, { method: "DELETE" });
    },
    stockBalance(date, warehouseId = "") {
        const query = new URLSearchParams({ date });
        if (warehouseId) query.set("warehouseId", warehouseId);
        return http.request(`/warehouse/balance?${query}`);
    },
    requestStock(key, stationId, fromManager) {
        const params = new URLSearchParams();
        if (stationId !== undefined && stationId !== null) params.set("stationId", stationId);
        if (fromManager !== undefined && fromManager !== null) params.set("fromManager", fromManager ? "1" : "0");
        const query = params.toString() ? `?${params}` : "";
        return http.request(key ? `/requests/${encodeId(key)}/stock${query}` : `/warehouse/station-stock${query}`);
    },

    /* ─── Вложения ─── */

    /**
     * @param {string} key
     * @param {number} revision
     * @param {File} file
     * @param {string} purpose
     * @returns {Promise<object>}
     */
    async upload(key, revision, file, purpose) {
        const body = new FormData();
        body.append("revision", String(revision));
        body.append("purpose", purpose);
        body.append("file", file);

        const data = await http.request(
            `/requests/${encodeId(key)}/attachments`,
            {
                method: "POST",
                body,
                timeoutMs: UPLOAD_TIMEOUT_MS,
            },
        );

        return readRequest(data.request);
    },

    /**
     * @param {string} key
     * @returns {Promise<string>}
     */
    async attachmentUrl(key) {
        const data = await http.request(`/attachments/${encodeId(key)}/url`);

        return data.url;
    },

    /* ─── ЭДО (Мини-кабинет) ─── */

    /**
     * @param {object} filters
     * @returns {Promise<object>}
     */
    async listEdoDocuments(filters = {}) {
        const query = new URLSearchParams();
        if (filters.search) query.set("search", filters.search);
        if (filters.status) query.set("status", filters.status);

        return http.request(`/edo/documents?${query}`);
    },

    /**
     * @param {string} uuid
     * @returns {Promise<object>}
     */
    retryEdoDocument(uuid) {
        const uri = `/edo/documents/${uuid}/retry`;
        const data =  { method: "POST" };

        return http.request(uri, data);
    },

    /**
     * Привязка организации к Диадоку.
     * @param {string} clientId - BoxId
     * @param {string} refreshToken
     * @returns {Promise<object>}
     */
    async connectEdoOrganization(clientId, refreshToken) {
        const uri = "/edo/connect";
        const data = {
            method: "POST",
            body: {
                client_id: clientId,
                refresh_token: refreshToken,
                },
            };

        return http.request(uri, data);
    },

    /** Подключение организации пользователя к выбранному оператору ЭДО. */
    async getEdoSettings() {
        const response = await http.request("/edo/settings");

        return response.settings;
    },

    /**
     * Привязка организации к СБИС.
     * @param {{login: string, password: string}} credentials
     */
    async connectSbisOrganization({ login, password }) {
        return http.request("/edo/connect", {
            method: "POST",
            body: { login, password },
        });
    },

    /** СБИС: подготовить подписание документа, вернёт вложения (base64) для подписи. */
    prepareSbisSigning(uuid, certificateThumbprint = "", operationId = "") {
        return http.request(`/edo/documents/${uuid}/sbis/prepare`, {
            method: "POST",
            timeoutMs: EDO_RPC_TIMEOUT_MS,
            headers: operationId ? { "X-EDO-Operation-ID": operationId } : {},
            body: certificateThumbprint ? { certificate_thumbprint: certificateThumbprint } : {},
        });
    },

    /**
     * СБИС: выполнить подготовленное действие с подписями вложений.
     * @param {string} uuid
     * @param {Array<{id: string, signature: string}>} signatures
     */
    executeSbisSigning(uuid, signatures, operationId = "") {
        return http.request(`/edo/documents/${uuid}/sbis/execute`, {
            method: "POST",
            timeoutMs: EDO_RPC_TIMEOUT_MS,
            headers: operationId ? { "X-EDO-Operation-ID": operationId } : {},
            body: { signatures },
        });
    },

    reportSbisClientError(uuid, phase, code, operationId) {
        return http.request(`/edo/documents/${uuid}/sbis/client-error`, {
            method: "POST", timeoutMs: 3000,
            headers: operationId ? { "X-EDO-Operation-ID": operationId } : {},
            body: { phase, code },
        });
    },

    /**
     * Бумажная копия документа ЭДО (PDF): шаблон документа + сведения из ЭДО.
     * @param {string} uuid
     * @param {boolean} download
     * @returns {Promise<Blob>}
     */
    async edoPaperCopy(uuid, download = false) {
        const response = await fetch(
            `${apiConfig.baseUrl}/edo/documents/${encodeId(uuid)}/paper${download ? "?download=1" : ""}`,
            { headers: { Authorization: `Bearer ${http.getToken()}` } },
        );

        if (!response.ok) {
            let message = "Не удалось сформировать PDF документа ЭДО";
            try {
                message = (await response.json())?.error?.message || message;
            } catch {
                // ответ не JSON
            }
            throw new ApiError(message, response.status);
        }

        return response.blob();
    },

    /** СБИС: забрать изменения документов своей организации сейчас. */
    refreshSbisChanges() {
        return http.request("/edo/sbis/refresh", { method: "POST" });
    },
};

