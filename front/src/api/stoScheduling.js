// Time correction uses the exact server preview, not an arbitrary local slot.
const VALID_KEY = /^[a-f0-9]{64}$/;
const UTC = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{3})?Z$/;
const DAY_MS = 86400000;

function validDate(value) {
    return typeof value === "string" && UTC.test(value) && Number.isFinite(Date.parse(value));
}

function planningInput(request, from, to, limit, operations, routing = false) {
    if (!request?.id || !Number.isInteger(request.revision) || request.revision < 0
        || ![1, 2, 3].includes(request.stage) || stoTimeRebookMode(request) !== "select") {
        throw new Error("Выбор времени СТО недоступен. Обновите заявку.");
    }
    if (!validDate(from) || !validDate(to) || Date.parse(to) <= Date.parse(from)
        || Date.parse(to) - Date.parse(from) > 31 * DAY_MS
        || !Number.isInteger(limit) || limit < 1 || limit > 20) {
        throw new Error("Укажите период в UTC не более 31 дня.");
    }
    const planning = {revision: request.revision, from, to, limit};
    if (routing) {
        if (request.stage !== 1 || operations !== undefined) throw new Error('План работ формируется из заявки.');
        planning.routing = true;
    } else if (request.stage === 1 && request.stoStageOneTiming.state !== 'held') {
        const lines = request.works || [];
        if (!Array.isArray(operations) || !lines.length || lines.length > 50 || operations.length !== lines.length) {
            throw new Error('Укажите длительность каждой сохранённой работы.');
        }
        const configured = request.stoStageOneTiming.planningMode === 'configured';
        const ids = new Set(lines.map(line => line.id));
        if (ids.size !== lines.length || operations.some(op => !ids.has(op.operationId)
            || !Number.isInteger(op.durationMinutes) || op.durationMinutes < 1 || op.durationMinutes > 44640
            || !Array.isArray(op.dependsOn) || op.dependsOn.some(id => !ids.has(id) || id === op.operationId)
            || new Set(op.dependsOn).size !== op.dependsOn.length)
            || new Set(operations.map(op => op.operationId)).size !== lines.length) {
            throw new Error('Проверьте длительности и зависимости сохранённых работ.');
        }
        // Copy only the exact planning contract; never send catalog or peer metadata.
        planning.operations = operations.map(({operationId, durationMinutes, dependsOn}) => ({operationId, durationMinutes, dependsOn: configured ? [] : [...dependsOn]}));
    }
    return planning;
}

// A request GET is the authority for stage, slot and status.
// Missing mode/unknown mode must never silently become legacy.
export function stoTimeRebookMode(request) {
    if (request?.stoReservationTransition != null) return "blocked";
    const mode = request?.stage === 1 ? request.stoStageOneTiming?.mode : request?.stoTimeRebookMode;
    if (request?.stage === 1 && !['none', 'released', 'held'].includes(request.stoStageOneTiming?.state)) return 'blocked';
    return ['legacy', 'select'].includes(mode) ? mode : 'blocked';
}

// Any canonical reservation intent is unresolved until it disappears from a
// fresh request resource, including a delivered effect awaiting local application.
export function stoReservationStatus(request, submission) {
    if (request?.stoReservationTransition != null) {
        return request.stoReservationTransition.status || 'pending';
    }
    const state = request?.stage === 1 ? request.stoStageOneTiming?.state : null;
    if (['pending', 'needs_review', 'confirmed'].includes(state)) {
        return state === 'confirmed' ? 'needs_review' : state;
    }
    return submission?.status || '';
}

export function stoReservationPendingMessage(request) {
    const intent = request?.stoReservationTransition;
    if (intent?.kind === 'expiry') return 'Срок согласования истёк. Освобождается резерв СТО.';
    if (intent?.kind === 'manager_advance') return 'Ожидается резервирование времени и передача заявки.';
    if (intent?.kind === 'station_reassignment') return 'Ожидается освобождение резерва прежней СТО.';
    if (intent?.action === 'confirm') return 'Ожидается подтверждение записи СТО.';
    if (intent?.action === 'release') return 'Ожидается освобождение резерва СТО.';
    return 'Перенос времени СТО обрабатывается.';
}

// A newer authoritative request at the intended different stage proves
// completion; disappearance of a local pending marker alone does not.
export function stoReservationCompletionMessage(previous, current) {
    const intent = previous?.intent;
    if (!intent || previous.id !== current?.id || current.status
        || !Number.isInteger(intent.revision) || !Number.isInteger(current.revision)
        || current.revision <= intent.revision || previous.stage === current.stage
        || intent.targetStage !== current.stage) return "";
    const action = intent.kind === "expiry" ? "Срок согласования истёк. Резерв СТО освобождён."
        : intent.kind === "time_rebook" ? "Время визита перенесено."
        : intent.kind === "manager_advance" ? "Время зарезервировано."
        : intent.action === "confirm" ? "Запись СТО подтверждена."
        : intent.action === "release" ? "Резерв СТО освобождён." : "";
    return action ? `${action} ${current.statusLabel ? "Этап: " + current.statusLabel + "." : ""}`.trim() : "";
}

// Browser supplies only a valid envelope. ARH derives the actual UTC horizon
// and preferred start from the saved visit in the service time zone.
export function routingSearch(request) {
    if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(request?.slot || '')) {
        throw new Error('Укажите желаемое время визита.');
    }
    const start = Date.parse(request.slot + ':00Z');
    if (!Number.isFinite(start)) throw new Error('Укажите желаемое время визита.');
    return {from: new Date(start).toISOString(), to: new Date(start + 31 * DAY_MS).toISOString(), routing: true};
}

export function isMultiDayRoute(route, utcOffset) {
    const date = value => new Date(Date.parse(value) + utcOffset * 60000).toISOString().slice(0, 10);
    return date(route.start) !== date(route.end);
}

export function exactRoutingOption(preview) {
    return preview?.routes?.find(route => Date.parse(route.start) === Date.parse(preview.preferredStart)) || null;
}

export function createStoSchedulingApi(http) {
    const path = (id, suffix) => `/requests/${encodeURIComponent(id)}/${suffix}`;
    return {
        async previewStoTime(request, {from, to, limit = 10, operations, routing = false}) {
            if (stoTimeRebookMode(request) !== "select") {
                throw new Error("Выбор времени СТО недоступен. Обновите заявку.");
            }
            const planning = planningInput(request, from, to, limit, operations, routing);
            const result = await http.request(path(request.id, "sto-availability"), {
                method: "POST", body: planning,
            });
            if (result?.state !== "connected" || result.revision !== planning.revision
                || result.advisory !== true || !Array.isArray(result.routes)
                || result.routes.length > limit
                || (routing && !validDate(result.preferredStart))
                || !Number.isInteger(result.utcOffset) || result.utcOffset < -720 || result.utcOffset > 840
                || result.routes.some(route => !VALID_KEY.test(route?.selectionKey || "")
                    || !validDate(route.start) || !validDate(route.end) || Date.parse(route.end) <= Date.parse(route.start))
                || new Set(result.routes.map(route => route.selectionKey)).size !== result.routes.length) {
                throw new Error("Доступность СТО изменилась. Обновите заявку.");
            }
            // Keep the exact horizon and revision; never pass peer identity or
            // replacement metadata to the selection endpoint from the browser.
            return {requestId: request.id, stage: request.stage, ...planning,
                ...(routing ? {preferredStart: result.preferredStart} : {}),
                utcOffset: result.utcOffset, ...(result.capabilities ? {capabilities: result.capabilities} : {}),
                routes: result.routes.map(({selectionKey, start, end, segments}) => ({selectionKey, start, end,
                    ...(result.capabilities ? {postNames: [...new Set((segments || []).map(segment =>
                        result.capabilities.posts.find(post => post.id === segment.workplaceId)?.name).filter(Boolean))]} : {})}))};
        },

        async selectStoTime(request, preview, selectionKey, comment = "") {
            if (!preview || preview.requestId !== request?.id || preview.stage !== request.stage
                || preview.revision !== request.revision || stoTimeRebookMode(request) !== "select"
                || !VALID_KEY.test(selectionKey || "") || !preview.routes?.some(route => route.selectionKey === selectionKey)) {
                throw new Error("Выбранное время устарело. Обновите доступность СТО.");
            }
            const planning = planningInput(request, preview.from, preview.to, preview.limit, preview.operations, preview.routing === true);
            const result = await http.request(path(request.id, "sto-reservation"), {
                method: "POST", body: {...planning, selectionKey,
                    ...(preview.routing ? {confirmDeclinedStation: preview.confirmDeclinedStation === true}
                        : request.stage === 1 ? {} : {decision: "rescheduled", comment})},
            });
            // HTTP 202 is a queued intent, not a finished decision. If the
            // response is absent or invalid, refresh the request before any retry.
            if (result?.state !== "pending" || result.revision !== request.revision + 1
                || typeof result.commandId !== "string" || !result.commandId) {
                throw new Error("Статус переноса не подтверждён. Обновите заявку перед повторной попыткой.");
            }
            return {state: "pending", revision: result.revision, commandId: result.commandId};
        },
    };
}


