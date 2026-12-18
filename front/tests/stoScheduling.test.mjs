import test from "node:test";
import assert from "node:assert/strict";
import {createStoSchedulingApi, stoTimeRebookMode} from "../src/api/stoScheduling.js";

const key = "a".repeat(64);
const request = {id: "request/1", stage: 2, revision: 5, stoTimeRebookMode: "select"};
const from = "2030-01-02T09:00:00.000Z";
const to = "2030-01-03T09:00:00.000Z";
const route = {selectionKey: key, start: from, end: "2030-01-02T09:45:00.000Z", segments: []};

function fixture(response = {}) {
    const calls = [];
    const api = createStoSchedulingApi({request: async (path, options) => {
        calls.push({path, ...options});
        if (path.endsWith("sto-availability")) return {state: "connected", revision: 5,
            advisory: true, utcOffset: 180, routes: [route], connectionId: "not-for-mutation", ...response};
        return {state: "pending", revision: 6, commandId: "command-1", ...response};
    }});
    return {api, calls};
}

test("preview and exact rebook keep the same horizon and local revision; receipt is pending", async () => {
    const {api, calls} = fixture();
    const preview = await api.previewStoTime(request, {from, to});
    assert.deepEqual(calls[0], {path: "/requests/request%2F1/sto-availability", method: "POST",
        body: {revision: 5, from, to, limit: 10}});
    assert.deepEqual(preview.routes, [{selectionKey: key, start: route.start, end: route.end}]);
    assert.equal(preview.connectionId, undefined);
    const receipt = await api.selectStoTime(request, preview, key, "другое время");
    assert.deepEqual(calls[1].body, {revision: 5, from, to, limit: 10, selectionKey: key,
        decision: "rescheduled", comment: "другое время"});
    assert.equal(calls[1].path, "/requests/request%2F1/sto-reservation");
    assert.deepEqual(receipt, {state: "pending", revision: 6, commandId: "command-1"});
    assert.equal(request.stage, 2);
    assert.equal(request.revision, 5);
});

test("customer stage 3 uses the same exact selection contract", async () => {
    const {api, calls} = fixture();
    const customer = {...request, stage: 3};
    const preview = await api.previewStoTime(customer, {from, to, limit: 3});
    await api.selectStoTime(customer, preview, key);
    assert.equal(calls[1].body.decision, "rescheduled");
    assert.equal(calls[1].body.limit, 3);
});

test("stale revision, different request or stage, forged key cannot submit", async () => {
    const {api, calls} = fixture();
    const preview = await api.previewStoTime(request, {from, to});
    for (const changed of [{...request, revision: 6}, {...request, id: "another"}, {...request, stage: 3}]) {
        await assert.rejects(api.selectStoTime(changed, preview, key), /устарело/);
    }
    await assert.rejects(api.selectStoTime(request, preview, "b".repeat(64)), /устарело/);
    assert.equal(calls.length, 1);
});

test("explicit legacy remains legacy; missing, unknown, and pending or review are blocked", async () => {
    const {api, calls} = fixture();
    assert.equal(stoTimeRebookMode({stoTimeRebookMode: "legacy"}), "legacy");
    for (const row of [{}, {stoTimeRebookMode: "unknown"}, {...request, stoReservationTransition: {status: "pending"}},
        {...request, stoReservationTransition: {status: "needs_review"}}]) {
        assert.equal(stoTimeRebookMode(row), "blocked");
        await assert.rejects(api.previewStoTime(row, {from, to}), /недоступен/);
    }
    assert.equal(calls.length, 0);
});

test("unconnected or malformed server preview is not an implicit fallback to manual time", async () => {
    for (const response of [{state: "unconnected"}, {revision: 6}, {routes: [{...route, selectionKey: "bad"}]}]) {
        const {api, calls} = fixture(response);
        await assert.rejects(api.previewStoTime(request, {from, to}), /изменилась/);
        assert.equal(calls.length, 1);
    }
});

test("transport failure is propagated without automatically resending or using legacy", async () => {
    let count = 0;
    const api = createStoSchedulingApi({request: async () => {
        count++;
        if (count === 1) return {state: "connected", revision: 5, advisory: true, utcOffset: 180, routes: [route]};
        throw new Error("connection lost");
    }});
    const preview = await api.previewStoTime(request, {from, to});
    await assert.rejects(api.selectStoTime(request, preview, key), /connection lost/);
    assert.equal(count, 2);
});

test("invalid horizon is rejected before transport", async () => {
    const {api, calls} = fixture();
    await assert.rejects(api.previewStoTime(request, {from, to: from}), /период/);
    await assert.rejects(api.previewStoTime(request, {from, to: "2030-03-03T09:00:00.000Z"}), /период/);
    assert.equal(calls.length, 0);
});
