import test from "node:test";
import assert from "node:assert/strict";
import {createRequestStore} from "../src/stores/requestStore.js";
import {stoReservationStatus, stoReservationPendingMessage} from "../src/api/stoScheduling.js";

const source = {id:"r1", revision:5, stage:1, stationId:"old", slot:"2030-01-02T09:00",
    description:"before", stoStageOneTiming:{mode:"select",state:"held"}, stoReservationTransition:null};
const intent = (action, kind, status="pending") => ({action,kind,status,revision:6});
function fixture(row, queued, completed) {
    let remote=queued;
    const calls=[];
    const store=createRequestStore({
        transition:async (...args)=>{calls.push(["transition",...args]);return structuredClone(queued);},
        customerSlotDecision:async (...args)=>{calls.push(["customerSlotDecision",...args]);return structuredClone(queued);},
        updateRequest:async (...args)=>{calls.push(["patch",...args]);return structuredClone(queued);},
        getRequest:async ()=>{calls.push(["get"]);return structuredClone(remote);},
    });
    store.reloadRegistrySilently=()=>{};
    store.accept(row);
    return {store,calls,finish:()=>{remote=completed;},remote:(r)=>{remote=r;}};
}

for (const [stage,action,method,next] of [[1,"release","transition",0],[3,"confirm","customerSlotDecision",4]]) {
    test(`stage ${stage} ordinary ${action}: queued is not complete; refresh only, no duplicate mutation`,async()=>{
        const row={...source,stage};
        const queued={...row,revision:6,stoReservationTransition:intent(action,"stage_transition")};
        const f=fixture(row,queued,{...row,revision:7,stage:next,stoReservationTransition:null,stoStageOneTiming:null});
        const receipt=await f.store.act("r1",method,stage===1?"return":"accepted",{comment:""});
        assert.equal(receipt.stage,stage);
        assert.equal(f.store.stoTimeFenced("r1"),true);
        assert.match(stoReservationPendingMessage(receipt),/Ожидается/);
        await assert.rejects(f.store.act("r1",method),/сверка/);
        await assert.rejects(f.store.save("r1"),/сверка/);
        for (const status of ["needs_review","delivered"]) {
            f.remote({...queued,stoReservationTransition:intent(action,"stage_transition",status)});
            await f.store.refreshStoTime("r1");
            assert.equal(f.store.stoTimeFenced("r1"),true);
            assert.equal(stoReservationStatus(f.store.get("r1")),status);
        }
        f.finish();
        await f.store.refreshStoTime("r1");
        assert.equal(f.store.get("r1").stage,next);
        assert.equal(f.store.stoTimeFenced("r1"),false);
        assert.equal(f.calls.filter(c=>c[0]!=="get").length,1);
    });
}

test("held station change is an isolated patch; old assignment remains until verified release",async()=>{
    const queued={...source,revision:6,stoReservationTransition:intent("release","station_reassignment"),
        stoStageOneTiming:{mode:"blocked",state:"pending"}};
    const done={...source,revision:7,stationId:"new",slot:"",stoReservationTransition:null,
        stoStageOneTiming:{mode:"select",state:"released"}};
    const f=fixture(source,queued,done);
    const local=f.store.get("r1");
    local.stationId="new"; local.description="other"; f.store.touch("r1");
    await assert.rejects(f.store.save("r1"),/отдельно/);
    assert.equal(f.calls.length,0);
    assert.equal(f.store.pending.r1,true);
    local.description="before";
    await f.store.save("r1");
    assert.deepEqual(f.calls,[["patch","r1",5,{stationId:"new"}]]);
    assert.equal(f.store.get("r1").stationId,"old");
    assert.equal(f.store.pending.r1,false);
    assert.equal(f.store.stoTimeFenced("r1"),true);
    assert.match(stoReservationPendingMessage(queued),/прежней СТО/);
    await assert.rejects(f.store.save("r1"),/сверка/);
    f.finish(); await f.store.refreshStoTime("r1");
    assert.equal(f.store.get("r1").stationId,"new");
    assert.equal(f.store.stoTimeFenced("r1"),false);
});

test("unconnected station and normal approval keep normal synchronous behavior",async()=>{
    const row={...source,stoStageOneTiming:{mode:"legacy",state:"none"}};
    const saved={...row,stationId:"new",description:"other",revision:6};
    const f=fixture(row,saved,saved);
    Object.assign(f.store.get("r1"),{stationId:"new",description:"other"}); f.store.touch("r1");
    await f.store.save("r1");
    assert.deepEqual(f.calls,[["patch","r1",5,{description:"other",stationId:"new"}]]);
    assert.equal(f.store.stoTimeFenced("r1"),false);
    assert.equal(stoReservationStatus(saved),"");
});
