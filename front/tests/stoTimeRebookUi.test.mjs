import test from "node:test";
import assert from "node:assert/strict";
import {stoReservationCompletionMessage} from "../src/api/stoScheduling.js";
import {createRequestStore} from "../src/stores/requestStore.js";
import {utcDateRange, formatStoTime, offsetLabel} from "../src/features/requests/stoTimeView.js";

const source = {id: "r1", revision: 5, stage: 2, slot: "2030-01-02T09:00", stoTimeRebookMode: "select", stoReservationTransition: null};
const preview = {requestId: "r1", revision: 5, stage: 2};
const key = "a".repeat(64);
const pending = {...source, revision: 6, stoTimeRebookMode: "blocked", stoReservationTransition: {kind: "time_rebook", status: "pending"}};
const verified = {...source, revision: 7, stage: 3, slot: "2030-01-02T09:15", stoTimeRebookMode: null};
function fixture() {
    let remote = {...source};
    let post = async () => ({state: "pending", revision: 6, commandId: "cmd"});
    let failGet = false;
    let posts = 0, gets = 0;
    const store = createRequestStore({
        selectStoTime: async (...args) => {posts++; return await post(...args);},
        getRequest: async () => {gets++; if (failGet) throw new Error("offline"); return structuredClone(remote);},
        getRequests: async () => [structuredClone(remote)],
        listRequests: async () => ({requests: [], meta: {lastPage: 1}, counts: {}}),
        listNotifications: async () => [],
        chatSummary: async () => ({chats: [], unreadTotal: 0}),
        listCatalogs: async () => [],
        references: async () => ({}),
    });
    store.reloadRegistrySilently = () => {};
    store.accept({...source});
    return {store, setRemote: (data) => {remote = data;},
        setPost: (f) => {post = f;}, setGetFailure: (value) => {failGet = value;},
        counts: () => ({posts, gets})};
}

test("202 plus delayed GET keeps old request and fences duplicate submission", async () => {
    const f = fixture();
    const receipt = await f.store.submitStoTime("r1", preview, key, "комментарий");
    assert.equal(receipt.state, "pending");
    assert.equal(f.store.get("r1").slot, source.slot);
    assert.equal(f.store.get("r1").revision, 5);
    assert.equal(f.store.stoTimeSubmissions.r1.status, "pending");
    await assert.rejects(f.store.submitStoTime("r1", preview, key, ""), /дождитесь/);
    await assert.rejects(f.store.act("r1", "stationDecision", "confirmed"), /сверка/);
    await assert.rejects(f.store.save("r1"), /сверка/);
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.stoTimeFenced("r1"), true);
    assert.deepEqual(f.counts(), {posts: 1, gets: 2});
    f.setRemote(pending);
    await f.store.refreshLive(["r1"]);
    assert.equal(f.store.stoTimeSubmissions.r1, undefined);
    assert.equal(f.store.stoTimeFenced("r1"), true);
    f.setRemote(verified);
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.get("r1").stage, 3);
    assert.equal(f.store.stoTimeFenced("r1"), false);
});

test("unknown POST and failed GET do not resend; explicit read-only refresh unlocks unchanged source", async () => {
    const f = fixture();
    f.setPost(async () => {throw new Error("lost");});
    f.setGetFailure(true);
    await assert.rejects(f.store.submitStoTime("r1", preview, key, ""), /не подтверждён/);
    assert.equal(f.store.stoTimeSubmissions.r1.status, "unknown");
    assert.deepEqual(f.counts(), {posts: 1, gets: 1});
    await assert.rejects(f.store.submitStoTime("r1", preview, key, ""), /дождитесь/);
    f.setGetFailure(false);
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.stoTimeFenced("r1"), false);
    assert.deepEqual(f.counts(), {posts: 1, gets: 2});
});

test("unknown POST with a committed pending or review marker stays fenced", async () => {
    const f = fixture();
    f.setPost(async () => {throw new Error("lost");});
    f.setRemote({...pending, stoReservationTransition: {kind: "time_rebook", status: "needs_review"}});
    await assert.rejects(f.store.submitStoTime("r1", preview, key, ""), /lost/);
    assert.equal(f.store.stoTimeSubmissions.r1, undefined);
    assert.equal(f.store.get("r1").stoReservationTransition.status, "needs_review");
    assert.equal(f.store.stoTimeFenced("r1"), true);
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.stoTimeFenced("r1"), true);
    assert.equal(f.counts().posts, 1);
});

test("stale preview or unsaved request never invokes the selection API", async () => {
    const f = fixture();
    await assert.rejects(f.store.submitStoTime("r1", {...preview, revision: 4}, key, ""), /устарело/);
    f.store.touch("r1");
    await assert.rejects(f.store.submitStoTime("r1", preview, key, ""), /Сохраните/);
    assert.deepEqual(f.counts(), {posts: 0, gets: 0});
});

test("UTC range is inclusive of the last calendar day and peer time does not depend on browser zone", () => {
    assert.deepEqual(utcDateRange("2030-01-02", "2030-01-02"), {from:"2030-01-02T00:00:00.000Z", to:"2030-01-03T00:00:00.000Z"});
    assert.throws(() => utcDateRange("2030-02-30", "2030-03-01"), /период/);
    assert.throws(() => utcDateRange("2030-01-01", "2030-02-01"), /период/);
    assert.equal(offsetLabel(330), "UTC+05:30");
    assert.match(formatStoTime("2030-01-02T21:15:00Z", 180), /03\.01\.2030.*00:15/);
});

test("reservation completion requires the authoritative target stage and newer revision", () => {
    const before = {id:"r1", stage:2, revision:6, status:"pending",
        intent:{kind:"time_rebook", action:"rebook", status:"pending", revision:6, targetStage:3}};
    const after = {id:"r1", stage:3, revision:7, status:"", statusLabel:"Согласование заказчиком"};
    assert.equal(stoReservationCompletionMessage(before, after), "Время визита перенесено. Этап: Согласование заказчиком.");
    for (const current of [
        {...after, revision:6}, {...after, stage:2}, {...after, stage:1},
        {...after, status:"pending"}, {...after, status:"needs_review"}, {...after, id:"r2"},
    ]) assert.equal(stoReservationCompletionMessage(before, current), "");
    assert.equal(stoReservationCompletionMessage({...before, intent:null}, after), "");
    assert.match(stoReservationCompletionMessage({...before, stage:1, intent:{...before.intent,kind:"manager_advance",targetStage:2}},
        {...after,stage:2}), /Время зарезервировано/);
    assert.match(stoReservationCompletionMessage({...before, intent:{...before.intent,kind:"expiry",action:"release",targetStage:11}},
        {...after,stage:11,statusLabel:"Не выполнена"}), /Срок согласования истёк/);
});
