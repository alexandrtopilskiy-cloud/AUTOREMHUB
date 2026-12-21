import test from "node:test";
import assert from "node:assert/strict";
import {createStoSchedulingApi, stoTimeRebookMode, routingSearch, exactRoutingOption} from "../src/api/stoScheduling.js";
import {createRequestStore} from "../src/stores/requestStore.js";

const key = "a".repeat(64), from = "2030-01-02T09:00:00Z", to = "2030-01-03T09:00:00Z";
const request = {id: "r1", stage: 1, revision: 5, slot: "2030-01-02T08:30",
    works: [{id:"line1", qty: 2, normHours: 8}, {id:"line2", qty: 1}],
    stoStageOneTiming:{mode:"select", state:"none"}, stoReservationTransition:null};
const operations = [{operationId:"line1", durationMinutes:31, dependsOn:[], workTypeId:"forged"},
    {operationId:"line2", durationMinutes:45, dependsOn:["line1"]}];
function apiFixture() {
    const calls = [];
    const api = createStoSchedulingApi({request: async (path, opts) => {
        calls.push({path, ...opts});
        if (path.endsWith("sto-availability")) return {state:"connected", revision:5, advisory:true, utcOffset:180,
            routes:[{selectionKey:key,start:from,end:"2030-01-02T11:00:00Z"}]};
        return {state:"pending",revision:6,commandId:"cmd"};
    }});
    return {api,calls};
}

test("stage-1 first hold uses explicit whole-line minutes and exact preview plan, without decision or peer metadata", async () => {
    const {api,calls}=apiFixture();
    const p=await api.previewStoTime(request,{from,to,operations});
    operations[0].durationMinutes=32;
    try {
        await api.selectStoTime(request,p,key);
        const clean=[{operationId:"line1",durationMinutes:31,dependsOn:[]},{operationId:"line2",durationMinutes:45,dependsOn:["line1"]}];
        assert.deepEqual(calls[0].body,{revision:5,from,to,limit:10,operations:clean});
        assert.deepEqual(calls[1].body,{revision:5,from,to,limit:10,operations:clean,selectionKey:key});
    } finally {operations[0].durationMinutes=31;}
});

test("stage-1 uses saved operation plan for an existing hold and does not send new operations",async()=>{
    const {api,calls}=apiFixture();
    const held={...request,stoStageOneTiming:{mode:"select",state:"held"}};
    const p=await api.previewStoTime(held,{from,to,operations});
    await api.selectStoTime(held,p,key);
    assert.deepEqual(calls[0].body,{revision:5,from,to,limit:10});
    assert.deepEqual(calls[1].body,{revision:5,from,to,limit:10,selectionKey:key});
});

test("stage-1 plan cannot infer minutes from norms or omit or duplicate lines",async()=>{
    const {api,calls}=apiFixture();
    for(const plan of [undefined,[],[{operationId:"line1",durationMinutes:30,dependsOn:[]}],
        [{operationId:"line1",durationMinutes:0,dependsOn:[]},operations[1]],
        [operations[0],operations[0]],
        [operations[0],{...operations[1],dependsOn:["unknown"]}]]){
        await assert.rejects(api.previewStoTime(request,{from,to,operations:plan}), /длительност/i);
    }
    assert.equal(calls.length,0);
});

test("stage-1 modes: explicit legacy, no implicit fallback, pending, review, reassignment block",()=>{
    assert.equal(stoTimeRebookMode({...request,stoStageOneTiming:{mode:"legacy",state:"none"}}),"legacy");
    for(const r of [{...request,stoStageOneTiming:null},{...request,stoStageOneTiming:{mode:"select"}},
        {...request,stoStageOneTiming:{mode:"select",state:"pending"}},
        {...request,stoStageOneTiming:{mode:"select",state:"needs_review"}},
        {...request,stoReservationTransition:{kind:"station_reassignment",status:"pending"}}]){
        assert.equal(stoTimeRebookMode(r),"blocked");
    }
});

test("stage-1 202 and canonical pending fence, then verified held at same revision releases local lock",async()=>{
    let remote={...request,revision:6,slot:"2030-01-02T09:00",stoStageOneTiming:{mode:"blocked",state:"pending"}};
    let sent=0;
    const store=createRequestStore({
        selectStoTime:async()=>{sent++;return{state:"pending",revision:6,commandId:"cmd"};},
        getRequest:async()=>structuredClone(remote),
    });
    store.reloadRegistrySilently=()=>{};
    store.accept(request);
    await store.submitStoTime("r1",{requestId:"r1",revision:5,stage:1},key,"");
    assert.equal(store.get("r1").stage,1);
    assert.equal(store.get("r1").slot,remote.slot);
    assert.equal(store.stoTimeFenced("r1"),true);
    await assert.rejects(store.act("r1","transition","next"),/сверка/);
    remote={...remote,stoStageOneTiming:{mode:"select",state:"held"}};
    await store.refreshStoTime("r1");
    assert.equal(store.stoTimeFenced("r1"),false);
    assert.equal(store.get("r1").stoStageOneTiming.state,"held");
    assert.equal(sent,1);
});

test("configured stage-one plan sends only elapsed minutes and leaves dependencies to server", async () => {
    const {api,calls}=apiFixture();
    const configured={...request,stoStageOneTiming:{mode:"select",state:"none",planningMode:"configured"}};
    const p=await api.previewStoTime(configured,{from,to,operations});
    await api.selectStoTime(configured,p,key);
    const expected=[{operationId:"line1",durationMinutes:31,dependsOn:[]},{operationId:"line2",durationMinutes:45,dependsOn:[]}];
    assert.deepEqual(calls[0].body.operations,expected);
    assert.deepEqual(calls[1].body.operations,expected);
});

test("ordinary routing derives the plan on the server and only auto-selects exact desired time", async () => {
    const calls = [];
    const api = createStoSchedulingApi({request: async (path, opts) => {
        calls.push({path, ...opts});
        if (path.endsWith("sto-availability")) return {state:"connected", revision:5, advisory:true, utcOffset:180,
            preferredStart:from, routes:[{selectionKey:key,start:from,end:"2030-01-02T11:00:00Z"}]};
        return {state:"pending",revision:6,commandId:"cmd"};
    }});
    const p = await api.previewStoTime(request, routingSearch(request));
    assert.equal(exactRoutingOption(p).selectionKey,key);
    assert.equal(exactRoutingOption({...p,preferredStart:"2030-01-02T08:30:00Z"}),null);
    assert.equal(exactRoutingOption({...p,routes:[]}),null);
    p.confirmDeclinedStation = true;
    await api.selectStoTime(request,p,key);
    assert.equal(calls[0].body.routing,true);
    assert.equal(calls[1].body.routing,true);
    assert.equal(calls[1].body.confirmDeclinedStation,true);
    assert.equal(calls[0].body.operations,undefined);
    assert.equal(calls[1].body.operations,undefined);
    assert.equal(calls[1].body.decision,undefined);
});
