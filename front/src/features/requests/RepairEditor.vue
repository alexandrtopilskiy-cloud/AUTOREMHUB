<script setup>
import { computed, nextTick, onMounted, ref, watch } from "vue";
import FormAlert from "../../components/FormAlert.vue";
import { marketplaceApi } from "../../api/marketplace.js";
import {
  applyVehicleSelection,
  resetReasonSubtype} from "./formState.js";
import VehiclePicker from './VehiclePicker.vue';
import WorkTypePicker from './WorkTypePicker.vue';
import PartsPanel from './PartsPanel.vue';
import ClosingPanel from './ClosingPanel.vue';
import AttachmentPanel from './AttachmentPanel.vue';
import TransitionDialog from './TransitionDialog.vue';
import StationDecisionDialog from './StationDecisionDialog.vue';
import CustomerSlotDecisionDialog from './CustomerSlotDecisionDialog.vue';
import { formatStoTime } from './stoTimeView.js';
import { stoTimeRebookMode, stoReservationStatus, stoReservationPendingMessage, stoReservationCompletionMessage, routingSearch, exactRoutingOption, isMultiDayRoute } from '../../api/stoScheduling.js';
import AcceptanceActPanel from './AcceptanceActPanel.vue';
import WorkChangePanel from './WorkChangePanel.vue';
import WorkLineDialog from './WorkLineDialog.vue';
import VehicleHistory from '../vehicles/VehicleHistory.vue';
import ConfirmedDateTimeInput from '../../components/ConfirmedDateTimeInput.vue';
import { VISIT_TIME_END, VISIT_TIME_START } from '../../data/schedule.js';
import { workflow, statusClass } from '../../data/workflow.js';
import { money, total, formatDateTime, duration , agentDiscountPercent, agentDiscountAmount,
} from '../../data/permissions.js';
import { calculatePlannedCompletion } from '../../utils/plannedCompletion.js';
import { rememberZrTab, rememberedZrTab } from './zrTabMemory.js';

/* ─── Константы ─── */

const PURPOSE_DIAGNOSTIC = 'diagnostic';
const PERFORM_DIAGNOSIS = 'diagnosis';
const KIND_STATION = 'stations';

const TRANSITION_NEXT = 'next';
const TRANSITION_RETURN = 'return';

const STATION_CONFIRM = 'confirmed';
const STATION_RESCHEDULE = 'rescheduled';
const STATION_DECLINE = 'declined';

const REVIEW_STATION_CHANGES = 'station_changes';
const REVIEW_MANAGER_CHANGES = 'manager_changes';

/* ─── Props и emits ─── */

const props = defineProps({
  request: {
    type: Object,
    required: true,
  },
  user: {
    type: Object,
    required: true,
  },
  records: {
    type: Array,
    default: () => [],
  },
  references: {
    type: Object,
    required: true,
  },
  busy: {
    type: Boolean,
    default: false,
  },
  stoTimeSubmission: { type: Object, default: null },
  dirty: {
    type: Boolean,
    default: false,
  },
  chatCreated: {
    type: Boolean,
    default: false,
  },
  chatUnread: {
    type: Number,
    default: 0,
  },
  chatBusy: {
    type: Boolean,
    default: false,
  },
  perform: {
    type: Function,
    required: true,
  },
});

const emit = defineEmits([
  'touch',
  'save',
  'save-and-exit',
  'chat',
  'vehicle-history',
  'create-work',
  'create-part',
  'defer-recommendations',
  'recommendations',
]);

/* ─── Состояние ─── */

const selectedWorkKeys = ref([]);
const selectedPartIds = ref([]);
const openRecommendationItems = computed(() =>
  (props.request.recommendations || []).reduce(
    (sum, doc) => sum + Number(doc.openItems || 0),
    0,
  ),
);
const canDefer = computed(() => props.request.permissions?.canDeferRecommendations === true,
);
const showRepairBlock = computed(
  () =>
    !isCustomer.value ||
    (props.request.permissions?.canViewRepairEstimate ??
      ((props.request.stage >= 3 && props.request.stage !== 11) ||
        props.request.statusPeriods?.some((row) => Number(row.stage) >= 3 && Number(row.stage) !== 11))),
);
function deferSelected(kind) {
  emit('defer-recommendations', {
    workRows: kind === 'work' ? selectedWorks.value : [],
    workIds: [],
    partIds: kind === 'part' ? selectedPartIds.value : [],
  });
}
watch(() => props.request.revision, () => { selectedWorkKeys.value = []; selectedPartIds.value = []; },
);

const transitionAction = ref('');
const stoTimeStatus = computed(() => stoReservationStatus(props.request, props.stoTimeSubmission));
const stageOneManager = computed(() => props.user.role === 'manager' && props.request.stage === 1
  && (props.request.stoStageOneTiming != null || props.request.permissions?.editableFields?.includes('slot')));
const stageOneMode = computed(() => stageOneManager.value ? stoTimeRebookMode(props.request) : 'legacy');
const routingPreview = ref(null);
const routingInspection = ref(false);
const workdayTime = minutes => String(Math.floor(minutes / 60)).padStart(2, '0') + ':' + String(minutes % 60).padStart(2, '0');
const routingError = ref('');
const routingBusy = ref(false);
const stageOneNeedsHold = computed(() => stageOneManager.value && stageOneMode.value === 'select'
  && (props.request.stoStageOneTiming?.needsSelection ?? props.request.stoStageOneTiming?.state !== 'held'));
const stageOneBlocked = computed(() => stageOneManager.value && stageOneMode.value === 'blocked');
watch([() => props.request.id, () => props.request.revision, () => props.dirty], () => { routingPreview.value = null; routingError.value = ''; });

async function submitRoutingOption(preview, selectionKey) {
  if (props.dirty || props.busy || stageOneMode.value !== 'select' || preview.revision !== props.request.revision
      || preview.requestId !== props.request.id) return;
  routingPreview.value = null;
  try { await props.perform('stoTimeRebook', preview, selectionKey, ''); }
  catch { /* родитель отображает ошибку; повторный POST не выполняется */ }
}

async function routeAtDesiredTime(confirmDeclinedStation, inspectOnly = false) {
  if (routingBusy.value) return;
  routingBusy.value = true;
  routingError.value = '';
  try {
    const source = {...props.request};
    const preview = await marketplaceApi.previewStoTime(source, routingSearch(source));
    if (props.dirty || props.busy || props.request.id !== source.id || props.request.revision !== source.revision
        || stageOneMode.value !== 'select') return;
    preview.confirmDeclinedStation = confirmDeclinedStation === true;
    const exact = exactRoutingOption(preview);
    routingInspection.value = inspectOnly;
    if (!inspectOnly && exact && !isMultiDayRoute(exact, preview.utcOffset)) await submitRoutingOption(preview, exact.selectionKey);
    else routingPreview.value = preview;
  } catch (error) {
    routingError.value = error.message;
  } finally { routingBusy.value = false; }
}
const stoTimeFenced = computed(() => !!stoTimeStatus.value);
const stoTimeProcessing = computed(() => stoTimeFenced.value
  && !['needs_review', 'unknown'].includes(stoTimeStatus.value));
const stoTimeCompletion = ref('');
watch(() => ({
  id: props.request.id, stage: props.request.stage, revision: props.request.revision,
  intent: props.request.stoReservationTransition ? {...props.request.stoReservationTransition} : null,
  status: stoTimeStatus.value, statusLabel: props.request.statusLabel,
}), (current, previous) => {
  if (current.status || previous?.id !== current.id || previous?.stage !== current.stage) {
    stoTimeCompletion.value = '';
  }
  if (previous?.status && !current.status) {
    stoTimeCompletion.value = stoReservationCompletionMessage(previous, current);
  }
}, {immediate: true});
const customerConfirmationAccepted = computed(() => props.user.role === 'customer' && props.request.customerConfirmationAccepted === true);
const stoProductionPending = computed(() => props.request.stoProduction?.status === 'pending');
const stoProductionBlocked = computed(() => stoProductionPending.value && [6, 7].includes(props.request.stage));
const productionDiagnostic = computed(() => props.request.stoProduction?.errorMessage ?? ({
  manager_required: 'Назначьте ответственного менеджера в записи на СТО.',
  mechanic_time_required: 'Укажите механиков и фактическое время в записи на СТО.',
  part_mapping_required: 'Сопоставьте запчасти СТО с номенклатурой в записи на СТО.',
  invalid_part_mapping: 'Проверьте номенклатуру и единицы измерения на СТО.',
  invalid_mechanic: 'Проверьте действующих механиков на СТО.',
  invalid_manager: 'Проверьте действующего менеджера на СТО.',
  amount_mismatch: 'Сумма заявки не совпадает с суммой строк. Требуется сверка.',
  order_validation_failed: 'Не удалось провести заказ-наряд на СТО. Требуется сверка.',
  invalid_acceptance_time: 'Требуется сверка даты приёмки автомобиля.',
  invalid_work_amount: 'Требуется сверка нормы и суммы работ.',
  invalid_part_amount: 'Требуется сверка стоимости запчастей.',
  missing_vehicle_details: 'Требуется сверка автомобиля на СТО.',
}[props.request.stoProduction?.error] ?? (props.request.stoProduction?.error ? 'Не получено подтверждение от СТО. Повтор выполняется автоматически.' : 'Синхронизация выполняется автоматически.')));
async function refreshStoTime() {
  try { await props.perform('refreshStoTime'); } catch { /* родитель отображает ошибку */ }
}
const stationDecision = ref('');
const customerSlotDialog = ref(false);
const conclusion = ref('');
const diagnosisError = ref('');
const contacts = ref([]);
const contactsLoading = ref(false);
const contactsError = ref('');
const drivers = ref([]);
const driversLoading = ref(false);
const driversError = ref('');

let emptyWorkSequence = 0;

function emptyWork() {
  emptyWorkSequence += 1;

  return {
    _clientId: `empty-work-${emptyWorkSequence}`,
    name: '',
    type: 'Работа',
    qty: 1,
    price: null,
    lineAmount: null,
    hourlyRate: props.request.laborHourRate,
    workTypeId: '',
    workCode: '',
    timeNormId: '',
    normId: '',
    normSelectionScope: '',
    normIsManual: false,
    normOverrideReason: '',
    normHours: null,
    actualHours: null,
    comment: '',
    changeNote: '',
  };
}

const placeholderWork = ref(emptyWork());

let contactsSequence = 0;
let driversSequence = 0;

/* ─── Вычисляемые ─── */

const step = computed(() => ({ ...workflow[props.request.stage], status: props.request.statusLabel || workflow[props.request.stage]?.status ,
}));
const declinedStationDialog = ref(false);

const isCustomer = computed(() => props.user.role === 'customer');
const isManager = computed(() => props.user.role === 'manager');
const isStation = computed(() => props.user.role === 'station');

const selectedVehicle = computed(() => ({
  vehicle: props.request.vehicle,
  vin: props.request.vin,
  plate: props.request.plate,
}));

const roots = computed(() =>
  (props.references.reasons || []).filter(
    (reason) =>
      !reason.parentId
      && (!isCustomer.value
        || ['maintenance', 'diagnostics'].includes(reason.code)),
  ),
);

const subtypes = computed(() =>
  (props.references.reasons || []).filter(
    (reason) => reason.parentId === props.request.reasonId,
  ),
);

const stations = computed(() =>
  props.records.filter(
    (record) => record.kind === KIND_STATION && record.active !== false,
  ),
);

const selectedStation = computed(() =>
  stations.value.find((station) => station.id === props.request.stationId)
  || null,
);

/** Справочная информация о СТО-партнёре: фактический адрес и контакты. */
const stationDetails = computed(() => {
  const saved = props.request.stationDetails || null;
  const record = selectedStation.value;

  // УК выбрала другое СТО, но ещё не сохранила ЗР: данные из справочника.
  if (record && (!saved || saved.name !== record.name)) {
    const start = record.workdayStart || '';
    const end = record.workdayEnd || '';

    return {
      name: record.name || '',
      address: record.actualAddress || record.address || '',
      contact: record.contact || '',
      phone: record.phone || '',
      email: record.email || '',
      workday: start && end ? `${start}–${end}` : '',
    };
  }

  return saved || { name: props.request.station || '' };
});

/** Дата и время в том же виде, что и в полях визита: «6 ноября 2026 г., 11:02». */
function longDateTime(value) {
  const date = new Date(value);

  if (!value || Number.isNaN(date.getTime())) {
    return '';
  }

  const zone = import.meta.env?.VITE_SERVICE_TIMEZONE || 'Europe/Moscow';
  const day = new Intl.DateTimeFormat('ru-RU', {
    day: 'numeric', month: 'long', year: 'numeric', timeZone: zone,
  }).format(date);
  const time = new Intl.DateTimeFormat('ru-RU', {
    hour: '2-digit', minute: '2-digit', hour12: false, timeZone: zone,
  }).format(date);

  return `${day}, ${time}`;
}

/** Контакты СТО без повтора телефона, если он уже указан в контактном лице. */
const stationContacts = computed(() => {
  const details = stationDetails.value;
  const digits = (text) => String(text || '').replace(/\D/g, '');
  const contact = details.contact || '';
  const phone = details.phone && !digits(contact).includes(digits(details.phone))
    ? details.phone
    : '';

  return [contact, phone, details.email].filter(Boolean).join(' · ');
});

const previousMileageText = computed(() => (
  props.request.previousServiceMileage != null
    ? Number(props.request.previousServiceMileage).toLocaleString('ru-RU')
    : 'Нет данных из предыдущих заявок'
));

const calculatedCompletionAt = computed(() => {
  if (!props.dirty && props.request.plannedCompletionAt) {
    return props.request.plannedCompletionAt;
  }

  return (
    calculatePlannedCompletion(props.request, selectedStation.value)
    || props.request.plannedCompletionAt
    || '');
});

// Заказчик вносит работы только в Черновике (без норм времени и стоимости).
const canWork = computed(
  () => isAllowed('works') && (!isCustomer.value || props.request.stage === 0),
);

/* ─── Изменения работ и ЗЧ на стадии «В работе» ─── */

const STAGE_IN_WORK = 5;

const ADVANCE_BLOCKED_HINT = 'Работы или запчасти изменены: «Далее» станет доступна '
  + 'после согласования изменений в ЛК УК и ЛК Заказчика';

/** «Далее» неактивна, пока изменения работ/ЗЧ не согласованы УК и Заказчиком. */
const advanceBlockedByWorkChange = computed(
  () => props.request.permissions?.advanceBlockedByWorkChange === true,
);

const NO_WORKS_HINT = 'В ЗР нет работ: добавьте хотя бы одну работу, '
  + 'чтобы перевести ЗР далее по маршруту';

/**
 * УК (маршрутизация / согласование работ и з/ч) и Заказчик (финальное
 * согласование) могли удалить все работы или перенести их в Рекомендации:
 * ЗР без работ далее по маршруту не переводится.
 */
const advanceBlockedByNoWorks = computed(() => {
  const ownsApproval = (isManager.value && props.request.stage === 1)
    || (isCustomer.value && props.request.stage === 3);

  return ownsApproval && !props.request.works.some(
    (work) => work.workTypeId || String(work.name || '').trim(),
  );
});

/** СТО может менять работы и ЗЧ в ходе ремонта (не во время согласования). */
const canChangeInWork = computed(
  () => isStation.value && props.request.stage === STAGE_IN_WORK && canWork.value,
);

/** Столбец «Примечание к изменению» виден, пока изменения не согласованы. */
const showChangeNotes = computed(
  () => props.request.stage === STAGE_IN_WORK
    && (canChangeInWork.value || Boolean(props.request.workChange)),
);

const changeItems = computed(() => new Map(
  (props.request.workChange?.items || []).map((item) => [`${item.kind}:${item.id}`, item]),
));

/** Изменение строки относительно согласованной сметы (added/changed). */
function lineChange(kind, line) {
  if (!showChangeNotes.value) {
    return '';
  }

  if (!line.id) {
    return canChangeInWork.value ? 'added' : '';
  }

  return changeItems.value.get(`${kind}:${line.id}`)?.action || '';
}

const displayedWorks = computed(() => {
  if (props.request.works.length) {
    return props.request.works;
  }

  return canWork.value ? [placeholderWork.value] : [];
});

const canAddWork = computed(() => {
  const last = displayedWorks.value.at(-1);

  return Boolean(last?.workTypeId || String(last?.name || '').trim());
});

/** Черновик в ЛК Заказчика: только перечень работ, без норм и стоимости. */
const customerDraftWorks = computed(
  () => isCustomer.value && props.request.stage === 0,
);

/**
 * Вкладки внутри ЗР. При открытии ЗР вкладка выбирается по этапу
 * (zrTabMemory.js); пока ЗР открыта, сохраняется вкладка, на которой её оставили.
 */
const ZR_TABS = [
  { key: 'vehicle', label: 'Автомобиль и причина обращения' },
  { key: 'works', label: 'Работы и ЗЧ' },
  { key: 'acts', label: 'Акты приёма-передачи' },
  { key: 'documents', label: 'Документы по заявке' },
  { key: 'media', label: 'Фото, видео и документы' },
  { key: 'payments', label: 'Взаиморасчёты' },
  { key: 'history', label: 'История ТО и работ' },
];
const activeTab = ref(rememberedZrTab(props.request.id, props.request.stage));
watch(activeTab, (key) => rememberZrTab(props.request.id, props.request.stage, key));
/** Историю ТС загружаем только после первого открытия вкладки. */
const historyVisited = ref(activeTab.value === 'history');
const panelRoot = ref(null);
watch(() => [props.request.id, props.request.stage], ([id, stage]) => {
  activeTab.value = rememberedZrTab(id, stage);
  historyVisited.value = historyVisited.value || activeTab.value === 'history';
});

/** Ближайший прокручиваемый контейнер рабочей области (или окно). */
function scrollParent(element) {
  for (let node = element?.parentElement; node; node = node.parentElement) {
    const { overflowY } = getComputedStyle(node);

    if (/(auto|scroll)/.test(overflowY) && node.scrollHeight > node.clientHeight) {
      return node;
    }
  }

  return null;
}

/** Переход между вкладками ЗР всегда начинается с верха карточки. */
async function selectTab(key) {
  activeTab.value = key;

  if (key === 'history') {
    historyVisited.value = true;
  }

  await nextTick();

  const container = scrollParent(panelRoot.value);

  if (container) {
    container.scrollTop = 0;
  }

  window.scrollTo?.(0, 0);
}
const closingDocuments = computed(() => props.request.closing?.documents || []);
const hasClosingDocuments = computed(() =>
  closingDocuments.value.length > 0 ||
  (props.request.permissions?.canGenerateDocuments === true && props.request.stage === 7),
);
const hasInvoices = computed(() =>
  closingDocuments.value.some((doc) => String(doc.type).endsWith('invoice')),
);

const canDiagnose = computed(
  () => props.request.permissions?.canDiagnose === true,
);

const canStationDecide = computed(
  () => isStation.value && props.request.permissions?.canStationDecide === true,
);

const canCustomerSlotDecide = computed(
  () => isCustomer.value
    && props.request.permissions?.canCustomerSlotDecide === true,
);

const estimateChangedSinceReview = computed(
  () => props.request.estimateChangedSinceReview
    ?? props.request.estimateVersion !== props.request.reviewBaselineVersion,
);

const managerReviewingStationChanges = computed(
  () => isManager.value
    && props.request.stage === 1
    && props.request.reviewContext === REVIEW_STATION_CHANGES,
);

const stationReviewingManagerChanges = computed(
  () => isStation.value
    && props.request.stage === 2
    && props.request.reviewContext === REVIEW_MANAGER_CHANGES,
);

const stationDecisionPrompt = computed(() => {
  if (estimateChangedSinceReview.value) {
    return 'Отправьте изменения работ и запчастей на согласование в УК';
  }

  return stationReviewingManagerChanges.value
    ? 'Примите корректировки УК и направьте финальную заявку Заказчику'
    : 'Подтвердите время, предложите другое или откажитесь от заявки';
});

const stationConfirmLabel = computed(() => {
  if (estimateChangedSinceReview.value) {
    return 'Отправить изменения в УК';
  }

  return stationReviewingManagerChanges.value
    ? 'Принять и направить Заказчику'
    : 'Подтвердить время';
});

const routeActionTitle = computed(() => {
  if (
    isManager.value
    && props.request.stage === 1
    && props.request.reviewContext === REVIEW_STATION_CHANGES
  ) {
    return 'Согласовать и направить Заказчику';
  }

  return step.value.next;
});

const returnActionTitle = computed(() => {
  if (managerReviewingStationChanges.value) {
    return 'Вернуть в СТО для корректировки';
  }
  if (props.request.stage === 4) {
    return 'Вернуть Заказчику на согласование';
  }

  return 'Вернуть';
});

const managerRoutesToStation = computed(
  () => isManager.value
    && props.request.stage === 1
    && !(
      props.request.reviewContext === REVIEW_STATION_CHANGES

    ),
);

/* ─── Права на редактирование ─── */

function isAllowed(key) {
  if (props.busy || stoTimeFenced.value) {
    return false;
  }

  const fields = props.request.permissions?.editableFields || [];

  return fields.includes(key);
}

/* ─── События ─── */

function touch() {
  emit('touch');
}

/* ─── Автомобиль ─── */

function selectVehicle(vehicle) {
  applyVehicleSelection(props.request, vehicle);

  touch();
}

/* ─── Причина обращения ─── */

function reasonChanged() {
  resetReasonSubtype(props.request, isAllowed('reasonSubtypeId'));

  touch();
}

/* ─── Контактные лица ─── */

async function loadContacts() {
  const vehicleId = props.request.vehicleId;
  const version = ++contactsSequence;

  contacts.value = [];
  contactsError.value = '';

  if (!vehicleId) {
    contactsLoading.value = false;

    return;
  }

  contactsLoading.value = true;

  try {
    const rows = await marketplaceApi.vehicleContacts(vehicleId);

    if (version === contactsSequence) {
      contacts.value = rows;
    }
  } catch (e) {
    if (version === contactsSequence) {
      contactsError.value = e.message;
    }
  } finally {
    if (version === contactsSequence) {
      contactsLoading.value = false;
    }
  }
}

function contactLabel(contact) {
  return `${contact.fullName} · ${contact.phone}`;
}

async function loadDrivers() {
  const vehicleId = props.request.vehicleId;
  const version = ++driversSequence;

  drivers.value = [];
  driversError.value = '';

  if (!vehicleId) {
    driversLoading.value = false;

    return;
  }

  driversLoading.value = true;

  try {
    const rows = await marketplaceApi.vehicleDrivers(vehicleId);

    if (version === driversSequence) drivers.value = rows;
  } catch (e) {
    if (version === driversSequence) driversError.value = e.message;
  } finally {
    if (version === driversSequence) driversLoading.value = false;
  }
}

/* ─── Работы ─── */

async function addWork() {
  if (!canWork.value || !canAddWork.value) {
    return;
  }

  props.request.works.push(emptyWork());
  touch();
  await nextTick();
  document.querySelector('.works-grid tbody tr:last-child .work-type-picker input')?.focus();
}

function removeWork(index) {
  const [removed] = props.request.works.splice(index, 1);
  if (removed) {
    selectedWorkKeys.value = selectedWorkKeys.value.filter((key) => key !== workKey(removed));
  }
  touch();
}

/* ─── Выделение строк работ и групповые действия ─── */

/**
 * Ключ строки: id сохранённой строки или клиентский id новой строки.
 * Новым строкам без _clientId он присваивается при первом обращении.
 */
function workKey(work) {
  if (work.id) {
    return work.id;
  }

  if (!work._clientId) {
    emptyWorkSequence += 1;
    work._clientId = `new-work-${emptyWorkSequence}`;
  }

  return work._clientId;
}

/** Колонка выбора видна, если с работами можно что-то сделать. */
const canSelectWorks = computed(() => canWork.value || canDefer.value);

/** Строки, доступные для выделения (без пустой строки-заглушки). */
const selectableWorks = computed(() => (props.request.works || []).filter(
  (work) => work !== placeholderWork.value
    && (canWork.value || Boolean(work.id)),
));

const selectedWorks = computed(() => {
  const keys = new Set(selectedWorkKeys.value);

  return selectableWorks.value.filter((work) => keys.has(workKey(work)));
});

const allWorksSelected = computed(() => selectableWorks.value.length > 0
  && selectedWorks.value.length === selectableWorks.value.length,
);

function isWorkSelectable(work) {
  return selectableWorks.value.includes(work);
}

function isWorkSelected(work) {
  return selectedWorkKeys.value.includes(workKey(work));
}

function toggleWork(work, checked) {
  const key = workKey(work);
  const rest = selectedWorkKeys.value.filter((item) => item !== key);

  selectedWorkKeys.value = checked ? [...rest, key] : rest;
}

function toggleAllWorks(checked) {
  selectedWorkKeys.value = checked
    ? selectableWorks.value.map((work) => workKey(work))
    : [];
}

function deleteSelectedWorks() {
  if (!canWork.value || !selectedWorks.value.length) {
    return;
  }

  const selected = new Set(selectedWorks.value);
  const kept = props.request.works.filter((work) => !selected.has(work));

  props.request.works.splice(0, props.request.works.length, ...kept);
  selectedWorkKeys.value = [];
  touch();
}

function copySelectedWorks() {
  if (!canWork.value || !selectedWorks.value.length) {
    return;
  }

  const selected = new Set(selectedWorks.value);
  const rows = [];

  for (const work of props.request.works) {
    rows.push(work);

    if (selected.has(work)) {
      const copy = JSON.parse(JSON.stringify(work));

      delete copy.id;
      delete copy._normLoading;
      emptyWorkSequence += 1;
      copy._clientId = `copy-work-${emptyWorkSequence}`;
      rows.push(copy);
    }
  }

  props.request.works.splice(0, props.request.works.length, ...rows);
  touch();
}

/** Перенос в рекомендации возможен для любых строк с наименованием. */
const canMoveSelectedWorks = computed(() => selectedWorks.value.length > 0
  && selectedWorks.value.every(
    (work) => work.workTypeId || String(work.name || '').trim(),
  ),
);

async function workTypeChanged(row, workType) {
  if (row === placeholderWork.value) {
    props.request.works.push(row);
    placeholderWork.value = emptyWork();
  }

  row.name = workType?.name || '';
  row.workCode = workType?.code || '';
  row.timeNormId = '';
  row.normId = '';
  row.normSelectionScope = '';
  row.normApplicabilityLabel = "";
  row._normApplicabilityLabel = "";
  row.normIsManual = false;
  row.normOverrideReason = '';
  row.normHours = null;
  row._normMessage = '';
  recalculateWork(row);
  touch();

  // Заказчик в Черновике нормы не заполняет: их подберёт сервер и проверит УК.
  if (customerDraftWorks.value) {
    return;
  }

  if (!workType?.id || !props.request.vehicleId) {
    row._normMessage = props.request.vehicleId
      ? ''
      : 'Сначала выберите автомобиль';

    return;
  }

  const selectedWorkTypeId = workType.id;
  row._normLoading = true;

  try {
    const result = await marketplaceApi.resolveTimeNorm(
      selectedWorkTypeId,
      props.request.vehicleId,
      row.qty || 1,
      props.request.laborRateType || "general",
    );

    if (row.workTypeId !== selectedWorkTypeId) {
      return;
    }

    const rateType = props.request.laborRateType || "general";
    const rate = Object.hasOwn(props.request.laborRates || {}, rateType)
      ? props.request.laborRates[rateType] : result.laborHourRate;
    row.hourlyRate = rate == null ? null : Number(rate);
    row.normSelectionScope = result.scope || '';

    row._normApplicabilityLabel = result.norm?.applicabilityLabel || "";
    row.normApplicabilityLabel = row._normApplicabilityLabel;

    if (result.status === 'selected') {
      row.timeNormId = result.norm?.id || '';
      row.normId = result.norm?.normId || '';
      row.normHours = result.norm?.hours ?? null;
      row.price = result.unitPrice == null ? null : Number(result.unitPrice);
      row.lineAmount = result.amount == null ? null : Number(result.amount);
      row._normMessage = row.normHours == null
        ? 'Для выбранной нормы часы не заполнены. Укажите ручное значение и причину.'
        : "";
    } else if (result.status === 'conflict') {
      const identifiers = (result.conflicts || [])
        .map((item) => item.normId)
        .filter(Boolean)
        .join(', ');
      row._normMessage = `Конфликт норм${identifiers ? `: ${identifiers}` : ""}. Исправьте применимость в справочнике.`;
    } else {
      row._normMessage = 'Подходящая норма не найдена. Укажите ручное значение и причину.';
    }

    recalculateWork(row);
    touch();
  } catch (error) {
    if (row.workTypeId === selectedWorkTypeId) {
      row._normMessage = error.message;
    }
  } finally {
    if (row.workTypeId === selectedWorkTypeId) {
      row._normLoading = false;
    }
  }
}

function workNameEdited(row, value) {
  if (row === placeholderWork.value && String(value || '').trim()) {
    props.request.works.push(row);
    placeholderWork.value = emptyWork();
  }

  row.name = value;
  row.workTypeId = '';
  row.workCode = '';
  row.timeNormId = '';
  row.normId = '';
  row.normSelectionScope = '';
  row.normIsManual = false;
  row.normOverrideReason = '';
  row.normHours = null;
  row._normMessage = '';
  recalculateWork(row);
  touch();
}

function manualNormChanged(row) {
  row.timeNormId = '';
  row.normIsManual = true;
  row.normSelectionScope = 'manual';
  recalculateWork(row);
  touch();
}

function scopeLabel(scope) {
  return (
    {
    vehicle: 'конкретное ТС',
    generation_modification: 'поколение и модификация',
    generation: 'поколение',
    make_model: 'марка и модель',
    make: 'марка',
    general: 'общая',
  }[scope] || 'норма справочника');
}

function createWork(row, name) {
  emit('create-work', {
    name,
    rowId: row.id || '',
    clientId: row._clientId || '',
    index: props.request.works.indexOf(row),
  });
}

function laborRateChanged() {
  const rate = props.request.laborRates?.[props.request.laborRateType || "general"] ?? null;
  props.request.laborHourRate = rate == null ? null : Number(rate);
  for (const work of props.request.works || []) {
    work.hourlyRate = props.request.laborHourRate;
    recalculateWork(work);
  }
  touch();
}

function recalculateWork(work) {
  const rate = Number(work.hourlyRate ?? props.request.laborHourRate);
  const hours = Number(work.normHours);
  const quantity = Number(work.qty);
  const hasRate = work.hourlyRate != null || props.request.laborHourRate != null;
  const hasHours = work.normHours !== null && work.normHours !== '';
  const hasQuantity = Number.isFinite(quantity) && quantity > 0;

  work.hourlyRate = hasRate && Number.isFinite(rate) ? rate : null;
  work.price = hasRate && hasHours && Number.isFinite(rate) && Number.isFinite(hours)
    ? Number((rate * hours).toFixed(2))
    : null;
  work.lineAmount = work.price !== null && hasQuantity
    ? Number((work.price * quantity).toFixed(2))
    : null;
}

function workQuantityChanged(work) {
  recalculateWork(work);
  touch();
}

function workAmount(work) {
  return work.lineAmount == null ? null : Number(work.lineAmount);
}

/* ─── Агентская скидка СТО (только ЛК УК и ЛК СТО) ─── */

const showAgentDiscount = computed(() => !isCustomer.value);
const stationAgentPercent = computed(() => {
  const value = selectedStation.value?.agentDiscountPercent;
  return value == null || value === '' ? null : Number(value);
});

function lineAgentPercent(line) {
  return agentDiscountPercent(line, props.request, stationAgentPercent.value);
}

function workAgentDiscount(work) {
  return agentDiscountAmount(workAmount(work), lineAgentPercent(work));
}

/** Стоимость работы в таблице: Заказчику — полная, в ЛК УК и ЛК СТО — за вычетом агентской скидки. */
function workNetAmount(work) {
  const amount = workAmount(work);
  if (amount == null || !showAgentDiscount.value) return amount;
  return Math.round((amount - (workAgentDiscount(work) ?? 0)) * 100) / 100;
}

const agentDiscountTotals = computed(() => {
  let discount = 0;
  let sum = 0;
  for (const work of props.request.works || []) {
    const amount = workAmount(work);
    if (amount == null) continue;
    sum += amount;
    discount += agentDiscountAmount(amount, lineAgentPercent(work)) ?? 0;
  }
  // «ЗЧ от УК» реализует УК: в оплату СТО они не входят.
  let managerParts = 0;
  for (const part of props.request.parts || []) {
    const amount = Number(part.qty || 0) * Number(part.price || 0);
    sum += amount;
    discount += agentDiscountAmount(amount, lineAgentPercent(part)) ?? 0;
    if (part.fromManager || (props.request.partsFromManager && !props.request.partsTransfer)) managerParts += amount;
  }
  discount = Math.round(discount * 100) / 100;
  return { discount, station: Math.round((sum - discount - managerParts) * 100) / 100 };
});


/* ─── Карточка работы и итоги таблицы ─── */

const dialogWork = ref(null);
const dialogWorkPosition = computed(() => displayedWorks.value.indexOf(dialogWork.value) + 1);

/** Двойное нажатие по строке открывает карточку (кроме флажка и кнопки удаления). */
function openWorkDialog(work, event) {
  if (event?.target?.closest?.('.selection-col, .delete-row')) {
    return;
  }

  dialogWork.value = work;
}

watch(() => props.request.revision, () => {
  if (dialogWork.value && !displayedWorks.value.includes(dialogWork.value)) {
    dialogWork.value = null;
  }
});

function workRate(work) {
  const rate = work.hourlyRate ?? props.request.laborHourRate;

  return rate == null || rate === '' ? null : Number(rate);
}

/** Строка-подсказка под наименованием: что требует внимания в карточке. */
function workAttention(work) {
  if (customerDraftWorks.value) {
    return work.comment ? { text: `💬 ${work.comment}`, error: false } : null;
  }

  if (work._normLoading) {
    return { text: 'Подбираем норму…', error: false };
  }

  if (work._normMessage) {
    return { text: work._normMessage, error: /^(Конфликт|Подходящая|Для выбранной)/.test(work._normMessage) };
  }

  if (canWork.value && work.normIsManual && !String(work.normOverrideReason || '').trim()) {
    return { text: 'Ручная норма: укажите причину в карточке работы', error: true };
  }

  if (canChangeInWork.value && lineChange('work', work) && !String(work.changeNote || '').trim()) {
    return { text: 'Укажите примечание к изменению в карточке работы', error: true };
  }

  return work.comment ? { text: `💬 ${work.comment}`, error: false } : null;
}

function workTooltip(work) {
  const applicability = work.normIsManual
    ? 'Ручная норма для этой заявки'
    : work.normApplicabilityLabel || work._normApplicabilityLabel || '';

  return [work.name, applicability, 'Двойное нажатие — карточка работы']
    .filter(Boolean)
    .join('\n');
}

function formatHours(value) {
  return Number(value || 0).toLocaleString('ru-RU', { maximumFractionDigits: 2 });
}

/** Итого по работам: нормо-часы × кратность, стоимость и агентская скидка. */
const worksTotals = computed(() => {
  let hours = 0;
  let amount = 0;
  let discount = 0;

  for (const work of props.request.works || []) {
    const norm = Number(work.normHours);
    const qty = Number(work.qty);

    if (work.normHours != null && work.normHours !== '' && Number.isFinite(norm) && Number.isFinite(qty)) {
      hours += norm * qty;
    }

    const line = workNetAmount(work);

    if (line != null) {
      amount += line;
      discount += workAgentDiscount(work) ?? 0;
    }
  }

  return {
    hours: Math.round(hours * 100) / 100,
    amount: Math.round(amount * 100) / 100,
    discount: Math.round(discount * 100) / 100,
  };
});

/* ─── Диагностика ─── */

function diagnosticAttachmentIds() {
  return (props.request.attachments || [])
    .filter(
      (attachment) =>
        attachment.purpose === PURPOSE_DIAGNOSTIC
        && attachment.periodId === props.request.currentPeriodId,
    )
    .map((attachment) => attachment.id);
}

async function saveDiagnosis() {
  diagnosisError.value = '';

  try {
    await props.perform(PERFORM_DIAGNOSIS, {
      conclusion: conclusion.value,
      attachmentIds: diagnosticAttachmentIds(),
    });

    conclusion.value = '';
  } catch (e) {
    diagnosisError.value = e.message;
  }
}

/* ─── Переходы ─── */

watch(stoTimeFenced, (fenced) => {
  if (fenced) {
    transitionAction.value = '';
    stationDecision.value = '';
    customerSlotDialog.value = false;
    declinedStationDialog.value = false;
  }
});

async function openNext(confirmDeclinedStation = false) {
  if (props.dirty || props.busy || stoTimeFenced.value || stageOneBlocked.value || routingBusy.value) {
    return;
  }

  if (isCustomer.value && props.request.stage === 0) {
    const attachmentIds = (props.request.attachments || [])
      .filter(
        (file) =>
          file.purpose === 'evidence'
          && file.periodId === props.request.currentPeriodId
          && !file.linked,
      )
      .map((file) => file.id);

    try {
      await props.perform('transition', TRANSITION_NEXT, {
        comment: props.request.routeComment || '',
        attachmentIds,
      });
    } catch {
      // Родительский компонент уже выводит сообщение API.
    }

    return;
  }

  if (managerRoutesToStation.value || managerReviewingStationChanges.value) {
    if (managerRoutesToStation.value && confirmDeclinedStation !== true && (props.request.declinedStationIds || []).includes(props.request.stationId)) {
      declinedStationDialog.value = true;
      return;
    }
    if (stageOneNeedsHold.value) {
      await routeAtDesiredTime(confirmDeclinedStation);
      return;
    }
    try {
      await props.perform('transition', TRANSITION_NEXT, {
        comment: '',
        attachmentIds: [],
        confirmDeclinedStation: confirmDeclinedStation === true,
      });
    } catch {
      // Родительский компонент уже выводит сообщение API.
    }

    return;
  }

  declinedStationDialog.value = false;
  transitionAction.value = TRANSITION_NEXT;
}

function openReturn() {
  if (props.dirty || props.busy || stoTimeFenced.value) {
    return;
  }

  transitionAction.value = TRANSITION_RETURN;
}

function closeTransition() {
  transitionAction.value = '';
}

async function openStationDecision(decision) {
  if (props.dirty || stoTimeFenced.value) {
    return;
  }

  if (decision === STATION_CONFIRM) {
    try {
      await props.perform('stationDecision', decision, { comment: props.request.routeComment || '' ,
      });
    } catch { /* Сообщение API отображает родитель. */ }
    return;
  }
  stationDecision.value = decision;
}

function closeStationDecision() {
  stationDecision.value = '';
}

async function acceptStationSlot() {
  if (props.dirty || stoTimeFenced.value) {
    return;
  }

  try {
    await props.perform('customerSlotDecision', 'accepted', {
      comment: '',
    });
  } catch {
    // Родительский компонент уже выводит сообщение API.
  }
}

watch(() => props.request.vehicleId, () => {
  loadContacts();
  loadDrivers();
},
);
onMounted(() => {
  loadContacts();
  loadDrivers();
});
</script>

<template>
  <section ref="panelRoot" class="document-panel">
    <!-- Шапка -->
    <!-- Компактная шапка: название, номер, статус и дата создания в одну строку -->
    <div class="document-head zr-head">
      <div class="zr-head-line">
        <span class="zr-head-title">Заявка на ремонт</span>
        <h1>{{ request.number }}</h1>
        <span class="status" :class="statusClass(request.stage, request.permissions)">
          {{ step.status }}
        </span>
        <small class="zr-head-created">Создана {{ formatDateTime(request.createdAt) }}</small>
      </div>
      <p v-if="request.overdueSeconds" class="overdue zr-head-overdue">
        Превышение планового срока: {{ duration(request.overdueSeconds) }}
      </p>
    </div>

    <div v-if="customerConfirmationAccepted" class="info-banner" role="status">
      Время визита согласовано. Дополнительных действий не требуется.
    </div>
    <div v-else-if="stoTimeFenced" class="manager-parts-banner" role="status">
      <span v-if="stoTimeProcessing" class="sto-reservation-spinner" aria-hidden="true"></span>
      <span v-if="stoTimeStatus === 'needs_review'">
        <strong>Требуется сверка операции с резервом СТО.</strong> Заявка заблокирована до устранения расхождения.
      </span>
      <span v-else-if="stoTimeStatus === 'unknown'">
        <strong>Результат операции с резервом СТО неизвестен.</strong> Обновите заявку, прежде чем повторять действие.
      </span>
      <span v-else>
        <strong>{{ stoReservationPendingMessage(request) }}</strong> Этап и назначенная СТО не меняются до подтверждения. Состояние обновляется автоматически; повторно отправлять запрос не нужно.
      </span>
      <button type="button" class="ghost-btn" :disabled="busy" @click="refreshStoTime">Обновить состояние</button>
    </div>

    <div v-if="stoTimeCompletion && !stoTimeFenced && !customerConfirmationAccepted" class="sto-reservation-complete" role="status">
      <span>{{ stoTimeCompletion }}</span>
      <button type="button" class="ghost-btn" @click="stoTimeCompletion = ''">Закрыть</button>
    </div>

    <div v-if="stoProductionPending" class="manager-parts-banner" role="status">
      <span><strong>{{ request.stoProduction.stage === 10 ? 'Оплата на СТО синхронизируется.' : request.stoProduction.stage === 7 ? 'Ожидается проведение заказ-наряда на СТО.' : 'Производственный статус СТО синхронизируется.' }}</strong> {{ productionDiagnostic }}</span>
      <button type="button" class="ghost-btn" :disabled="busy || dirty" @click="refreshStoTime">Обновить состояние</button>
    </div>
    <div v-else-if="request.stoProduction?.stage === 10 && request.stoProduction.status === 'delivered'" class="manager-parts-banner manager-parts-banner--success" role="status">
      <strong>Оплата на СТО проведена.</strong>
    </div>
    <div v-else-if="request.stoProduction?.stage === 7 && request.stoProduction.status === 'delivered'" class="manager-parts-banner manager-parts-banner--success" role="status">
      <strong>Заказ-наряд на СТО проведён.</strong>
    </div>

    <div v-else-if="request.stoProduction && user.role === 'station' && [5, 6].includes(request.stage)" class="manager-parts-banner" role="status">
      <span>Перед {{ request.stage === 5 ? 'завершением ремонта' : 'выдачей автомобиля' }} проверьте производственный учёт в записи на СТО: менеджер, механики, фактическое время и запчасти СТО. Проверка выполняется при переходе автоматически.</span>
    </div>

    <!-- Вкладки ЗР: стартовая вкладка зависит от этапа -->
    <nav class="zr-tabs" role="tablist" aria-label="Разделы заявки">
      <button
        v-for="tab in ZR_TABS"
        :key="tab.key"
        type="button"
        role="tab"
        class="zr-tab"
        :class="{ active: activeTab === tab.key }"
        :aria-selected="activeTab === tab.key"
        :aria-controls="`zr-tab-${tab.key}`"
        @click="selectTab(tab.key)"
      >{{ tab.label }}</button>
    </nav>

    <!-- ЛК СТО, «Ожидание ТС на СТО»: «ЗЧ от УК» ещё не приняты на склад СТО -->
    <div v-if="request.permissions?.canAcceptManagerParts" class="manager-parts-banner" role="alert">
      <span>
        <strong>ЗЧ от УК:</strong> примите ЗЧ, перемещаемые со склада УК на «Склад от УК», кнопкой
        «Принять ЗЧ от УК» на вкладке <a href="#" @click.prevent="selectTab('works')">«Работы и ЗЧ»</a>.
        До этого перевести ЗР на этап «В работе» нельзя.
      </span>
    </div>

    <!-- ЛК СТО: нехватка ЗЧ на складе (этапы «Ожидание ТС на СТО» и «В работе») -->
    <div v-if="isStation && request.stockShortage?.length" class="stock-shortage-banner" role="alert">
      <strong>Недостаточно ЗЧ на складе СТО:</strong>
      <ul>
        <li v-for="line in request.stockShortage" :key="line">{{ line }}</li>
      </ul>
      <span>
        Оприходуйте эти ЗЧ на склад: без них ЗР нельзя перевести на этап «ТС готово к выдаче Заказчику».
      </span>
    </div>

    <div v-show="activeTab === 'vehicle'" id="zr-tab-vehicle" class="zr-tab-panel" role="tabpanel">
      <!-- Автомобиль -->
      <div class="section-title">
        <h3>Автомобиль</h3>
      </div>

      <VehiclePicker
        :request-id="request.id"
        :vehicle-id="request.vehicleId"
        :vehicle="selectedVehicle"
        :disabled="busy || !isCustomer || !isAllowed('vehicleId')"
        @select="selectVehicle"
      />

      <!-- Текущий и предыдущий пробег в одну строку, единое оформление -->
      <div class="form-grid mileage-row">
        <label>
          Текущий пробег, км
          <input
            v-model="request.mileage"
            :disabled="!isAllowed('mileage')"
            inputmode="numeric"
            placeholder="Введите пробег"
            @input="touch"
          />
        </label>

        <label class="previous-mileage-field">
          Предыдущий пробег, км
          <input
            :value="previousMileageText"
            type="text"
            readonly
            disabled
            tabindex="-1"
            aria-readonly="true"
            title="Справочно: из предыдущих заявок по ТС, не редактируется"
          />
          <small class="field-hint">
            {{
              request.previousServiceAt
                ? 'Справочно, заполнен ' + formatDateTime(request.previousServiceAt)
                : 'Справочно, из предыдущих заявок по ТС'
            }}
          </small>
        </label>
      </div>

      <!-- Причина обращения -->
      <div class="section-title">
        <h3>Причина обращения</h3>
      </div>

      <div class="form-grid">
        <label>
          Причина обращения
          <select
            v-model="request.reasonId"
            :disabled="!isAllowed('reasonId')"
            @change="reasonChanged"
          >
            <option value="">Выберите причину</option>
            <option v-for="reason in roots" :key="reason.id" :value="reason.id">
              {{ reason.name }}
            </option>
          </select>
        </label>

        <label v-if="!isCustomer">
          Подвид обращения
          <select
            v-model="request.reasonSubtypeId"
            :disabled="!isAllowed('reasonSubtypeId') || !subtypes.length"
            @change="touch"
          >
            <option value="">
              {{ subtypes.length ? 'Выберите подвид' : 'Без подвида' }}
            </option>
            <option
              v-for="subtype in subtypes"
              :key="subtype.id"
              :value="subtype.id"
            >
              {{ subtype.name }}
            </option>
          </select>
        </label>

        <label class="full">
          Дополнительная информация (необязательно)
          <textarea
            v-model="request.description"
            :disabled="!isAllowed('description')"
            placeholder="Укажите дополнительную информацию при необходимости"
            @input="touch"
          />
        </label>
      </div>

      <!-- Контактные лица и даты -->
      <div class="section-title">
        <h3>Контактные лица и дата обращения</h3>
      </div>

      <!-- Даты: желаемая, подтверждённая СТО и фактическое окончание ремонта -->
      <div class="form-grid visit-dates-row">
        <ConfirmedDateTimeInput
          v-model="request.slot"
          title="Желаемая дата и время визита"
          :disabled="!isAllowed('slot') || stageOneBlocked || routingBusy"
          :min-time="VISIT_TIME_START"
          :max-time="VISIT_TIME_END"
          @confirm="touch"
        />

        <ConfirmedDateTimeInput
          v-model="request.stationSlot"
          title="Дата и время визита, подтверждённые СТО"
          :disabled="isCustomer || isManager || !isAllowed('stationSlot')"
          :min-time="VISIT_TIME_START"
          :max-time="VISIT_TIME_END"
          @confirm="touch"
        />

        <div class="confirmed-datetime is-disabled repair-completed-field">
          <span class="confirmed-datetime__label">
            Фактическая дата и время окончания ремонта
          </span>
          <div class="confirmed-datetime-control">
            <button
              type="button"
              class="confirmed-datetime-trigger"
              disabled
              title="Фиксируется при переходе ЗР на этап «ТС готово к выдаче Заказчику»"
            >
              <span class="confirmed-datetime-trigger__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24">
                  <path d="M7 3v3M17 3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z" />
                </svg>
              </span>
              <span class="confirmed-datetime-trigger__value">
                <small>Дата и время</small>
                <strong>
                  {{ request.repairCompletedAt ? longDateTime(request.repairCompletedAt) : 'Ремонт не завершён' }}
                </strong>
              </span>
            </button>
          </div>
          <small v-if="!request.repairCompletedAt" class="confirmed-datetime__hint">
            {{
              calculatedCompletionAt
                ? 'Расчётное время: ' + formatDateTime(calculatedCompletionAt)
                : 'Заполнится при переходе на этап выдачи ТС'
            }}
          </small>
        </div>
      </div>

      <button v-if="stageOneManager && stageOneMode === 'select'" type="button" class="ghost-btn"
        :disabled="busy || dirty || routingBusy || stoTimeFenced"
        @click="routeAtDesiredTime(false, true)">Возможности и свободное время СТО</button>
      <FormAlert v-if="routingError">{{ routingError }}</FormAlert>
      <p v-if="stageOneBlocked && !stoTimeFenced" role="status">
        Выбор времени СТО недоступен. Назначьте и сохраните СТО или обновите заявку.
      </p>

      <!-- Контактное лицо и водитель Заказчика -->
      <div class="form-grid contacts-row">
        <label>
          Контактное лицо Заказчика
          <select
            v-model="request.contactId"
            :disabled="
              !isAllowed('contactId') || !request.vehicleId || contactsLoading
            "
            @change="touch"
          >
            <option value="">
              {{
                !request.vehicleId
                  ? 'Сначала выберите ТС'
                  : contactsLoading
                    ? 'Загружаем контакты…'
                    : 'Выберите контактное лицо'
              }}
            </option>
            <option
              v-if="
                request.contactId &&
                !contacts.some((item) => item.id === request.contactId)
              "
              :value="request.contactId"
            >
              {{ request.contact || 'Выбранное контактное лицо' }}
            </option>
            <option
              v-for="contact in contacts"
              :key="contact.id"
              :value="contact.id"
            >
              {{ contactLabel(contact) }}
            </option>
          </select>
          <small v-if="contactsError" class="error-message">
            {{ contactsError }}
          </small>
        </label>

        <label>
          Водитель Заказчика
          <select
            v-model="request.driverId"
            :disabled="
              !isAllowed('driverId') || !request.vehicleId || driversLoading
            "
            @change="touch"
          >
            <option value="">
              {{
                !request.vehicleId
                  ? 'Сначала выберите ТС'
                  : driversLoading
                    ? 'Загружаем водителей…'
                    : 'Выберите водителя'
              }}
            </option>
            <option
              v-if="
                request.driverId &&
                !drivers.some((item) => item.id === request.driverId)
              "
              :value="request.driverId"
            >
              {{ request.driver || 'Выбранный водитель' }}
            </option>
            <option
              v-for="driver in drivers"
              :key="driver.id"
              :value="driver.id"
            >
              {{ contactLabel(driver) }}
            </option>
          </select>
          <small v-if="driversError" class="error-message">
            {{ driversError }}
          </small>
        </label>

      </div>

      <!-- СТО: справочная информация (адрес и контакты) -->
      <div class="form-grid station-row">
        <label v-if="!isCustomer && isAllowed('stationId')">
          СТО-партнёр
          <small v-if="request.stoStageOneTiming?.state === 'held'">Смену СТО сохраните отдельно: старый резерв сначала будет освобождён.</small>
          <select
            v-model="request.stationId"
            :disabled="!isAllowed('stationId')"
            @change="touch"
          >
            <option value="">Не выбрано</option>
            <option
              v-for="station in stations"
              :key="station.id"
              :value="station.id"
            >
              {{ station.name }}
            </option>
            <option
              v-if="
                request.stationId &&
                !stations.some((station) => station.id === request.stationId)
              "
              :value="request.stationId"
            >
              {{ request.station }}
            </option>
          </select>
        </label>

        <div v-if="request.stationId" class="station-reference" :class="{ full: !(!isCustomer && isAllowed('stationId')) }">
          <span class="station-reference__label">СТО-партнёр</span>
          <strong>{{ stationDetails.name || '—' }}</strong>
          <dl>
            <div>
              <dt>Фактический адрес</dt>
              <dd>{{ stationDetails.address || '—' }}</dd>
            </div>
            <div>
              <dt>Контакты</dt>
              <dd>
                {{ stationContacts || '—' }}
              </dd>
            </div>
            <div v-if="stationDetails.workday">
              <dt>Часы работы</dt>
              <dd>{{ stationDetails.workday }}</dd>
            </div>
          </dl>
        </div>
        <p v-else-if="!isCustomer && !isAllowed('stationId')" class="muted">СТО-партнёр не назначен.</p>
      </div>
    </div>

    <div v-show="activeTab === 'works'" id="zr-tab-works" class="zr-tab-panel" role="tabpanel">
      <!-- Рекомендации по ТС: документ хранится отдельно от ЗР -->
      <div
        v-if="openRecommendationItems"
        class="info-banner recommendation-banner"
        role="status"
      >
        <span>
          По ТС {{ request.plate || request.vin }} есть рекомендации
          {{ request.recommendations.map((doc) => doc.number).join(', ') }}:
          {{ openRecommendationItems }} поз. не выполнено.
        </span>
        <button type="button" class="ghost-btn" @click="$emit('recommendations')">
          Рекомендации
        </button>
      </div>

      <!-- Работы -->
      <section
        v-if="showRepairBlock || customerDraftWorks"
        class="repair-calculation-section"
      >
        <div class="section-title">
          <div>
            <h3>Работы</h3>
            <p v-if="customerDraftWorks">
              Укажите работы, которые нужно выполнить. Нормы времени и стоимость
              заполнит Управляющая компания.
            </p>
          </div>
        </div>

        <p v-if="managerReviewingStationChanges" class="info-banner repair-consensus-banner">
          <template v-if="estimateChangedSinceReview">
            УК скорректировала работы или запчасти. Согласуйте итоговую редакцию
            для Заказчика либо верните в СТО с обязательным комментарием.
          </template>
          <template v-else>
            СТО изменила работы или запчасти. Если УК согласна с текущей редакцией,
            финальная заявка будет направлена Заказчику, а СТО получит уведомление.
          </template>
        </p>

        <label v-if="user.role === 'manager'" class="labor-rate-selector">Тариф нормо/час
          <select v-model="request.laborRateType" :disabled="
              !request.permissions?.editableFields?.includes('laborRateType') ||
              busy
            "
            @change="laborRateChanged">
            <option value="general">Общий</option><option value="official">Официальный</option><option value="other">Прочий</option>
          </select>
        </label>

        <p v-if="stationReviewingManagerChanges" class="info-banner repair-consensus-banner">
          <template v-if="estimateChangedSinceReview">
            СТО повторно изменила работы или запчасти. Эта редакция будет повторно
            направлена на согласование в УК.
          </template>
          <template v-else>
            УК скорректировала работы или запчасти. Примите изменения либо внесите
            новую редакцию для повторного согласования.
          </template>
        </p>

        <p
          v-if="isCustomer && request.stage === 3 && !customerConfirmationAccepted"
          class="info-banner repair-consensus-banner"
        >
          Работы, запчасти и время визита согласованы УК и СТО. Подтвердите
          финальную заявку, чтобы СТО ожидала автомобиль.
        </p>

        <WorkChangePanel
          :request="request"
          :busy="busy"
          :dirty="dirty"
          :perform="perform"
        />

        <div
          v-if="canSelectWorks"
          class="work-bulk-actions"
          role="toolbar"
          aria-label="Действия с выбранными работами"
        >
          <span class="work-bulk-count">Выбрано: {{ selectedWorks.length }}</span>
          <button
            v-if="canWork"
            type="button"
            class="ghost-btn"
            :disabled="busy || !selectedWorks.length"
            @click="deleteSelectedWorks"
          >
            Удалить
          </button>
          <button
            v-if="canWork"
            type="button"
            class="ghost-btn"
            :disabled="busy || !selectedWorks.length"
            @click="copySelectedWorks"
          >
            Создать копию
          </button>
          <button
            v-if="canDefer"
            type="button"
            class="ghost-btn"
            :disabled="busy || !canMoveSelectedWorks"
            :title="dirty ? 'Изменения заявки будут сохранены перед переносом' : ''"
            @click="deferSelected('work')"
          >
            Переместить в Рекомендации
          </button>
        </div>

        <!-- Компактная таблица работ; все параметры строки — в карточке по двойному нажатию -->
        <div class="table-wrap excel-grid-wrap works-grid-wrap">
          <table class="excel-grid works-grid compact-works-grid" :class="{ 'customer-draft-grid': customerDraftWorks }">
            <colgroup>
              <col v-if="canSelectWorks" class="selection-col" />
              <col class="work-name-col" />
              <col v-if="!customerDraftWorks" class="work-norm-col" />
              <col v-if="!customerDraftWorks" class="work-rate-col" />
              <col class="work-qty-col" />
              <col v-if="!customerDraftWorks" class="work-amount-col" />
              <col v-if="showAgentDiscount && !customerDraftWorks" class="work-discount-col" />
              <col class="row-command-col" />
            </colgroup>
            <thead>
              <tr>
                <th v-if="canSelectWorks" class="selection-col">
                  <input
                    type="checkbox"
                    class="selection-checkbox"
                    :checked="allWorksSelected"
                    :disabled="busy || !selectableWorks.length"
                    aria-label="Выбрать все работы"
                    @change="toggleAllWorks($event.target.checked)"
                  />
                </th>
                <th class="work-name-column">Наименование работы</th>
                <th v-if="!customerDraftWorks" class="num-column">Норма времени, ч</th>
                <th v-if="!customerDraftWorks" class="num-column">Стоимость нормо/часа, ₽</th>
                <th class="num-column work-qty-column">Кратность</th>
                <th
                  v-if="showAgentDiscount && !customerDraftWorks"
                  class="num-column agent-discount-column"
                  title="Агентская скидка СТО из реквизитов СТО. В заявке не меняется, Заказчику не видна."
                >
                  Агентская скидка, ₽
                </th>
                <th v-if="!customerDraftWorks" class="num-column">Стоимость, ₽</th>
                <th class="row-command-column" />
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(work, index) in displayedWorks"
                :key="work.id || work._clientId || index"
                class="work-row"
                :class="lineChange('work', work) ? 'line-' + lineChange('work', work) : ''"
                title="Двойное нажатие — карточка работы"
                @dblclick="openWorkDialog(work, $event)"
              >
                <td v-if="canSelectWorks" class="selection-col">
                  <input
                    v-if="isWorkSelectable(work)"
                    type="checkbox"
                    class="selection-checkbox"
                    :checked="isWorkSelected(work)"
                    :disabled="busy"
                    aria-label="Выбрать работу"
                    @change="toggleWork(work, $event.target.checked)"
                  />
                </td>
                <td class="work-name-cell" :title="workTooltip(work)">
                  <WorkTypePicker
                    v-if="canWork"
                    v-model="work.workTypeId"
                    :name="work.name"
                    :options="references.workTypes"
                    :disabled="busy"
                    :create-label="customerDraftWorks ? '' : 'Добавить работу'"
                    @select="workTypeChanged(work, $event)"
                    @edit="workNameEdited(work, $event)"
                    @create="createWork(work, $event)"
                  />
                  <span v-else class="work-name-text">{{ work.name || '—' }}</span>
                  <small
                    v-if="workAttention(work)"
                    class="work-row-note"
                    :class="{ 'norm-selection-error': workAttention(work).error }"
                  >{{ workAttention(work).text }}</small>
                </td>

                <td v-if="!customerDraftWorks" class="num-cell">
                  <input
                    v-if="canWork"
                    v-model.number="work.normHours"
                    :title="String(work.normHours ?? '')"
                    type="number"
                    min="0.1"
                    step="0.1"
                    placeholder="—"
                    aria-label="Норма времени для этой заявки"
                    :disabled="busy || !work.workTypeId || work._normLoading"
                    @input="manualNormChanged(work)"
                  />
                  <span v-else>{{ work.normHours == null || work.normHours === '' ? '—' : formatHours(work.normHours) }}</span>
                </td>

                <td v-if="!customerDraftWorks" class="num-cell">
                  {{ workRate(work) == null ? '—' : money(workRate(work)) }}
                </td>

                <td class="num-cell">
                  <input
                    v-if="canWork"
                    v-model.number="work.qty"
                    :title="String(work.qty ?? '')"
                    type="number"
                    min="0.1"
                    step="0.1"
                    aria-label="Кратность"
                    :disabled="busy || !work.workTypeId"
                    @input="workQuantityChanged(work)"
                  />
                  <span v-else>{{ work.qty == null || work.qty === '' ? '—' : formatHours(work.qty) }}</span>
                </td>

                <td
                  v-if="showAgentDiscount && !customerDraftWorks"
                  class="num-cell agent-discount-cell"
                  :title="lineAgentPercent(work) == null ? '' : `${lineAgentPercent(work)}% из реквизитов СТО`"
                >
                  {{ workAgentDiscount(work) == null ? '—' : money(workAgentDiscount(work)) }}
                </td>

                <td v-if="!customerDraftWorks" class="num-cell">
                  {{ workNetAmount(work) == null ? '—' : money(workNetAmount(work)) }}
                </td>

                <td class="row-command-column">
                  <button
                    v-if="canWork && work !== placeholderWork"
                    type="button"
                    class="delete-row"
                    aria-label="Удалить работу"
                    :disabled="busy"
                    @click="removeWork(index)"
                  >
                    ×
                  </button>
                </td>
              </tr>
            </tbody>
            <tfoot v-if="!customerDraftWorks">
              <tr class="works-total-row">
                <td v-if="canSelectWorks" />
                <th scope="row">Итого по работам</th>
                <td class="num-cell">{{ formatHours(worksTotals.hours) }}</td>
                <td />
                <td />
                <td v-if="showAgentDiscount" class="num-cell">{{ money(worksTotals.discount) }}</td>
                <td class="num-cell">{{ money(worksTotals.amount) }}</td>
                <td />
              </tr>
            </tfoot>
          </table>
        </div>

        <div v-if="canWork" class="table-actions">
          <button
            v-if="canWork"
            type="button"
            class="grid-add-row"
            :disabled="busy || (request.laborHourRate == null && !customerDraftWorks) || !canAddWork"
            aria-label="Добавить строку работы"
            title="Добавить строку"
            @click="addWork"
          >
            ＋
          </button>

        </div>

        <PartsPanel
          :request="request"
          :customer-view="isCustomer"
          :station-agent-percent="stationAgentPercent"
          :suppliers="references.suppliers"
          :catalog-parts="references.parts"
          :part-units="references.partUnits"
          :busy="busy"
          :perform="perform"
          :can-create-catalog-part="
            (isManager || isStation) && request.permissions.canEditParts
          "
          @create-part="$emit('create-part', $event)"
          :selectable="canDefer"
          :show-change-notes="showChangeNotes"
          :can-change-in-work="canChangeInWork"
          :change-items="changeItems"
          v-model:selected-ids="selectedPartIds"
          @touch="touch"
        />
        <!-- Итого по ЗР: работы и запчасти -->
        <div v-if="!customerDraftWorks" class="table-actions repair-grand-total">
          <div class="total">
            <span>Итого работы и запчасти</span>
            <strong>{{ money(total(request)) }} ₽</strong>
            <small v-if="showAgentDiscount" class="agent-discount-total">
              в т.ч. агентская скидка СТО {{ money(agentDiscountTotals.discount) }} ₽ ·
              к оплате СТО {{ money(agentDiscountTotals.station) }} ₽
            </small>
          </div>
        </div>
        <div class="recommendation-actions">
          <button v-if="canDefer" class="ghost-btn" :disabled="busy || dirty || !selectedPartIds.length"
            @click="deferSelected('part')"
          >Добавить ЗЧ в рекомендации({{ selectedPartIds.length }})</button>
          <button v-if="request.recommendations?.length && !openRecommendationItems" class="ghost-btn" @click="$emit('recommendations')">Рекомендации ТС</button>
        </div>
      </section>

      <!-- Диагностика -->
      <section
        v-if="showRepairBlock"
        class="feature-card"
        :class="{ 'draft-disabled-section': isCustomer && request.stage === 0 }"
      >
        <h3>Заключение диагностики СТО <small class="muted">(необязательно)</small></h3>
        <FormAlert v-if="diagnosisError" class="error-message">{{ diagnosisError }}</FormAlert>

        <article
          v-for="report in request.diagnosticReports"
          :key="report.id"
          class="diagnostic-entry"
        >
          <small>
            {{ formatDateTime(report.createdAt) }} · {{ report.mileage }} км
          </small>
          <p>{{ report.conclusion }}</p>
        </article>

        <p v-if="!request.diagnosticReports.length" class="muted">
          Заключение пока не сохранено.
        </p>

        <form v-if="canDiagnose" @submit.prevent="saveDiagnosis">
          <label>
            Результат диагностики
            <textarea v-model="conclusion" required :disabled="busy" />
          </label>

          <button class="primary-btn" :disabled="busy">
            Сохранить заключение
          </button>

        </form>
      </section>
    </div>

    <div v-show="activeTab === 'acts'" id="zr-tab-acts" class="zr-tab-panel" role="tabpanel">
      <!-- Приём ТС от Заказчика на СТО (APP-…/1) -->
      <AcceptanceActPanel
        :request="request"
        :busy="busy"
        :perform="perform"
      />

      <!-- Приём ТС от СТО на Заказчика (APP-…/2) -->
      <ClosingPanel
        v-if="request.closing?.transferAct"
        :request="request"
        :busy="busy"
        :perform="perform"
        part="act"
      />
      <section v-else class="feature-card handover-block">
        <div class="handover-head">
          <div>
            <h3>Приём ТС от СТО на Заказчика</h3>
            <small>Лист приёма-передачи ТС</small>
          </div>
          <span class="handover-state muted-state">Этап «ТС готово к выдаче Заказчику»</span>
        </div>
        <p class="muted handover-note">
          Лист сформируется автоматически, когда СТО завершит работы и ЗР перейдёт
          на этап «ТС готово к выдаче Заказчику».
        </p>
      </section>
    </div>

    <div v-show="activeTab === 'documents'" id="zr-tab-documents" class="zr-tab-panel" role="tabpanel">
      <ClosingPanel
        :request="request"
        :busy="busy"
        :perform="perform"
        part="documents"
      />
      <p v-if="!hasClosingDocuments" class="muted zr-tab-empty">
        Закрывающие документы формируются после выдачи ТС.
      </p>
    </div>

    <div v-show="activeTab === 'media'" id="zr-tab-media" class="zr-tab-panel" role="tabpanel">
      <!-- Вложения -->
      <div class="section-title">
        <h3>Фото, видео и документы</h3>
      </div>
      <AttachmentPanel
        :request="request"
        :busy="busy"
        :perform="perform"
        optional
        hide-title
      />
    </div>

    <div v-show="activeTab === 'payments'" id="zr-tab-payments" class="zr-tab-panel" role="tabpanel">
      <ClosingPanel
        :request="request"
        :busy="busy"
        :perform="perform"
        part="payments"
      />
      <p v-if="!hasInvoices" class="muted zr-tab-empty">
        Счета по заявке ещё не выставлены.
      </p>
    </div>

    <div v-show="activeTab === 'history'" id="zr-tab-history" class="zr-tab-panel" role="tabpanel">
      <VehicleHistory
        v-if="historyVisited && request.vehicleId"
        :vehicle-id="request.vehicleId"
        embedded
      />
      <p v-else-if="!request.vehicleId" class="muted zr-tab-empty">
        Выберите автомобиль, чтобы увидеть историю ТО и работ.
      </p>
    </div>

    <label v-if="isStation" class="feature-card route-comment-field">
      <span>Комментарий (необязательно)
      </span>
      <textarea v-model="request.routeComment" :disabled="
          busy || !request.permissions.editableFields.includes('routeComment')
        "
        @input="touch" />
    </label>
    <!-- Переход -->
    <div
      v-if="!customerConfirmationAccepted"
      class="route-action"
      :class="{ 'route-action-compact': isManager || isCustomer }"
    >
      <div class="route-save-state">
        <div class="route-save-message">
          <strong v-if="stoTimeProcessing" class="unsaved-label sto-reservation-footer"><span class="sto-reservation-spinner" aria-hidden="true"></span> Ожидается ответ СТО</strong>
          <strong v-else-if="stoTimeFenced" class="unsaved-label">Ожидается сверка с СТО</strong>
          <strong v-else-if="dirty" class="unsaved-label">
            Изменения не сохранены
          </strong>
          <span v-else class="saved-label">Изменения сохранены</span>
        </div>
        <div class="route-save-buttons">
          <button
            type="button"
            class="office-action ghost-btn"
            :disabled="busy || stoTimeFenced || !dirty"
            @click="$emit('save')"
           title="Сохранить" aria-label="Сохранить"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h12l4 4v14H3V3h2z M7 3v7h10V3 M7 21v-7h10v7" /></svg></button>
          <button
            type="button"
            class="office-action ghost-btn"
            :disabled="busy || stoTimeFenced"
            @click="$emit('save-and-exit')"
           title="Сохранить и выйти" aria-label="Сохранить и выйти"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 3h11v6H7V3 M3 3v18h11 M15 12h7m-3-3 3 3-3 3" /></svg></button>
          <button
            type="button"
            class="office-action ghost-btn request-chat-button"
            :disabled="chatBusy"
            @click="$emit('chat')"
           :title="chatCreated ? 'Открыть чат' : 'Создать чат'" :aria-label="chatCreated ? 'Открыть чат' : 'Создать чат'"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 4h18v13H9l-6 4V4 M7 8h10 M7 12h7" /></svg><b v-if="chatUnread" class="request-chat-count">{{ chatUnread }}</b></button>
<button
            v-if="isStation"
            class="office-action ghost-btn danger-btn"
            :disabled="busy || stoTimeFenced || dirty || !canStationDecide"
            @click="openStationDecision(STATION_DECLINE)"
           title="Отказаться от выполнения" aria-label="Отказаться от выполнения"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18 M6 6l12 12" /></svg></button>
<button
            v-if="isStation"
            class="office-action ghost-btn"
            :disabled="busy || stoTimeFenced || dirty || !canStationDecide"
            @click="openStationDecision(STATION_RESCHEDULE)"
           title="Предложить другое время" aria-label="Предложить другое время"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18 M12 7v5l4 2" /></svg></button>
        </div>
      </div>

      <div>
        <span class="action-label">
          {{
            canStationDecide
              ? estimateChangedSinceReview || stationReviewingManagerChanges
                ? 'Согласование работ и запчастей'
                : 'Решение по времени': canCustomerSlotDecide ? 'Финальное согласование' : 'Следующий этап'}}
        </span>
        <strong v-if="canStationDecide">
          {{ stationDecisionPrompt }}
        </strong>
        <strong v-else-if="canCustomerSlotDecide">
          Подтвердите финальную заявку или предложите другую дату
        </strong>
        <strong v-else>{{ routeActionTitle }}</strong>
        <small v-if="dirty">Сначала сохраните внесённые изменения</small>
        <small v-else-if="routingBusy">Проверяется доступность СТО…</small>
        <small v-else-if="stageOneNeedsHold">При передаче заявки время резервируется автоматически.</small>
        <small v-else-if="advanceBlockedByWorkChange" class="error-message">
          {{ ADVANCE_BLOCKED_HINT }}
        </small>
        <small v-else-if="advanceBlockedByNoWorks" class="error-message">
          {{ NO_WORKS_HINT }}
        </small>
        <small v-else-if="canStationDecide">
          Комментарий к решению необязателен
        </small>
        <small v-else-if="canCustomerSlotDecide">
          При согласии заявка перейдёт в «Ожидание ТС на СТО»; иное время вернётся в УК
        </small>
        <small v-else-if="isStation && request.stage === 4 && request.permissions.canReturn">
          Загрузите подписанный лист приёма-передачи на вкладке «Акты приёма-передачи» и нажмите «Далее по маршруту»
          или верните заявку Заказчику на согласование (комментарий обязателен)
        </small>
        <small v-else-if="isStation && request.stage === 6">
          Загрузите подписанный лист в блок «Приём ТС от СТО на Заказчика» и подтвердите сверку с доверенностью
        </small>
        <small v-else-if="isStation">
          Комментарий обязателен; фото и видео можно приложить отдельно
        </small>
        <small v-else-if="!isCustomer && !isManager">
          Комментарий и фото/видео сохраняются вместе с решением
        </small>
      </div>

      <div class="action-buttons">
        <template v-if="canStationDecide">
          <button
            class="office-action primary-btn"
            :title="stationConfirmLabel" :aria-label="stationConfirmLabel"
            :disabled="busy || stoTimeFenced || dirty"
            @click="openStationDecision(STATION_CONFIRM)"
          >
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h16m-6-6 6 6-6 6" /></svg>
          </button>
        </template>

        <template v-else-if="canCustomerSlotDecide">
          <button
            class="office-action ghost-btn"
            title="Выбрать иную дату и время" aria-label="Выбрать иную дату и время"
            :disabled="busy || stoTimeFenced || dirty"
            @click="customerSlotDialog = true"
          >
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5h16v16H4V5 M8 3v4 M16 3v4 M4 10h16 M8 14h3 M14 14h2 M8 18h3" /></svg>
          </button>

          <button
            class="office-action primary-btn"
            :title="advanceBlockedByNoWorks ? NO_WORKS_HINT : 'Подтвердить финальную заявку'"
            aria-label="Подтвердить финальную заявку"
            :disabled="busy || stoTimeFenced || dirty || advanceBlockedByNoWorks"
            @click="acceptStationSlot"
          >
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h16m-6-6 6 6-6 6" /></svg>
          </button>
        </template>

        <button
          v-if="
            !canStationDecide &&
            !canCustomerSlotDecide &&
            request.permissions.canReturn
          "
          class="office-action ghost-btn"
          :title="returnActionTitle"
          :aria-label="returnActionTitle"
          :disabled="busy || stoTimeFenced || dirty"
          @click="openReturn"
        >
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12H4m6-6-6 6 6 6" /></svg>
        </button>

        <button
          v-if="
            !canStationDecide &&
            !canCustomerSlotDecide &&
            (request.permissions.canAdvance || advanceBlockedByWorkChange)
          "
          class="office-action primary-btn"
          :title="
            advanceBlockedByWorkChange
              ? ADVANCE_BLOCKED_HINT
              : advanceBlockedByNoWorks
                ? NO_WORKS_HINT
                : managerReviewingStationChanges
                ? routeActionTitle
                : 'Далее по маршруту'
          "
          :aria-label="
            managerReviewingStationChanges
              ? routeActionTitle
              : 'Далее по маршруту'
          "
          :disabled="busy || stoTimeFenced || dirty || stageOneBlocked || routingBusy || advanceBlockedByWorkChange || advanceBlockedByNoWorks || stoProductionBlocked"
          @click="openNext"
        >
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h16m-6-6 6 6-6 6" /></svg>
        </button>
      </div>
    </div>

    <dialog v-if="routingPreview && !stoTimeFenced" open class="action-dialog">
      <h3>{{ routingInspection ? 'Возможности и свободное время СТО' : exactRoutingOption(routingPreview) ? 'Ремонт займёт несколько дней' : 'Желаемое время недоступно' }}</h3>
      <div v-if="routingPreview.capabilities">
        <p>Рабочее время: {{ workdayTime(routingPreview.capabilities.dayStart) }}–{{ workdayTime(routingPreview.capabilities.dayEnd) }}</p>
        <ul>
          <li v-for="post in routingPreview.capabilities.posts" :key="post.id">
            {{ post.name }} — {{ post.groups.join(', ') || 'Нет настроенных работ' }}
          </li>
        </ul>
        <p v-if="routingPreview.capabilities.truncated">Список возможностей неполный.</p>
      </div>
      <p v-else-if="routingInspection">Перечень возможностей СТО пока недоступен.</p>
      <p v-if="!routingPreview.routes.length">Нет свободных вариантов на ближайший 31 день. Измените желаемую дату визита.</p>
      <p v-else-if="routingInspection">Доступные варианты по текущему составу работ. Просмотр не создаёт резерв.</p>
      <p v-else>Выберите время. Если работа продолжается на следующий день, пост остаётся за автомобилем и ночью. Заявка будет передана после подтверждения резерва.</p>
      <div v-for="route in routingPreview.routes" :key="route.selectionKey">
        <p v-if="routingInspection">{{ formatStoTime(route.start, routingPreview.utcOffset) }} — {{ formatStoTime(route.end, routingPreview.utcOffset) }} {{ route.postNames?.join(', ') }}</p>
        <button v-else type="button" class="ghost-btn" :disabled="busy || dirty || routingBusy"
          @click="submitRoutingOption(routingPreview, route.selectionKey)">
          {{ formatStoTime(route.start, routingPreview.utcOffset) }} — {{ formatStoTime(route.end, routingPreview.utcOffset) }}
        </button>
      </div>
      <button type="button" class="ghost-btn" @click="routingPreview = null">Отмена</button>
    </dialog>
    <WorkLineDialog
      v-if="dialogWork"
      :work="dialogWork"
      :position="dialogWorkPosition"
      :work-types="references.workTypes"
      :editable="canWork"
      :customer-draft="customerDraftWorks"
      :busy="busy"
      :hourly-rate="workRate(dialogWork)"
      :amount="workAmount(dialogWork)"
      :show-agent-discount="showAgentDiscount"
      :agent-percent="lineAgentPercent(dialogWork)"
      :agent-discount="workAgentDiscount(dialogWork)"
      :show-change-notes="showChangeNotes"
      :can-change-in-work="canChangeInWork && dialogWork !== placeholderWork"
      :change="lineChange('work', dialogWork)"
      :scope-text="dialogWork.normSelectionScope ? scopeLabel(dialogWork.normSelectionScope) : ''"
      @select="workTypeChanged(dialogWork, $event)"
      @edit="workNameEdited(dialogWork, $event)"
      @create="createWork(dialogWork, $event)"
      @norm="manualNormChanged(dialogWork)"
      @qty="workQuantityChanged(dialogWork)"
      @touch="touch"
      @close="dialogWork = null"
    />

    <dialog v-if="declinedStationDialog && !stoTimeFenced" open class="action-dialog repeat-station-dialog">
      <p>Выбранное СТО ранее отказалось от выполнения этой заявки. Направить заявку повторно?</p>
      <div class="action-buttons">
        <button type="button" class="primary-btn" :disabled="busy" @click="
            openNext(true);
            declinedStationDialog = false;
          "
        >Продолжить</button>
        <button type="button" class="ghost-btn" @click="declinedStationDialog = false">Вернуть</button>
      </div>
    </dialog>
    <!-- Диалог перехода -->
    <TransitionDialog
      v-if="transitionAction && !stoTimeFenced"
      :request="request"
      :action="transitionAction"
      :busy="busy"
      :perform="perform"
      :optional-decision="
        (isCustomer && request.stage === 0) ||
        (isStation && request.stage === 6) ||
        (isStation && request.stage === 4 && transitionAction !== TRANSITION_RETURN) ||
        (isManager &&
          !(
            managerReviewingStationChanges &&
            transitionAction === TRANSITION_RETURN
          ))
      "
      :hide-attachments="isManager || isStation"
      @close="closeTransition"
    />

    <StationDecisionDialog
      v-if="stationDecision && !stoTimeFenced"
      :request="request"
      :decision="stationDecision"
      :busy="busy"
      :perform="perform"
      @close="closeStationDecision"
    />

    <CustomerSlotDecisionDialog
      v-if="customerSlotDialog && !stoTimeFenced"
      :request="request"
      :busy="busy"
      :perform="perform"
      @close="customerSlotDialog = false"
    />
  </section>
</template>

<style scoped>
.sto-reservation-spinner {
  display: inline-block;
  flex: 0 0 16px;
  width: 16px;
  height: 16px;
  border: 2px solid currentColor;
  border-right-color: transparent;
  border-radius: 50%;
  animation: sto-reservation-spin 0.8s linear infinite;
}
.sto-reservation-footer {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}
.sto-reservation-complete {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 8px;
  padding: 10px 12px;
  border: 1px solid #86b69b;
  border-left: 4px solid #27814d;
  border-radius: 6px;
  background: #e8f5ec;
  color: #14532d;
}
@keyframes sto-reservation-spin {
  to { transform: rotate(360deg); }
}
@media (prefers-reduced-motion: reduce) {
  .sto-reservation-spinner { animation: none; }
}
</style>
