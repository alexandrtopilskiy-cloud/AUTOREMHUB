/**
 * Хранилище заявок: in-memory state + сохранение в API по команде пользователя.
 *
 * Plain object store: Vue Options API makes it reactive through App.data().
 * Network state lives in memory; only layout preferences may use localStorage.
 */

import { requestFields } from "../data/permissions.js";
import { stoTimeRebookMode, stoReservationStatus } from "../api/stoScheduling.js";

/* Фоновое обновление справочников и references (ЗЧ, поставщики…), мс. */
const CATALOG_REFRESH_MS = 60_000;
// Раз в 10 минут справочники берутся целиком, без сверки версии, — страховка
// на случай изменения, которое версия не заметила.
const CATALOG_FULL_RELOAD_MS = 10 * 60_000;
let catalogsRefreshedAt = 0;

/**
 * Глубокое клонирование значения. `undefined` остаётся `undefined`.
 *
 * @template T
 * @param {T} value
 * @returns {T}
 */
function clone(value) {
    if (value === undefined) {
        return undefined;
    }

    return JSON.parse(JSON.stringify(value));
}

/**
 * Удаляет служебные поля интерфейса перед отправкой данных в API.
 * Они нужны только для стабильных ключей строк Vue и не являются частью домена.
 *
 * @param {unknown} value
 * @returns {unknown}
 */
export function stripClientMetadata(value) {
    if (Array.isArray(value)) {
        return value.map((item) => stripClientMetadata(item));
    }

    if (value !== null && typeof value === "object") {
        return Object.fromEntries(
            Object.entries(value)
                .filter(([key]) => !key.startsWith("_")&&
                        key !== "normApplicabilityLabel",
                )
                .map(([key, item]) => [key, stripClientMetadata(item)]),
        );
    }

    return value;
}

/** Снимок редактируемых полей запчастей для общего PATCH заявки. */
export function serializeParts(parts = []) {
    const fields = ['id', 'catalogPartId', 'name', 'article', 'unit', 'supplierId', 'qty', 'price',
        'comment', 'changeNote',
    ];
    return parts
        .filter((row ) => row.id || row.catalogPartId || String(row.name || '').trim(),
        )
        .map((row ) => Object.fromEntries(fields.map((key ) => [
            key,
            row[key] ?? (['qty', 'price'].includes(key) ? 0 : ''),
        ]),
            ),
        );
}

/** Пустое состояние реестра ЗР. */
function emptyRegistry() {
    return {
        rows: [],
        meta: { page: 1, perPage: 50, total: 0, lastPage: 1 },
        counts: { all: 0, action: 0 },
        params: { scope: "all", filters: {}, page: 1, perPage: 50 },
        loading: false,
        loaded: false,
    };
}

/**
 * Сравнение двух значений по JSON-представлению.
 *
 * @param {unknown} a
 * @param {unknown} b
 * @returns {boolean}
 */
function equal(a, b) {
    return JSON.stringify(a) === JSON.stringify(b);
}

/**
 * @typedef {object} RequestStore
 * @property {Array<object>} requests
 * @property {Array<object>} records
 * @property {Array<object>} notifications
 * @property {Array<object>} chatSummaries
 * @property {number} chatUnreadTotal
 * @property {Array<object>} changeRegistry
 * @property {object} references
 * @property {Record<string, boolean>} pending
 * @property {boolean} busy
 * @property {boolean} loading
 * @property {string} saveError
 * @property {{ id: string }|null} conflict
 * @property {number} generation
 */

/**
 * @param {object} api
 * @returns {RequestStore}
 */
export function createRequestStore(api) {
    /** @type {Map<string, object>} */
    const baselines = new Map();

    /** @type {Map<string, Promise<void>>} */
    const saves = new Map();

    /**
     * Порядковый номер последнего применённого ответа API по каждой заявке.
     * Нужен, чтобы ответ списка, запрошенный до сохранения или действия,
     * не откатил заявку к прежней ревизии.
     *
     * @type {Map<string, number>}
     */
    const acceptedAt = new Map();
    let acceptSeq = 0;

    /**
     * Обновляет кэш полных ЗР ответом сервера, не затирая несохранённые поля
     * формы и более свежие ответы, полученные, пока шёл запрос.
     *
     * Если за время запроса пользователь сохранил заявку (ревизия n → n + 1),
     * устаревший ответ с ревизией n не должен её перезаписать: иначе следующее
     * сохранение уходит со старой ревизией и сервер отвечает «Заявка уже
     * изменена другим пользователем», хотя заявка открыта в одном кабинете.
     *
     * @param {RequestStore} store
     * @param {Array<object>} remote
     * @param {number} since значение acceptSeq на момент запроса
     * @param {string[]} requested идентификаторы, которые запрашивались
     */
    // A transport failure, HTTP timeout/5xx or malformed success does not
    // prove the server rolled back a mutation. Known API rejections do.
    const definitiveRejection = (error) => [400, 401, 403, 404, 405, 409, 422, 423].includes(error?.status);
    const validObservation = (request, source) => request?.id === source.id
        && Number.isInteger(request.revision) && request.revision >= source.revision;

    function startOrdinaryReservation(store, source, kind) {
        acceptedAt.set(source.id, ++acceptSeq);
        store.stoTimeSubmissions[source.id] = {sourceRevision: source.revision, status: "sending", kind};
    }

    async function reconcileOrdinaryFailure(store, source, kind, version, unsent = {}) {
        if (version !== store.generation) return;
        // A concurrent newer GET may already have established the outcome.
        if (store.stoTimeSubmissions[source.id]) {
            store.stoTimeSubmissions[source.id] = {sourceRevision: source.revision, status: "unknown", kind};
        }
        try {
            const fresh = await api.getRequest(source.id);
            if (version !== store.generation) return;
            if (validObservation(fresh, source) && fresh.revision >= (store.get(source.id)?.revision ?? -1)) {
                store.accept(fresh, unsent);
            }
        } catch {
            // No replay; the explicit refresh and normal poll are GET only.
        }
        if (version === store.generation) store.reloadRegistrySilently();
    }

    function clearObservedStoSubmission(store, request) {
        const fence = store.stoTimeSubmissions[request.id];
        if (fence && request.revision > fence.sourceRevision) delete store.stoTimeSubmissions[request.id];
    }

    function applyRemoteRequests(store, remote, since, requested = []) {
        const keepLocal = (id) =>
            store.pending[id] || saves.has(id) || (acceptedAt.get(id) || 0) > since;
        const remoteIds = new Set(remote.map((request) => request.id));

        for (const request of remote) {
            const index = store.requests.findIndex((item) => item.id === request.id);
            const local = index >= 0 ? store.requests[index] : null;

            if (local && (keepLocal(request.id) || local.revision > request.revision)) {
                continue;
            }

            if (index >= 0) {
                store.requests[index] = request;
            } else {
                store.requests.push(request);
            }

            // Эталон берём из ответа, а не из store.get(id): в App.data()
            // хранилище реактивно и get() возвращает Proxy.
            baselines.set(request.id, clone(request));
            clearObservedStoSubmission(store, request);
        }

        // Удалённые или недоступные ЗР сервер не вернул — убираем из кэша.
        const missing = new Set(
            requested.filter((id) => !remoteIds.has(id) && !keepLocal(id)),
        );

        if (missing.size) {
            store.requests = store.requests.filter((item) => !missing.has(item.id));

            for (const id of missing) {
                baselines.delete(id);
                delete store.stoTimeSubmissions[id];
            }
        }
    }

    /** Номер последнего запроса реестра: устаревший ответ не применяется. */
    let registrySeq = 0;

    // Версии справочников из прошлого ответа (см. CatalogVersionService на API).
    let catalogVersion = "";
    let referencesVersion = "";
    let catalogsFullAt = 0;

    const fullCatalogReload = () => Date.now() - catalogsFullAt >= CATALOG_FULL_RELOAD_MS;

    // Ответ справочников: rows === null — не изменились. Версию запоминает
    // вызывающий после проверки generation, чтобы ответ, пришедший после
    // выхода из кабинета, не записал версию без данных.
    /** @returns {Promise<{rows: object[]|null, version: string}>} */
    async function fetchCatalogs(force) {
        if (typeof api.catalogDelta !== "function") return { rows: await api.listCatalogs(), version: "" };
        const result = await api.catalogDelta(force ? "" : catalogVersion);
        return { rows: result.unchanged ? null : result.records || [], version: result.version || "" };
    }

    /** @returns {Promise<{rows: object|null, version: string}>} */
    async function fetchReferences(force) {
        if (typeof api.referencesDelta !== "function") return { rows: await api.references(), version: "" };
        const result = await api.referencesDelta(force ? "" : referencesVersion);
        return { rows: result.unchanged ? null : result.data || {}, version: result.version || "" };
    }

    /** @type {Map<string, Promise<object|undefined>>} */
    const loads = new Map();

    return {
        /* ─── Состояние ─── */

        /** Кэш полных ЗР: открытые вкладки, выбранная строка, несохранённые. */
        requests: [],
        /** Текущая страница реестра ЗР (лёгкие строки с сервера). */
        registry: emptyRegistry(),
        records: [],
        notifications: [],
        chatSummaries: [],
        chatUnreadTotal: 0,
        changeRegistry: [],
        references: {
            reasons: [],
            workTypes: [],
            timeNorms: [],
            normApplicabilities: [],
            workGroups: [],
            regulations: [],
            suppliers: [],
            parts: [],
            partUnits: [],
            organizations: [],
            accessRights: [],
        },
        pending: {},
        stoTimeSubmissions: {},
        busy: false,
        loading: false,
        saveError: "",
        conflict: null,
        generation: 0,

        /* ─── Вычисляемые ─── */

        get dirty() {
            return Object.values(this.pending).some(Boolean);
        },

        /* ─── Чтение ─── */

        get(id) {
            return this.requests.find((request) => request.id === id);
        },

        stoTimeFenced(id) {
            return !!stoReservationStatus(this.get(id), this.stoTimeSubmissions[id]);
        },

        /**
         * Строки реестра. Если полная ЗР в кэше не старее строки, показываем её:
         * так в списке сразу видны локальные правки и результат действий.
         */
        registryRows() {
            return this.registry.rows.map((row) => {
                const full = this.get(row.id);

                return full && full.revision >= row.revision ? full : row;
            });
        },

        /** Полная ЗР из кэша или лёгкая строка реестра. */
        find(id) {
            return this.get(id) || this.registry.rows.find((row) => row.id === id);
        },

        /**
         * Гарантирует полную ЗР в кэше (открытие вкладки, предпросмотр).
         *
         * @param {string} id
         * @returns {Promise<object|undefined>}
         */
        async ensure(id) {
            if (!id) {
                return undefined;
            }

            const cached = this.get(id);

            if (cached) {
                return cached;
            }

            if (loads.has(id)) {
                return loads.get(id);
            }

            const version = this.generation;
            const task = (async () => {
                const request = await api.getRequest(id);

                if (version !== this.generation) {
                    return undefined;
                }

                if (!this.get(id)) {
                    this.accept(request);
                }

                return this.get(id);
            })();

            loads.set(id, task);

            try {
                return await task;
            } finally {
                loads.delete(id);
            }
        },

        /**
         * Убирает из кэша полные ЗР, которые больше не нужны интерфейсу.
         * Несохранённые и сохраняемые остаются.
         *
         * @param {string[]} keepIds
         */
        prune(keepIds = []) {
            const keep = new Set(keepIds);
            const removed = this.requests.filter(
                (request) =>
                    !keep.has(request.id) && !this.pending[request.id] && !saves.has(request.id)
                    && !this.stoTimeSubmissions[request.id],
            );

            if (!removed.length) {
                return;
            }

            const ids = new Set(removed.map((request) => request.id));
            this.requests = this.requests.filter((request) => !ids.has(request.id));

            for (const id of ids) {
                baselines.delete(id);
                acceptedAt.delete(id);
                delete this.pending[id];
            }
        },

        /**
         * Загружает страницу реестра ЗР с фильтрами колонок и счётчики меню.
         *
         * @param {{scope?: string, filters?: object, page?: number, perPage?: number}} [params]
         */
        async loadRegistry(params = this.registry.params) {
            const version = this.generation;
            const seq = ++registrySeq;
            const next = {
                scope: params.scope === "action" ? "action" : "all",
                filters: { ...(params.filters || {}) },
                page: Math.max(1, Number(params.page) || 1),
                perPage: Number(params.perPage) || this.registry.params.perPage || 50,
            };

            this.registry.params = next;
            this.registry.loading = true;

            try {
                const data = await api.listRequests({
                    scope: next.scope,
                    page: next.page,
                    perPage: next.perPage,
                    ...next.filters,
                });

                if (version !== this.generation || seq !== registrySeq) {
                    return;
                }

                this.registry.rows = data.requests;
                this.registry.meta = data.meta;
                this.registry.counts = data.counts;
                this.registry.loaded = true;

                // После удаления/фильтра текущая страница могла опустеть.
                if (data.requests.length === 0 && next.page > 1 && data.meta.lastPage < next.page) {
                    await this.loadRegistry({ ...next, page: data.meta.lastPage });
                }
            } finally {
                if (version === this.generation && seq === registrySeq) {
                    this.registry.loading = false;
                }
            }
        },

        /** Фоновая перезагрузка реестра после действия; ошибки повторит опрос. */
        reloadRegistrySilently() {
            this.loadRegistry().catch(() => {});
        },

        changed(id) {
            const request = this.get(id);
            const baseline = baselines.get(id);

            const fields = requestFields.filter(
                (key) => !equal(request?.[key], baseline?.[key]),
            );

            return Object.fromEntries(
                fields.map((key) => [
                    key,
                    key === "parts" ? serializeParts(request[key]) : stripClientMetadata(clone(request[key])),
                ]),
            );
        },

        /* ─── Применение ответа API ─── */

        accept(server, unsent = {}) {
            const local = this.get(server.id);

            if (local) {
                Object.assign(local, clone(server), unsent);
            } else {
                this.requests.unshift(clone(server));
            }

            baselines.set(server.id, clone(server));
            acceptedAt.set(server.id, ++acceptSeq);

            this.pending[server.id] = Object.keys(unsent).length > 0;
            clearObservedStoSubmission(this, server);
        },

        /* ─── Загрузка ─── */

        async refresh() {
            const version = this.generation;
            const since = acceptSeq;
            catalogsRefreshedAt = Date.now();

            this.loading = true;

            try {
                const ids = this.requests.map((request) => request.id);
                const force = fullCatalogReload();
                const [remote, , records, refs, notifications, chats] = await Promise.all([
                    api.getRequests(ids),
                    this.loadRegistry().then(() => null),
                    fetchCatalogs(force),
                    fetchReferences(force),
                    api.listNotifications(),
                    api.chatSummary(),
                ]);

                if (version !== this.generation) {
                    return;
                }

                applyRemoteRequests(this, remote, since, ids);

                if (force) catalogsFullAt = Date.now();
                catalogVersion = records.version;
                referencesVersion = refs.version;
                if (records.rows !== null) this.records = records.rows;
                if (refs.rows !== null) this.references = refs.rows;
                this.notifications = notifications;
                this.chatSummaries = chats.chats;
                this.chatUnreadTotal = chats.unreadTotal;
            } finally {
                if (version === this.generation) {
                    this.loading = false;
                }
            }
        },

        /**
         * Фоновая синхронизация. Не загружает тяжёлые справочники и нормы
         * времени: они обновляются при входе и после профильных операций.
         */
        /**
         * @param {string[]|null} [keepIds] ЗР, нужные интерфейсу (открытые
         *   вкладки, выбранная строка); остальные полные ЗР убираются из кэша.
         */
        async refreshLive(keepIds = null) {
            const version = this.generation;
            const since = acceptSeq;

            if (Array.isArray(keepIds)) {
                this.prune(keepIds);
            }

            const ids = this.requests.map((request) => request.id);
            const [remote, , notifications, chats] = await Promise.all([
                api.getRequests(ids),
                this.loadRegistry(),
                api.listNotifications(),
                api.chatSummary(),
            ]);

            if (version !== this.generation) {
                return;
            }

            applyRemoteRequests(this, remote, since, ids);
            const knownNotifications = new Set(this.notifications.map((item) => item.id),
            );
            const manufacturerChanged = notifications.some((item) => item.kind === "manufacturer_reviewed" && !knownNotifications.has(item.id),
            );
            this.notifications = notifications;
            this.chatSummaries = chats.chats;
            this.chatUnreadTotal = chats.unreadTotal;
            // Справочники (ЗЧ, поставщики и т.д.) общие для УК и СТО: то, что добавил
            // другой кабинет, подтягивается без перезагрузки страницы.
            if (manufacturerChanged || Date.now() - catalogsRefreshedAt >= CATALOG_REFRESH_MS) {
                await this.refreshCatalogs(true);
            }
        },

        /**
         * Обновляет только справочники. Используется после операций, результат
         * которых нельзя безопасно применить локально (например, согласование).
         *
         * @param {boolean} includeReferences
         */
        async refreshCatalogs(includeReferences = false) {
            const version = this.generation;
            if (includeReferences) catalogsRefreshedAt = Date.now();
            const force = fullCatalogReload();
            const tasks = [fetchCatalogs(force)];

            if (includeReferences) {
                tasks.push(fetchReferences(force));
            }

            const [records, references] = await Promise.all(tasks);

            if (version !== this.generation) {
                return;
            }

            // Без справочных списков версия /reference-data не сверялась —
            // полная загрузка засчитывается, только если взяли оба ответа.
            if (force && includeReferences) catalogsFullAt = Date.now();
            catalogVersion = records.version;
            if (records.rows !== null) this.records = records.rows;

            if (includeReferences) {
                referencesVersion = references.version;
                if (references.rows !== null) this.references = references.rows;
            }
        },

        upsertRecord(record) {
            if (!record?.id) {
                return;
            }

            const index = this.records.findIndex((item) => item.id === record.id,
            );

            if (index >= 0) {
                this.records[index] = clone(record);
            } else {
                this.records.unshift(clone(record));
            }

            if (record.kind === "partManufacturers" && (record.status !== "approved" || !record.active)) {
                this.references.partManufacturers = (this.references.partManufacturers || []).filter((row) => row.id !== record.id);
                return;
            }
            const referenceRows = this.references[record.kind];

            if (Array.isArray(referenceRows)) {
                const referenceIndex = referenceRows.findIndex(
                    (item) => item.id === record.id,
                );

                if (referenceIndex >= 0) {
                    referenceRows[referenceIndex] = clone(record);
                } else {
                    referenceRows.unshift(clone(record));
                }
            }
        },

        removeRecord(id) {
            this.records = this.records.filter((item) => item.id !== id);

            for (const [key, rows] of Object.entries(this.references)) {
                if (Array.isArray(rows)) {
                    this.references[key] = rows.filter((item) => item.id !== id,
                    );
                }
            }
        },

        async refreshNotifications() {
            this.notifications = await api.listNotifications();
        },

        async refreshChatSummaries() {
            const version = this.generation;
            const data = await api.chatSummary();

            if (version !== this.generation) return;
            this.chatSummaries = data.chats;
            this.chatUnreadTotal = data.unreadTotal;
        },

        async refreshChangeRegistry() {
            this.changeRegistry = await api.changeRegistry();

            return this.changeRegistry;
        },

        async readNotification(id) {
            const notification = await api.readNotification(id);
            const index = this.notifications.findIndex((item) => item.id === id,
            );

            if (index >= 0) {
                if (notification.deleted) {
                    this.notifications.splice(index, 1);
                } else {
                    this.notifications[index] = notification;
                }
            }

            return notification;
        },

        /* ─── Сохранение ─── */

        async save(id) {
            if (this.stoTimeFenced(id)) throw new Error('Ожидается сверка операции с резервом СТО.');
            if (saves.has(id)) {
                await saves.get(id);

                if (this.pending[id]) {
                    return this.save(id);
                }

                return;
            }

            const version = this.generation;
            const local = this.get(id);

            if (!local) {
                return;
            }

            const patch = this.changed(id);

            if (Object.keys(patch).length === 0) {
                this.pending[id] = false;

                return;
            }

            const before = clone(local);
            const baseline = baselines.get(id);
            const releasingStation = baseline?.stage === 1 && baseline.stoStageOneTiming?.state === 'held'
                && Object.hasOwn(patch, 'stationId');
            if (releasingStation && Object.keys(patch).length !== 1) {
                throw new Error('Сначала сохраните смену СТО отдельно от остальных изменений заявки.');
            }
            if (releasingStation && this.busy) throw new Error("Дождитесь завершения текущей операции");
            if (releasingStation) {
                this.busy = true;
                startOrdinaryReservation(this, baseline, "station_reassignment");
            }

            const task = (async () => {
                try {
                    const saved = await api.updateRequest(
                        id,
                        before.revision,
                        patch,
                    );

                    if (version !== this.generation) {
                        return;
                    }

                    if (releasingStation && (!validObservation(saved, baseline) || saved.revision === baseline.revision)) {
                        throw new Error("Ответ изменения СТО не подтверждён.");
                    }
                    const unsent = Object.fromEntries(
                        requestFields
                            .filter((key) => (!releasingStation || key !== "stationId") && !equal(local[key], before[key]))
                            .map((key) => [key, clone(local[key])]),
                    );

                    this.accept(saved, unsent);
                    if (saved.stoReservationTransition != null) this.reloadRegistrySilently();
                    this.saveError = "";
                } catch (e) {
                    if (version !== this.generation) return;
                    if (releasingStation) {
                        if (definitiveRejection(e)) {
                            delete this.stoTimeSubmissions[id];
                        } else {
                            // The submitted station is an intent, not an unsaved
                            // local assignment to replay. Preserve only edits made
                            // after sending, other than the uncertain station.
                            const unsent = Object.fromEntries(requestFields
                                .filter(key => key !== "stationId" && !equal(local[key], before[key]))
                                .map(key => [key, clone(local[key])]));
                            this.accept(baseline, unsent);
                            await reconcileOrdinaryFailure(this, baseline, "station_reassignment", version, unsent);
                            if (version !== this.generation) return;
                            this.saveError = "Ответ смены СТО не подтверждён. Проверьте состояние заявки; при отсутствии изменений выберите СТО заново.";
                            throw new Error(this.saveError);
                        }
                    }
                    this.saveError = e.message;

                    if (e.status === 409) {
                        this.conflict = { id };
                    }

                    throw e;
                }
            })();

            saves.set(id, task);

            try {
                await task;
            } finally {
                saves.delete(id);
                if (releasingStation && version === this.generation) this.busy = false;
            }
        },

        /* ─── Несохранённые изменения ─── */

        touch(id) {
            this.pending[id] = true;
        },

        async flush() {
            await Promise.all([...saves.values()]);
        },

        discard(id) {
            const request = this.get(id);
            const baseline = baselines.get(id);

            if (request && baseline) {
                Object.assign(request, clone(baseline));
            }

            this.pending[id] = false;
            this.saveError = "";

            if (this.conflict?.id === id) {
                this.conflict = null;
            }
        },

        /* ─── Создание ─── */

        async create() {
            if (this.busy) {
                return null;
            }

            this.busy = true;

            try {
                const request = await api.createRequest();

                this.accept(request);
                this.registry.counts = {
                    ...this.registry.counts,
                    all: (this.registry.counts.all || 0) + 1,
                };
                this.reloadRegistrySilently();

                return this.get(request.id);
            } finally {
                this.busy = false;
            }
        },

        /** ЗР удалены на сервере (меню «Разработчик»): убираем их из кэша и реестра. */
        forgetRequests(ids) {
            const gone = new Set(ids);
            this.requests = this.requests.filter((request) => !gone.has(request.id));
            this.registry.rows = this.registry.rows.filter((request) => !gone.has(request.id));
            for (const id of gone) {
                baselines.delete(id);
                acceptedAt.delete(id);
                delete this.pending[id];
            }
            this.reloadRegistrySilently();
        },

        async deleteDrafts(ids) {
            if (this.busy) {
                throw new Error("Дождитесь завершения текущей операции");
            }

            const uniqueIds = [...new Set(ids)];

            if (!uniqueIds.length) {
                return [];
            }

            this.busy = true;

            try {
                const deletedIds = await api.deleteDrafts(uniqueIds);
                const deleted = new Set(deletedIds);

                this.requests = this.requests.filter(
                    (request) => !deleted.has(request.id),
                );

                this.registry.rows = this.registry.rows.filter(
                    (request) => !deleted.has(request.id),
                );

                for (const id of deleted) {
                    baselines.delete(id);
                    delete this.pending[id];
                }

                this.reloadRegistrySilently();

                return deletedIds;
            } catch (error) {
                this.saveError = error.message;
                throw error;
            } finally {
                this.busy = false;
            }
        },

        /* ─── Действия ─── */

        async act(id, method, ...args) {
            if (this.stoTimeFenced(id)) throw new Error('Ожидается сверка операции с резервом СТО.');
            if (this.busy || saves.has(id)) {
                throw new Error("Дождитесь завершения текущей операции");
            }

            const version = this.generation;
            const source = clone(this.get(id));
            const kind = source?.stage === 1 && method === "transition" && args[0] === "return"
                && source.stoStageOneTiming?.mode !== "legacy" ? "stage_release"
                : source?.stage === 3 && method === "customerSlotDecision" && args[0] === "accepted"
                    && source.stoTimeRebookMode !== "legacy" ? "stage_confirm" : null;
            this.busy = true;
            let sent = false;

            try {
                if (this.pending[id]) {
                    throw new Error("Сначала сохраните изменения кнопкой «Сохранить»");
                }

                if (kind) startOrdinaryReservation(this, source, kind);
                sent = true;
                const request = await api[method](id, source.revision, ...args);
                if (version !== this.generation) return;
                if (kind && (!validObservation(request, source) || request.revision === source.revision)) {
                    throw new Error("Ответ операции с резервом не подтверждён.");
                }

                // Do not roll back a newer canonical response from live polling.
                if (!kind || request.revision >= (this.get(id)?.revision ?? -1)) this.accept(request);
                this.reloadRegistrySilently();
                this.saveError = "";

                return kind ? this.get(id) : request;
            } catch (e) {
                if (version !== this.generation) return;
                if (kind && sent) {
                    if (definitiveRejection(e)) {
                        delete this.stoTimeSubmissions[id];
                    } else {
                        await reconcileOrdinaryFailure(this, source, kind, version);
                        if (version !== this.generation) return;
                        const observed = this.get(id);
                        // Only the canonical server projection can acknowledge a
                        // lost customer response. Keep the reservation fence.
                        if (kind === 'stage_confirm' && observed?.revision > source.revision
                            && observed.customerConfirmationAccepted === true) {
                            this.saveError = "";
                            return observed;
                        }
                        this.saveError = "Ответ операции с резервом СТО не подтверждён. Проверьте состояние заявки перед повторным действием.";
                        throw new Error(this.saveError);
                    }
                }
                this.saveError = e.message;
                if (e.status === 409 && !String(e.details?.error?.code ?? '').startsWith('STO_PRODUCTION_')) this.conflict = { id };
                throw e;
            } finally {
                if (version === this.generation) this.busy = false;
            }
        },

        /** Execute one exact rebook; 202 means queued, never synthesize a request revision/slot. */
        async submitStoTime(id, preview, selectionKey, comment) {
            if (this.busy || this.pending[id] || saves.has(id) || this.stoTimeFenced(id)) {
                throw new Error("Сохраните изменения и дождитесь завершения операции.");
            }
            const source = clone(this.get(id));
            if (stoTimeRebookMode(source) !== "select" || preview?.requestId !== id
                || preview.revision !== source.revision || preview.stage !== source.stage) {
                throw new Error("Выбранное время устарело. Обновите заявку.");
            }
            const version = this.generation;
            this.busy = true;
            acceptedAt.set(id, ++acceptSeq);
            this.stoTimeSubmissions[id] = {sourceRevision: source.revision, status: "sending"};
            let receipt = null;
            let failure = null;
            try {
                try {
                    receipt = await api.selectStoTime(source, preview, selectionKey, comment);
                } catch (error) {
                    failure = error;
                }
                if (version !== this.generation) return;
                if (this.stoTimeSubmissions[id]) {
                    this.stoTimeSubmissions[id] = {
                        sourceRevision: source.revision, status: receipt ? "pending" : "unknown",
                    };
                }
                // Read-only reconciliation even after transport failure. A known 202
                // remains fenced until an authoritative newer revision is observed.
                try {
                    const fresh = await api.getRequest(id);
                    if (version !== this.generation) return;
                    if (fresh.revision >= (this.get(id)?.revision ?? -1)) this.accept(fresh);
                    if (failure?.status >= 400 && failure.status < 500 && fresh.revision === source.revision
                        && !fresh.stoReservationTransition) delete this.stoTimeSubmissions[id];
                } catch {
                    // Keep the fence; ordinary live polling or explicit refresh retries GET only.
                }
                this.reloadRegistrySilently();
                if (failure) {
                    if (this.stoTimeSubmissions[id]) {
                        throw new Error("Результат переноса не подтверждён. Закройте окно и обновите заявку перед повторной попыткой.");
                    }
                    throw failure;
                }
                this.saveError = "";
                return receipt;
            } finally {
                if (version === this.generation) this.busy = false;
            }
        },

        async refreshStoTime(id) {
            if (this.busy || saves.has(id) || (this.pending[id] && !this.stoTimeFenced(id))) {
                throw new Error("Дождитесь завершения текущей операции.");
            }
            const version = this.generation;
            this.busy = true;
            try {
                const fresh = await api.getRequest(id);
                if (version !== this.generation) return;
                const current = this.get(id);
                if (!current || !validObservation(fresh, current)) {
                    throw new Error("Получен устаревший ответ. Обновите заявку ещё раз.");
                }
                // Do not send or discard any exceptional edits made while saving.
                const unsent = this.pending[id] ? this.changed(id) : {};
                this.accept(fresh, unsent);
                const fence = this.stoTimeSubmissions[id];
                // An explicit successful refresh after an ambiguous response may
                // reopen the decision only if the unchanged source is authoritative.
                if (fence?.status === "unknown" && fresh.revision === fence.sourceRevision
                    && !fresh.stoReservationTransition) delete this.stoTimeSubmissions[id];
                this.reloadRegistrySilently();
                return this.get(id);
            } finally {
                if (version === this.generation) this.busy = false;
            }
        },

        /* ─── Разрешение конфликта ─── */

        async resolveConflict(choice) {
            if (!this.conflict) {
                return;
            }

            const { id } = this.conflict;

            if (saves.has(id)) {
                try {
                    await saves.get(id);
                } catch {
                    // Игнорируем предыдущую ошибку — сейчас перезапрашиваем сервер.
                }
            }

            const before = clone(this.get(id));
            const patch = this.changed(id);
            const fresh = await api.getRequest(id);

            if (choice === "mine" && (this.stoTimeFenced(id) || stoReservationStatus(fresh)
                || (fresh.stage === 1 && fresh.stoStageOneTiming?.state === "held" && Object.hasOwn(patch, "stationId")))) {
                throw new Error("Примите данные сервера, проверьте резерв СТО и выполните изменение отдельно.");
            }

            const result =
                choice === "mine" && Object.keys(patch).length > 0
                    ? await api.updateRequest(id, fresh.revision, patch)
                    : fresh;

            const local = this.get(id);

            const unsent =
                choice === "mine"
                    ? Object.fromEntries(
                          requestFields
                              .filter((key) => !equal(local[key], before[key]))
                              .map((key) => [key, clone(local[key])]),
                      )
                    : {};

            this.accept(result, unsent);
            this.conflict = null;
            this.saveError = "";

            if (this.pending[id]) {
                await this.save(id);
            }
        },

        /* ─── Сброс ─── */

        reset() {
            this.generation++;
            baselines.clear();
            acceptedAt.clear();

            loads.clear();
            registrySeq++;
            this.requests = [];
            this.registry = emptyRegistry();
            this.records = [];
            catalogVersion = "";
            referencesVersion = "";
            catalogsFullAt = 0;
            this.notifications = [];
            this.chatSummaries = [];
            this.chatUnreadTotal = 0;
            this.changeRegistry = [];
            this.pending = {};
            this.stoTimeSubmissions = {};
            this.busy = false;
            this.saveError = "";
            this.conflict = null;
            this.loading = false;
        },
    };
}


