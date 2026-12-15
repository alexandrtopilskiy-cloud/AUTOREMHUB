<script setup>
import { ref, onMounted } from "vue";
import { http } from "../../api/client.js";

const state = ref(null);
const code = ref("");
const busy = ref(false);
const error = ref("");
const checkResult = ref(null);
const labels = { unconnected: "Не подключено", pending: "Ожидает подтверждения", cancelling: "Ожидает отмены", active: "Подключено", revoked: "Отключено" };
const syncLabels = { unknown: "Нет записи о локальной доставке отзыва", delivered: "Отзыв подтверждён вторым сервером", failed: "Ошибка доставки отзыва. Обратитесь к администратору.", pending: "Ожидает доставки отзыва" };
const path = "/settings/sto-integration";
async function check() {
    busy.value = true; checkResult.value = null; error.value = "";
    try { checkResult.value = await http.request(path + "/check", { method: "POST" }); }
    catch { error.value = "Не удалось выполнить проверку связи."; }
    finally { busy.value = false; }
}
async function refresh() {
    checkResult.value = null;
    busy.value = true;
    error.value = "";
    try { state.value = await http.request(path); }
    catch { state.value = null; error.value = "Не удалось получить статус. Проверьте права и соединение."; }
    finally { busy.value = false; }
}
async function connect() {
    if (!/^[A-Za-z0-9_-]{43}$/.test(code.value.trim())) {
        error.value = "Введите действительный код из STO.ARH.";
        return;
    }
    busy.value = true;
    error.value = "";
    try {
        state.value = await http.request(path + "/connect", { method: "POST", body: { code: code.value.trim() }, timeoutMs: 65000 });
        code.value = "";
    } catch {
        try { state.value = await http.request(path); } catch { state.value = null; }
        error.value = "Подключение не подтверждено. Проверьте код и повторите с тем же кодом.";
    } finally { busy.value = false; }
}
async function cancel() {
    if (!window.confirm("Отменить незавершённую попытку подключения?")) return;
    busy.value = true; error.value = "";
    try {
        state.value = await http.request(path + "/cancel", { method: "POST", timeoutMs: 25000 });
        if (state.value.state === "unconnected") code.value = "";
        else error.value = "Подключение уже зарегистрировано. Повторите с первоначальным кодом.";
    } catch {
        try { state.value = await http.request(path); } catch { state.value = null; }
        error.value = "Отмена не подтверждена. Обновите статус и повторите попытку.";
    } finally { busy.value = false; }
}
async function revoke() {
    checkResult.value = null;
    if (!window.confirm("Отключить интеграцию? Повторное подключение пока недоступно.")) return;
    busy.value = true;
    error.value = "";
    try { state.value = await http.request(path + "/revoke", { method: "POST" }); code.value = ""; }
    catch { error.value = "Не удалось подтвердить отключение. Обновите статус."; }
    finally { busy.value = false; }
}
onMounted(refresh);
</script>

<template>
    <section class="sto-integration">
        <h2>Интеграция STO.ARH</h2>
        <p>Подключение производственной системы текущей организации.</p>
        <p v-if="state">Статус: {{ labels[state.state] || "Неизвестно" }}</p>
        <form v-if="state && ['unconnected', 'pending'].includes(state.state)" @submit.prevent="connect">
            <p v-if="state.state === 'pending'">Подключение не завершено. Повторите попытку с первоначальным кодом. Если код ошибочный, попробуйте отменить попытку перед созданием нового кода.</p>
            <label for="sto-pairing-code">Одноразовый код из STO.ARH</label>
            <input id="sto-pairing-code" v-model="code" type="password" autocomplete="off" maxlength="43" required :disabled="busy" />
            <button type="submit" :disabled="busy">Подключить STO.ARH</button>
        </form>
        <button v-if="state && ['pending', 'cancelling'].includes(state.state)" type="button" :disabled="busy" @click="cancel">Отменить попытку подключения</button>
        <button type="button" :disabled="busy" @click="refresh">Обновить статус</button>
        <button v-if="state && ['active', 'pending'].includes(state.state)" type="button" :disabled="busy" @click="revoke">Отключить интеграцию</button>
        <p v-if="state?.state === 'revoked'">Доступ отключён локально. Повторное подключение пока недоступно.</p>
        <button v-if="state?.state === 'active'" type="button" :disabled="busy" @click="check">Проверить связь</button>
        <p v-if="checkResult" role="status">{{ checkResult.reachable ? "Связь подтверждена" : "Связь не подтверждена" }} · {{ new Date(checkResult.checkedAt).toLocaleString("ru-RU") }}</p>
        <p v-if="state?.revocationSync">{{ syncLabels[state.revocationSync] }}</p>
        <p v-if="error" role="alert">{{ error }}</p>
    </section>
</template>

<style scoped>
.sto-integration { padding: 20px; max-width: 720px; }
.sto-integration form { display: flex; flex-direction: column; gap: 8px; margin: 16px 0; }
.sto-integration input { padding: 8px; max-width: 440px; }
.sto-integration button { margin: 4px; padding: 8px 12px; }
</style>
