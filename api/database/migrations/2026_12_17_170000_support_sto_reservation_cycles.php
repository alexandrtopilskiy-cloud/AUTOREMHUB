<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Keep the original binding and journal for every released cycle.
        // NULL remote state is live too: its initial command may have committed.
        DB::statement('CREATE UNIQUE INDEX sto_res_one_live_request ON sto_request_reservations (repair_request_id) WHERE remote_state IS DISTINCT FROM \'RELEASED\'');
        DB::statement('CREATE INDEX sto_res_request_history_idx ON sto_request_reservations (repair_request_id, id DESC)');
        DB::statement('ALTER TABLE sto_request_reservations ADD CONSTRAINT sto_res_binding_request_unique UNIQUE (id, repair_request_id)');

        DB::statement('ALTER TABLE sto_reservation_outbox ADD COLUMN repair_request_id BIGINT');
        DB::statement('UPDATE sto_reservation_outbox AS c SET repair_request_id = b.repair_request_id FROM sto_request_reservations AS b WHERE c.binding_id = b.id');
        DB::statement('ALTER TABLE sto_reservation_outbox ALTER COLUMN repair_request_id SET NOT NULL');
        DB::statement('ALTER TABLE sto_reservation_outbox ADD CONSTRAINT sto_cmd_request_binding_fk FOREIGN KEY (binding_id, repair_request_id) REFERENCES sto_request_reservations (id, repair_request_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE sto_reservation_outbox ADD CONSTRAINT sto_cmd_request_revision_unique UNIQUE (repair_request_id, revision)');
        DB::statement("CREATE UNIQUE INDEX sto_cmd_one_unresolved_request ON sto_reservation_outbox (repair_request_id) WHERE status <> 'delivered'");
        DB::statement('ALTER TABLE sto_request_reservations DROP CONSTRAINT sto_request_reservations_repair_request_id_unique');
    }

    public function down(): void
    {
        // The old schema cannot express multiple cycles. Fail the rollback
        // rather than deleting historical reservations or commands.
        DB::statement('ALTER TABLE sto_request_reservations ADD CONSTRAINT sto_request_reservations_repair_request_id_unique UNIQUE (repair_request_id)');
        DB::statement('DROP INDEX sto_cmd_one_unresolved_request');
        DB::statement('ALTER TABLE sto_reservation_outbox DROP CONSTRAINT sto_cmd_request_revision_unique');
        DB::statement('ALTER TABLE sto_reservation_outbox DROP CONSTRAINT sto_cmd_request_binding_fk');
        DB::statement('ALTER TABLE sto_reservation_outbox DROP COLUMN repair_request_id');
        DB::statement('ALTER TABLE sto_request_reservations DROP CONSTRAINT sto_res_binding_request_unique');
        DB::statement('DROP INDEX sto_res_request_history_idx');
        DB::statement('DROP INDEX sto_res_one_live_request');
    }
};
