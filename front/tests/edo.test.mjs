import test from "node:test";
import assert from "node:assert/strict";
import { createServer } from "vite";
import { createSSRApp } from "vue";
import { renderToString } from "vue/server-renderer";

test("EDO registry follows the selected organization account", async (context) => {
    const server = await createServer({
        root: new URL("..", import.meta.url).pathname,
        server: { middlewareMode: true },
        appType: "custom",
    });
    try {
        const { default: component } = await server.ssrLoadModule("/src/components/edo/EdoDocuments.vue");
        const { marketplaceApi } = await server.ssrLoadModule("/src/api/marketplace.js");
        await context.test("prepare and execute share operation header; browser report sends only code and phase", async () => {
            const { http } = await server.ssrLoadModule("/src/api/client.js");
            const original = http.request;
            const calls = [];
            http.request = async (path, options) => { calls.push({ path, ...options }); return {}; };
            try {
                const operationId = "123e4567-e89b-42d3-a456-426614174000";
                await marketplaceApi.prepareSbisSigning("doc", "A".repeat(40), operationId);
                await marketplaceApi.executeSbisSigning("doc", [{ id: "file", signature: "SIG" }], operationId);
                await marketplaceApi.reportSbisClientError("doc", "browser_sign", "0X80090016", operationId);
                for (const call of calls) assert.equal(call.headers["X-EDO-Operation-ID"], operationId);
                assert.deepEqual(calls[2].body, { phase: "browser_sign", code: "0X80090016" });
            } finally {
                http.request = original;
            }
        });

        const state = () => ({ ...component.data(), ...component.methods });

        await context.test("disconnected account hides rows and offers SBIS credentials", async () => {
            const connection = { provider: "sbis", providerLabel: "СБИС", connected: false, organization: "ООО Тест" };
            marketplaceApi.listEdoDocuments = async () => ({ connection, documents: [{ id: "old-document" }] });
            const vm = state();
            await vm.load();
            assert.deepEqual(vm.rows, []);
            assert.equal(vm.connection.connected, false);

            const app = createSSRApp({
                ...component,
                data: () => ({ ...component.data(), connection, loading: false }),
            });
            const html = await renderToString(app);
            assert.match(html, /Ввести логин и пароль СБИС/);
            assert.doesNotMatch(html, /<table/);
        });

        await context.test("connected account displays returned documents", async () => {
            marketplaceApi.listEdoDocuments = async () => ({
                connection: { provider: "sbis", connected: true },
                documents: [{ id: "current-account-document" }],
            });
            const vm = state();
            await vm.load();
            assert.equal(vm.rows[0].id, "current-account-document");
        });

        await context.test("failed reload clears documents of the previous account", async () => {
            marketplaceApi.listEdoDocuments = async () => { throw new Error("Нет соединения"); };
            const vm = state();
            vm.rows = [{ id: "old-account-document" }];
            await vm.load();
            assert.deepEqual(vm.rows, []);
            assert.equal(vm.connection, null);
            assert.equal(vm.error, "Нет соединения");
        });

        await context.test("refresh never contacts SBIS for another provider", async () => {
            let calls = 0;
            marketplaceApi.refreshSbisChanges = async () => { calls += 1; };
            const vm = state();
            vm.load = async () => {};
            for (const connection of [null, { provider: "sbis", connected: false }, { provider: "diadoc", connected: true }]) {
                vm.connection = connection;
                await vm.refresh();
            }
            assert.equal(calls, 0);
            vm.connection = { provider: "sbis", connected: true };
            await vm.refresh();
            assert.equal(calls, 1);
        });

        const { default: modal } = await server.ssrLoadModule("/src/components/edo/EdoSignModal.vue");
        await context.test("signing passes selected certificate and skips duplicate completed actions", async () => {
            let request = null;
            const completed = { id: "doc", status: "sended" };
            marketplaceApi.prepareSbisSigning = async (...args) => {
                request = args;
                return { alreadyCompleted: true, document: completed };
            };
            const events = [];
            const vm = {
                ...modal.data(), ...modal.methods,
                document: { id: "doc" },
                selected: { thumbprint: "A".repeat(40) },
                $emit: (...event) => events.push(event),
            };
            await vm.sign();
            assert.deepEqual(request.slice(0, 2), ["doc", "A".repeat(40)]);
            assert.equal(request[2], vm.operationId);
            assert.deepEqual(events, [["signed", completed]]);
            assert.equal(vm.busy, false);
            assert.equal(vm.error, "");
        });

        await context.test("empty signing batch cannot execute sending", async () => {
            let calls = 0;
            marketplaceApi.prepareSbisSigning = async () => ({ attachments: [] });
            marketplaceApi.executeSbisSigning = async () => { calls += 1; };
            const vm = {
                ...modal.data(), ...modal.methods,
                document: { id: "doc" }, selected: { thumbprint: "A".repeat(40) }, $emit: () => {},
            };
            await vm.sign();
            assert.equal(calls, 0);
            assert.match(vm.error, /Документ не отправлен/);
        });

        await context.test("sign dialog explains separate signatures of both parties", async () => {
            const app = createSSRApp({
                ...modal, mounted() {},
                props: ["document"],
                data: () => ({ ...modal.data(), loading: false }),
            }, {
                document: { id: "doc", direction: "outgoing", signatures: {
                    sender: { confirmed: true }, receiver: { confirmed: false },
                } },
            });
            const html = await renderToString(app);
            assert.match(html, /УКЭП подтверждена/);
            assert.match(html, /отдельное подписание в своём ЛК/);
            assert.match(html, /только после подтверждения подписи отправителя/);
        });

        await context.test("API failure retains diagnostic code for display", async () => {
            marketplaceApi.prepareSbisSigning = async () => {
                const error = new Error("Ошибка СБИС");
                error.status = 422;
                error.details = { error: { diagnosticId: "request-diagnostic" } };
                throw error;
            };
            const vm = {
                ...modal.data(), ...modal.methods, document: { id: "doc" },
                selected: { thumbprint: "A".repeat(40) }, $emit: () => {},
            };
            await vm.sign();
            assert.equal(vm.diagnosticId, "request-diagnostic");
            assert.equal(vm.error, "Ошибка СБИС");
        });

        await context.test("browser error report excludes raw message and ignores stale response", async () => {
            let args;
            marketplaceApi.reportSbisClientError = async (...values) => {
                args = values; return { diagnosticId: "browser-diagnostic" };
            };
            const vm = {
                ...modal.data(), ...modal.methods, document: { id: "doc" }, operationId: "operation",
            };
            await vm.reportBrowserFailure(new Error("PRIVATE PIN=1234 0x80090016"), "browser_sign");
            assert.deepEqual(args, ["doc", "browser_sign", "0X80090016", "operation"]);
            assert.equal(vm.diagnosticId, "browser-diagnostic");
            let resolve;
            marketplaceApi.reportSbisClientError = () => new Promise((done) => { resolve = done; });
            const pending = vm.reportBrowserFailure(new Error("PRIVATE"), "browser_sign");
            vm.operationId = "another-operation";
            resolve({ diagnosticId: "stale-diagnostic" });
            await pending;
            assert.equal(vm.diagnosticId, "browser-diagnostic");
        });

        await context.test("already completed stub check updates document instead of reporting unsigned stub", async () => {
            const completed = { id: "doc", status: "sended" };
            marketplaceApi.prepareSbisSigning = async () => ({ alreadyCompleted: true, document: completed });
            const events = [];
            const vm = {
                ...modal.data(), ...modal.methods,
                document: { id: "doc" }, $emit: (...event) => events.push(event),
            };
            await vm.runCheck();
            assert.deepEqual(events, [["signed", completed]]);
            assert.equal(vm.busy, false);
        });
    } finally {
        await server.close();
    }
});
