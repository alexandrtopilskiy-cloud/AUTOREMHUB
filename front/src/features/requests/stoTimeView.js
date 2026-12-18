const DAY = 86400000;

function midnight(day) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(day || "")) return NaN;
    const value = Date.parse(day + "T00:00:00.000Z");
    return Number.isFinite(value) && new Date(value).toISOString().slice(0, 10) === day ? value : NaN;
}

export function utcDateRange(fromDay, toDay) {
    const start = midnight(fromDay);
    const end = midnight(toDay) + DAY;
    if (!Number.isFinite(start) || !Number.isFinite(end) || end <= start || end - start > 31 * DAY) {
        throw new Error("Выберите период не более 31 дня.");
    }
    return {from: new Date(start).toISOString(), to: new Date(end).toISOString()};
}

export function offsetLabel(offset) {
    const minutes = Math.abs(offset);
    return `UTC${offset < 0 ? "-" : "+"}${String(Math.floor(minutes / 60)).padStart(2, "0")}:${String(minutes % 60).padStart(2, "0")}`;
}

export function formatStoTime(iso, offset) {
    return new Intl.DateTimeFormat("ru-RU", {
        timeZone: "UTC", day: "2-digit", month: "2-digit", year: "numeric",
        hour: "2-digit", minute: "2-digit", hourCycle: "h23",
    }).format(new Date(Date.parse(iso) + offset * 60000));
}
