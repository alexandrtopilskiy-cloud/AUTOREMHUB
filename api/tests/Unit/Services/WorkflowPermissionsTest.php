<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\RepairStage;
use App\Enums\UserRole;
use App\Models\RepairRequest;
use App\Services\Workflow;
use PHPUnit\Framework\TestCase;
use App\DTO\UserDto;

final class WorkflowPermissionsTest extends TestCase
{
    private const ROLES = [
        UserRole::Customer,
        UserRole::Manager,
        UserRole::Station,
    ];

    public function test_workflow_uses_the_agreed_operational_statuses(): void
    {
        $this->assertSame([
            'Черновик',
            'Маршрутизация УК',
            'Согласование СТО',
            'Согласование Заказчика',
            'Ожидание ТС на СТО',
            'В работе',
            'ТС готово к выдаче Заказчику',
            'Выдан. Подготовка документов',
            'Подтверждение оплаты Заказчика',
            'Оплата в СТО',
            'Заявка на ремонт закрыта',
            'Не выполнена',
        ], Workflow::STAGES);
        $this->assertCount(count(Workflow::STAGES), Workflow::OWNERS);
    }

    public function test_only_stage_owner_can_edit(): void
    {
        foreach (Workflow::OWNERS as $stage => $owner) {
            foreach (self::ROLES as $role) {
                $fields = $this->permissions($stage, $role)['editableFields'];

                if (
                    $owner !== $role->value
                    || in_array($stage, [
                        RepairStage::CustomerApproval->value,
                        RepairStage::WaitingVehicle->value,
                        RepairStage::Closed->value,
                    ], true)
                ) {
                    $this->assertSame([], $fields);
                }
            }
        }
    }

    public function test_special_decision_permissions_match_new_route(): void
    {
        $this->assertTrue(
            $this->permissions(
                RepairStage::StationApproval->value,
                UserRole::Station,
            )['canStationDecide'],
        );
        $this->assertTrue(
            $this->permissions(
                RepairStage::CustomerApproval->value,
                UserRole::Customer,
            )['canCustomerSlotDecide'],
        );
        $this->assertTrue(
            $this->permissions(
                RepairStage::WaitingVehicle->value,
                UserRole::Station,
            )['canAcceptVehicle'],
        );
        $this->assertFalse(
            $this->permissions(
                RepairStage::WaitingVehicle->value,
                UserRole::Manager,
            )['canAcceptVehicle'],
        );
    }

    public function test_station_can_return_request_while_waiting_vehicle(): void
    {
        $this->assertTrue(
            $this->permissions(
                RepairStage::WaitingVehicle->value,
                UserRole::Station,
            )['canReturn'],
        );
        // «Далее по маршруту» доступна: переход проверяет лист приёма-передачи.
        $this->assertTrue(
            $this->permissions(
                RepairStage::WaitingVehicle->value,
                UserRole::Station,
            )['canAdvance'],
        );
        foreach ([UserRole::Manager, UserRole::Customer] as $role) {
            $this->assertFalse(
                $this->permissions(RepairStage::WaitingVehicle->value, $role)['canReturn'],
            );
        }
    }

    public function test_manager_and_station_can_edit_estimate_in_their_approval_stages(): void
    {
        $this->assertTrue(
            $this->permissions(
                RepairStage::ManagerRouting->value,
                UserRole::Manager,
            )['canEditParts'],
        );
        $this->assertTrue(
            $this->permissions(
                RepairStage::StationApproval->value,
                UserRole::Station,
            )['canEditParts'],
        );
        $this->assertContains(
            'works',
            $this->permissions(
                RepairStage::StationApproval->value,
                UserRole::Station,
            )['editableFields'],
        );
    }

    public function test_station_manages_repair_only_after_acceptance(): void
    {
        $permissions = $this->permissions(
            RepairStage::RepairInProgress->value,
            UserRole::Station,
        );

        $this->assertTrue($permissions['canDiagnose']);
        $this->assertTrue($permissions['canManageParts']);
        $this->assertTrue($permissions['canAdvance']);
        $this->assertFalse($permissions['canReturn']);
    }

    public function test_station_moves_waiting_vehicle_to_work_by_next(): void
    {
        $permissions = $this->permissions(
            RepairStage::WaitingVehicle->value,
            UserRole::Station,
        );

        // Лист приёма-передачи прикрепляется отдельно, этап меняет «Далее по маршруту».
        $this->assertTrue($permissions['canAcceptVehicle']);
        $this->assertTrue($permissions['canAdvance']);
        $this->assertTrue($permissions['canReturn']);
    }

    public function test_closed_request_has_no_route_action(): void
    {
        foreach ([RepairStage::Closed, RepairStage::NotPerformed] as $stage) {
            foreach (self::ROLES as $role) {
                $permissions = $this->permissions($stage->value, $role);

                $this->assertFalse($permissions['canAdvance']);
                $this->assertFalse($permissions['canReturn']);
                $this->assertFalse($permissions['canGenerateDocuments']);
                $this->assertFalse($permissions['canMarkCustomerPayment']);
                $this->assertFalse($permissions['canMarkStationPayment']);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function permissions(int $stage, UserRole $role): array
    {
        $request = new RepairRequest();
        $request->stage = RepairStage::from($stage);
        $request->created_by = 999;

        $dto = new UserDto(
            userId: 1,
            tenantId: 1,
            organizationId: 1,
            role: $role,
            organizationName: 'test',
            fullName: 'Иван Иванович Иванов',
            phone: null,
            displayName: 'Test Organization',
        );

        return Workflow::permissions($request, $dto);
    }
}
