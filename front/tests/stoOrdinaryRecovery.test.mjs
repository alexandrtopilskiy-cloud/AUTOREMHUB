import test from "node:test";
import assert from "node:assert/strict";
import {createRequestStore} from "../src/stores/requestStore.js";

const held={id:"r1",revision:5,stage:1,stationId:"old",description:"initial",slot:"2030-01-02T09:00",
    stoStageOneTiming:{mode:"select",state:"held"},stoReservationTransition:null};
const customer={...held,stage:3,stoStageOneTiming:null,stoTimeRebookMode:"select"};
const pending=(row,action,kind="stage_transition")=>({...row,revision:6,
    stoReservationTransition:{kind,action,status:"pending",revision:6}});
function fixture(row) {
    let remote=structuredClone(row), write=async()=>{throw new Error("offline");}, readError=null;
    const calls=[];
    const send=(method)=>(...args)=>{calls.push([method,...args]);return write(...args);};
    const store=createRequestStore({
        transition:send("transition"),customerSlotDecision:send("customerSlotDecision"),updateRequest:send("patch"),
        getRequest:async()=>{calls.push(["GET"]); if(readError)throw readError;return structuredClone(remote);},
    });
    store.reloadRegistrySilently=()=>{};
    store.accept(row);
    return {store,calls,remote:value=>{remote=value;},write:fn=>{write=fn;},readError:e=>{readError=e;}};
}

test("lost return response and failed GET: explicit fresh read required, no automatic repeat",async()=>{
    const f=fixture(held);
    f.readError(new Error("offline"));
    await assert.rejects(f.store.act("r1","transition","return"),/не подтверждён/);
    assert.equal(f.store.stoTimeSubmissions.r1.status,"unknown");
    assert.equal(f.store.get("r1").stage,1);
    await assert.rejects(f.store.act("r1","transition","return"),/сверка/);
    await assert.rejects(f.store.save("r1"),/сверка/);
    f.readError(null);
    f.remote({...held,revision:4});
    await assert.rejects(f.store.refreshStoTime("r1"),/устаревший/);
    assert.equal(f.store.stoTimeFenced("r1"),true);
    f.remote(held);
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.stoTimeFenced("r1"),false);
    assert.deepEqual(f.calls.map(c=>c[0]),["transition","GET","GET","GET"]);
});

test("500 on final confirmation: canonical pending/review and completion obtained without another POST",async()=>{
    const f=fixture(customer);
    f.write(async()=>{throw Object.assign(new Error("502"),{status:502});});
    f.remote(pending(customer,"confirm"));
    await assert.rejects(f.store.act("r1","customerSlotDecision","accepted"),/не подтверждён/);
    assert.equal(f.store.stoTimeSubmissions.r1,undefined);
    assert.equal(f.store.get("r1").stage,3);
    assert.equal(f.store.stoTimeFenced("r1"),true);
    f.remote({...pending(customer,"confirm"),stoReservationTransition:{...pending(customer,"confirm").stoReservationTransition,status:"needs_review"}});
    await f.store.refreshStoTime("r1");
    await assert.rejects(f.store.act("r1","customerSlotDecision","accepted"),/сверка/);
    f.remote({...customer,revision:7,stage:4,stoReservationTransition:null});
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.get("r1").stage,4);
    assert.equal(f.store.stoTimeFenced("r1"),false);
    assert.deepEqual(f.calls.map(c=>c[0]),["customerSlotDecision","GET","GET","GET"]);
});

test("lost reassignment response restores old assignment and never replays station patch",async()=>{
    const f=fixture(held);
    f.readError(new Error("offline"));
    f.store.get("r1").stationId="new";f.store.touch("r1");
    await assert.rejects(f.store.save("r1"),/Ответ смены СТО/);
    assert.equal(f.store.get("r1").stationId,"old");
    assert.equal(f.store.pending.r1,false);
    assert.equal(f.store.stoTimeSubmissions.r1.kind,"station_reassignment");
    await assert.rejects(f.store.save("r1"),/сверка/);
    f.readError(null);
    f.remote(pending(held,"release","station_reassignment"));
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.stoTimeFenced("r1"),true);
    assert.equal(f.store.get("r1").stationId,"old");
    f.remote({...held,revision:7,stationId:"new",slot:"",stoReservationTransition:null,
        stoStageOneTiming:{mode:"select",state:"released"}});
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.get("r1").stationId,"new");
    assert.equal(f.store.stoTimeFenced("r1"),false);
    assert.deepEqual(f.calls,[["patch","r1",5,{stationId:"new"}],["GET"],["GET"],["GET"]]);
});

test("uncertain station change with unchanged source requires explicit refresh and new user selection",async()=>{
    const f=fixture(held);
    f.store.get("r1").stationId="new";f.store.touch("r1");
    await assert.rejects(f.store.save("r1"),/выберите СТО заново/);
    assert.equal(f.store.get("r1").stationId,"old");
    assert.equal(f.store.stoTimeFenced("r1"),true);
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.stoTimeFenced("r1"),false);
    assert.deepEqual(f.store.changed("r1"),{});
    await f.store.save("r1");
    assert.equal(f.calls.filter(c=>c[0]==="patch").length,1);
});

test("definitive rejection preserves unsaved reassignment, conflict mine cannot bypass release workflow",async()=>{
    const f=fixture(held);
    f.write(async()=>{throw Object.assign(new Error("conflict"),{status:409});});
    f.store.get("r1").stationId="new";f.store.touch("r1");
    await assert.rejects(f.store.save("r1"),/conflict/);
    assert.equal(f.store.stoTimeFenced("r1"),false);
    assert.deepEqual(f.store.changed("r1"),{stationId:"new"});
    assert.deepEqual(f.store.conflict,{id:"r1"});
    await assert.rejects(f.store.resolveConflict("mine"),/Примите данные сервера/);
    assert.equal(f.calls.filter(c=>c[0]==="patch").length,1);
    await f.store.resolveConflict("server");
    assert.equal(f.store.get("r1").stationId,"old");
    assert.equal(f.store.conflict,null);
});

test("invalid mutation receipt is ambiguous; even unchanged immediate GET does not unblock",async()=>{
    const f=fixture(customer);
    f.write(async()=>({...customer,id:"different"}));
    await assert.rejects(f.store.act("r1","customerSlotDecision","accepted"),/не подтверждён/);
    assert.equal(f.store.stoTimeFenced("r1"),true);
    assert.equal(f.store.get("different"),undefined);
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.stoTimeFenced("r1"),false);
});

test("explicit legacy behavior is unchanged on transport failure",async()=>{
    const f=fixture({...held,stoStageOneTiming:{mode:"legacy",state:"none"}});
    await assert.rejects(f.store.act("r1","transition","return"),/offline/);
    assert.equal(f.store.stoTimeFenced("r1"),false);
    assert.deepEqual(f.calls.map(c=>c[0]),["transition"]);
});

test("late form edits survive read-only reconciliation without sending a second patch",async()=>{
    const f=fixture(held);
    f.store.get("r1").stationId="new";f.store.touch("r1");
    f.write(async()=>{f.store.get("r1").description="late edit";f.store.touch("r1");throw new Error("lost");});
    f.remote(pending(held,"release","station_reassignment"));
    await assert.rejects(f.store.save("r1"),/не подтверждён/);
    assert.equal(f.store.get("r1").description,"late edit");
    assert.equal(f.store.get("r1").stationId,"old");
    assert.equal(f.store.pending.r1,true);
    f.remote({...held,revision:7,stationId:"new",stoReservationTransition:null,
        stoStageOneTiming:{mode:"select",state:"released"}});
    await f.store.refreshStoTime("r1");
    assert.equal(f.store.get("r1").stationId,"new");
    assert.deepEqual(f.store.changed("r1"),{description:"late edit"});
    assert.equal(f.calls.filter(c=>c[0]==="patch").length,1);
});

test("definitive confirmation rejection is not treated as unknown; legacy conflict handling is retained",async()=>{
    const f=fixture(customer);
    f.write(async()=>{throw Object.assign(new Error("conflict"),{status:409});});
    await assert.rejects(f.store.act("r1","customerSlotDecision","accepted"),/conflict/);
    assert.equal(f.store.stoTimeFenced("r1"),false);
    assert.deepEqual(f.store.conflict,{id:"r1"});
    assert.deepEqual(f.calls.map(c=>c[0]),["customerSlotDecision"]);
});

test("in-flight confirmation never overwrites a newer canonical request with older pending receipt",async()=>{
    const f=fixture(customer);
    f.write(async()=>{
        f.store.accept({...customer,revision:7,stage:4,stoReservationTransition:null});
        return pending(customer,"confirm");
    });
    const result=await f.store.act("r1","customerSlotDecision","accepted");
    assert.equal(result.stage,4);
    assert.equal(f.store.get("r1").revision,7);
    assert.equal(f.store.stoTimeFenced("r1"),false);
});

test("lost customer confirmation response with canonical acceptance finishes UI action without retry", async () => {
    const f = fixture(customer);
    f.remote({...pending(customer, "confirm"), customerConfirmationAccepted: true});
    const result = await f.store.act("r1", "customerSlotDecision", "accepted");
    assert.equal(result.customerConfirmationAccepted, true);
    assert.equal(result.stage, 3);
    assert.equal(f.store.stoTimeFenced("r1"), true);
    assert.equal(f.store.saveError, "");
    await assert.rejects(f.store.act("r1", "customerSlotDecision", "accepted"), /сверка/);
    assert.deepEqual(f.calls.map(c=>c[0]), ["customerSlotDecision", "GET"]);
});

 test("production prerequisite rejection keeps stage and does not show revision conflict", async () => {
    const row={...held,stage:5,stoStageOneTiming:null,stoProduction:{stage:5,status:"delivered"}};
    const f=fixture(row);
    f.write(async()=>{throw Object.assign(new Error("Назначьте менеджера"),{status:409,details:{error:{code:"STO_PRODUCTION_NOT_READY"}}});});
    await assert.rejects(f.store.act("r1","transition","next"),/Назначьте менеджера/);
    assert.equal(f.store.get("r1").stage,5);
    assert.equal(f.store.conflict,null);
    assert.deepEqual(f.calls.map(c=>c[0]),["transition"]);
});
