<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\DTO\AcceptVehicleDto;
use App\DTO\CustomerSlotDecisionDto;
use App\DTO\StationDecisionDto;
use App\DTO\TransitionDto;
use App\DTO\UpdateRepairRequestDto;
use App\DTO\UserDto;
use App\Enums\TransitionAction;
use App\Http\Requests\AcceptVehicleRequest;
use App\Http\Requests\CustomerSlotDecisionRequest;
use App\Http\Requests\DestroyDraftsRequest;
use App\Http\Requests\StationDecisionRequest;
use App\Http\Requests\TransitionRequest;
use App\Http\Requests\UpdateRepairRequestRequest;
use App\Http\Resources\RepairRequestCollection;
use App\Http\Resources\RepairRequestHistoryResource;
use App\Http\Resources\RepairRequestListResource;
use App\Http\Resources\RepairRequestResource;
use App\Http\Resources\WorkOrderResource;
use App\Models\RepairRequest;
use App\Services\RepairRequestService;
use App\Services\RequestRegistryService;
use App\Services\StoReservationOutbox;
use App\Support\ApiPresenter;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RepairRequestController
{
    use AuthorizesRequests;

    public function __construct(
        private readonly RepairRequestService $service,
        private readonly ApiPresenter $apiPresenter,
    ) {}

    /**
     * Реестр ЗР по страницам (лёгкие строки + счётчики меню) или, с `ids`,
     * полные ЗР по списку идентификаторов — для фонового обновления
     * открытых вкладок.
     */
    public function index(Request $request, RequestRegistryService $registry): JsonResponse|RepairRequestCollection
    {
        $this->authorize('viewAny', RepairRequest::class);

        $validated = $request->validate([
            'ids'      => ['sometimes', 'nullable', 'string', 'max:4000'],
            'page'     => ['sometimes', 'integer', 'min:1'],
            'perPage'  => ['sometimes', 'integer', 'min:1', 'max:' . RequestRegistryService::MAX_PER_PAGE],
            'scope'    => ['sometimes', 'in:all,action'],
            'document' => ['sometimes', 'nullable', 'string', 'max:200'],
            'vehicle'  => ['sometimes', 'nullable', 'string', 'max:200'],
            'status'   => ['sometimes', 'nullable', 'string', 'max:200'],
            'amount'   => ['sometimes', 'nullable', 'string', 'max:50'],
        ]);

        $user = $request->user();
        $dto = UserDto::fromUserModel($user);

        if (array_key_exists('ids', $validated)) {
            $ids = array_slice(array_values(array_filter(
                explode(',', (string) $validated['ids']),
                static fn (string $id): bool => preg_match('/^[0-9a-f-]{36}$/i', $id) === 1,
            )), 0, 50);
            $requests = $ids === []
                ? collect()
                : RepairRequest::forUser($dto)->whereIn('uuid', $ids)->latest('id')->get();
            $this->apiPresenter->preloadRecommendations($requests, $dto);

            return new RepairRequestCollection($requests);
        }

        $page = $registry->page(
            $dto,
            (string) ($validated['scope'] ?? 'all'),
            array_intersect_key($validated, array_flip(['document', 'vehicle', 'status', 'amount'])),
            (int) ($validated['page'] ?? 1),
            (int) ($validated['perPage'] ?? RequestRegistryService::DEFAULT_PER_PAGE),
        );

        return response()->json([
            'requests' => RepairRequestListResource::collection($page->getCollection())->resolve($request),
            'meta'     => [
                'page'     => $page->currentPage(),
                'perPage'  => $page->perPage(),
                'total'    => $page->total(),
                'lastPage' => $page->lastPage(),
            ],
            'counts'   => $registry->counts($dto),
        ]);
    }

    public function show(Request $request, string $id): RepairRequestResource
    {
        $dto = UserDto::fromUserModel($request->user());
        $document = RepairRequest::resolveFor($dto, $id);
        $this->authorize('view', $document);

        return new RepairRequestResource($document);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $userDto = UserDto::fromUserModel($user);

        $this->authorize('create', RepairRequest::class);
        $document = $this->service->create($userDto);

        return (new RepairRequestResource($document))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateRepairRequestRequest $request, string $id): RepairRequestResource|JsonResponse
    {
        $userDto = UserDto::fromUserModel($request->user());
        $document = RepairRequest::resolveFor(dto: $userDto, key: $id);
        $this->authorize('update', $document);

        $dto = UpdateRepairRequestDto::fromRequest($request, $id);
        $document = $this->service->update(user: $request->user(), dto: $dto);

        return $this->transitionResponse($document);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $dto = UserDto::fromUserModel($request->user());
        $document = RepairRequest::resolveFor($dto, $id);
        $this->authorize('delete', $document);

        $deleted = $this->service->deleteDrafts(user: $request->user(), ids:[$document->uuid]);

        return response()->json(['deletedIds' => $deleted]);
    }

    public function destroyDrafts(DestroyDraftsRequest $request): JsonResponse
    {
        return response()->json([
            'deletedIds' => $this->service->deleteDrafts(
                $request->user(),
                $request->validated('ids')
            ),
        ]);
    }

    public function next(TransitionRequest $request, string $id): RepairRequestResource|JsonResponse
    {
        return $this->transition($request, $id, TransitionAction::Next);
    }

    public function returnBack(TransitionRequest $request, string $id): RepairRequestResource|JsonResponse
    {
        return $this->transition($request, $id, TransitionAction::Return);
    }

    private function transition(TransitionRequest $request, string $id, TransitionAction $action): RepairRequestResource|JsonResponse
    {
        $dto = TransitionDto::fromRequest($request, $id, $action);
        $document = $this->service->transition($request->user(), $dto);

        return $this->transitionResponse($document);
    }

    public function stationDecision(StationDecisionRequest $request, string $id): RepairRequestResource
    {
        $dto = StationDecisionDto::fromRequest($request, $id);
        $document = $this->service->stationDecision($request->user(), $dto);

        return new RepairRequestResource($document);
    }

    public function customerSlotDecision(CustomerSlotDecisionRequest $request, string $id): RepairRequestResource|JsonResponse
    {
        $dto = CustomerSlotDecisionDto::fromRequest($request, $id);
        $document = $this->service->customerSlotDecision($request->user(), $dto);

        return $this->transitionResponse($document);
    }

    private function transitionResponse(RepairRequest $document): RepairRequestResource|JsonResponse
    {
        $resource = new RepairRequestResource($document);
        $intent = app(StoReservationOutbox::class)->terminalTransitionSnapshot($document);

        return $intent !== null && $intent['revision'] === $document->revision
            ? $resource->response()->setStatusCode(202)
            : $resource;
    }

    public function acceptVehicle(AcceptVehicleRequest $request, string $id): RepairRequestResource
    {
        $dto = AcceptVehicleDto::fromRequest($request, $id);
        $document = $this->service->acceptVehicle($request->user(), $dto);

        return new RepairRequestResource($document);
    }

    /** «Принять ЗЧ от УК» (СТО, этап «Ожидание ТС на СТО»). */
    public function acceptManagerParts(Request $request, string $id): RepairRequestResource
    {
        \App\Support\ApiInput::only($request, ['revision']);

        return new RepairRequestResource(
            $this->service->acceptManagerParts($request->user(), $id, \App\Support\ApiInput::revision($request)),
        );
    }

    public function history(Request $request, string $id): RepairRequestHistoryResource
    {
        $dto = UserDto::fromUserModel($request->user());
        $document = RepairRequest::resolveFor($dto, $id);
        $this->authorize('view', $document);

        return new RepairRequestHistoryResource($document);
    }

    public function workOrder(Request $request, string $id): WorkOrderResource
    {
        $dto = UserDto::fromUserModel($request->user());
        $document = RepairRequest::resolveFor($dto, $id);
        $this->authorize('view', $document);

        return new WorkOrderResource($document);
    }
}
