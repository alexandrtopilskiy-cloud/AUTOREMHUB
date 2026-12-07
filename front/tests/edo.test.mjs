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
    } finally {
        await server.close();
    }
});
