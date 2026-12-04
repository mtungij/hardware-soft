<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Recovery must run while stock ledger writers are stopped.
        if (Schema::hasTable('stock_projection_states')) {
            DB::table('stock_projection_states')
                ->where('name', 'stock_balances')
                ->update([
                    'is_ready' => false,
                    'verified_at' => null,
                    'updated_at' => now(),
                ]);
        }

        // Remove only derived projection artifacts left by a failed migration.
        DB::unprepared('DROP TRIGGER IF EXISTS sb_after_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS sb_after_update');
        DB::unprepared('DROP TRIGGER IF EXISTS sb_after_delete');

        Schema::dropIfExists('stock_balances');

        Schema::create('stock_balances', function (Blueprint $table): void {
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('stock_location_id');
            $table->unsignedBigInteger('product_id');

            $table->decimal('signed_quantity', 30, 4)->default(0);
            $table->decimal('incoming_quantity', 30, 4)->default(0);
            $table->decimal('incoming_value', 40, 10)->default(0);
            $table->decimal('acquisition_quantity', 30, 4)->default(0);
            $table->decimal('acquisition_value', 40, 10)->default(0);
            $table->bigInteger('movement_count')->default(0);

            $table->timestamp('updated_at')
                ->useCurrent()
                ->useCurrentOnUpdate();

            $table->primary([
                'company_id',
                'branch_id',
                'stock_location_id',
                'product_id',
            ]);

            $table->index([
                'company_id',
                'stock_location_id',
                'product_id',
            ], 'sb_company_location_product');
        });

        DB::unprepared(<<<'SQL'
CREATE TRIGGER sb_after_insert
AFTER INSERT ON stock_movements
FOR EACH ROW
BEGIN
    
    IF NEW.company_id IS NOT NULL THEN
        INSERT INTO stock_balances (company_id, branch_id, stock_location_id, product_id, signed_quantity, incoming_quantity, incoming_value, acquisition_quantity, acquisition_value, movement_count)
        VALUES (NEW.company_id, NEW.branch_id, NEW.stock_location_id, NEW.product_id, (1) * (CASE
            WHEN NEW.quantity_in <> 0
              OR NEW.quantity_out <> 0
            THEN NEW.quantity_in - NEW.quantity_out
            WHEN NEW.movement_type IN ('sale_out', 'internal_sale_out', 'transfer_out', 'transfer_cancel_out', 'adjustment_out', 'damage_out', 'purchase_receipt_reversal', 'production_consumption', 'curing_release_out', 'curing_damage')
            THEN -NEW.quantity
            ELSE NEW.quantity
        END), (1) * (CASE
            WHEN NEW.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
              AND NEW.unit_cost IS NOT NULL
            THEN NEW.quantity ELSE 0
        END), (1) * (CASE
            WHEN NEW.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN NEW.quantity * COALESCE(NEW.unit_cost, 0)
            ELSE 0
        END), (1) * (CASE
            WHEN NEW.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN NEW.quantity ELSE 0
        END), (1) * (CASE
            WHEN NEW.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN NEW.quantity * COALESCE(
                NEW.location_acquisition_unit_cost,
                NEW.unit_cost,
                0
            )
            ELSE 0
        END), (1) * (1)) AS delta
        ON DUPLICATE KEY UPDATE
        signed_quantity = stock_balances.signed_quantity + delta.signed_quantity,
incoming_quantity = stock_balances.incoming_quantity + delta.incoming_quantity,
incoming_value = stock_balances.incoming_value + delta.incoming_value,
acquisition_quantity = stock_balances.acquisition_quantity + delta.acquisition_quantity,
acquisition_value = stock_balances.acquisition_value + delta.acquisition_value,
movement_count = stock_balances.movement_count + delta.movement_count;

        DELETE FROM stock_balances
        WHERE company_id = NEW.company_id AND branch_id = NEW.branch_id AND stock_location_id = NEW.stock_location_id AND product_id = NEW.product_id
        AND movement_count = 0;
    END IF;
    
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER sb_after_update
AFTER UPDATE ON stock_movements
FOR EACH ROW
BEGIN
    
    IF OLD.company_id IS NOT NULL THEN

        IF NOT EXISTS (
            SELECT 1
            FROM stock_balances
            WHERE company_id = OLD.company_id
              AND branch_id = OLD.branch_id
              AND stock_location_id = OLD.stock_location_id
              AND product_id = OLD.product_id
              AND movement_count > 0
            FOR UPDATE
        ) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Stock projection integrity failure';
        END IF;

        INSERT INTO stock_balances (company_id, branch_id, stock_location_id, product_id, signed_quantity, incoming_quantity, incoming_value, acquisition_quantity, acquisition_value, movement_count)
        VALUES (OLD.company_id, OLD.branch_id, OLD.stock_location_id, OLD.product_id, (-1) * (CASE
            WHEN OLD.quantity_in <> 0
              OR OLD.quantity_out <> 0
            THEN OLD.quantity_in - OLD.quantity_out
            WHEN OLD.movement_type IN ('sale_out', 'internal_sale_out', 'transfer_out', 'transfer_cancel_out', 'adjustment_out', 'damage_out', 'purchase_receipt_reversal', 'production_consumption', 'curing_release_out', 'curing_damage')
            THEN -OLD.quantity
            ELSE OLD.quantity
        END), (-1) * (CASE
            WHEN OLD.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
              AND OLD.unit_cost IS NOT NULL
            THEN OLD.quantity ELSE 0
        END), (-1) * (CASE
            WHEN OLD.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN OLD.quantity * COALESCE(OLD.unit_cost, 0)
            ELSE 0
        END), (-1) * (CASE
            WHEN OLD.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN OLD.quantity ELSE 0
        END), (-1) * (CASE
            WHEN OLD.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN OLD.quantity * COALESCE(
                OLD.location_acquisition_unit_cost,
                OLD.unit_cost,
                0
            )
            ELSE 0
        END), (-1) * (1)) AS delta
        ON DUPLICATE KEY UPDATE
        signed_quantity = stock_balances.signed_quantity + delta.signed_quantity,
incoming_quantity = stock_balances.incoming_quantity + delta.incoming_quantity,
incoming_value = stock_balances.incoming_value + delta.incoming_value,
acquisition_quantity = stock_balances.acquisition_quantity + delta.acquisition_quantity,
acquisition_value = stock_balances.acquisition_value + delta.acquisition_value,
movement_count = stock_balances.movement_count + delta.movement_count;

        DELETE FROM stock_balances
        WHERE company_id = OLD.company_id AND branch_id = OLD.branch_id AND stock_location_id = OLD.stock_location_id AND product_id = OLD.product_id
        AND movement_count = 0;
    END IF;
    
    IF NEW.company_id IS NOT NULL THEN
        INSERT INTO stock_balances (company_id, branch_id, stock_location_id, product_id, signed_quantity, incoming_quantity, incoming_value, acquisition_quantity, acquisition_value, movement_count)
        VALUES (NEW.company_id, NEW.branch_id, NEW.stock_location_id, NEW.product_id, (1) * (CASE
            WHEN NEW.quantity_in <> 0
              OR NEW.quantity_out <> 0
            THEN NEW.quantity_in - NEW.quantity_out
            WHEN NEW.movement_type IN ('sale_out', 'internal_sale_out', 'transfer_out', 'transfer_cancel_out', 'adjustment_out', 'damage_out', 'purchase_receipt_reversal', 'production_consumption', 'curing_release_out', 'curing_damage')
            THEN -NEW.quantity
            ELSE NEW.quantity
        END), (1) * (CASE
            WHEN NEW.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
              AND NEW.unit_cost IS NOT NULL
            THEN NEW.quantity ELSE 0
        END), (1) * (CASE
            WHEN NEW.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN NEW.quantity * COALESCE(NEW.unit_cost, 0)
            ELSE 0
        END), (1) * (CASE
            WHEN NEW.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN NEW.quantity ELSE 0
        END), (1) * (CASE
            WHEN NEW.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN NEW.quantity * COALESCE(
                NEW.location_acquisition_unit_cost,
                NEW.unit_cost,
                0
            )
            ELSE 0
        END), (1) * (1)) AS delta
        ON DUPLICATE KEY UPDATE
        signed_quantity = stock_balances.signed_quantity + delta.signed_quantity,
incoming_quantity = stock_balances.incoming_quantity + delta.incoming_quantity,
incoming_value = stock_balances.incoming_value + delta.incoming_value,
acquisition_quantity = stock_balances.acquisition_quantity + delta.acquisition_quantity,
acquisition_value = stock_balances.acquisition_value + delta.acquisition_value,
movement_count = stock_balances.movement_count + delta.movement_count;

        DELETE FROM stock_balances
        WHERE company_id = NEW.company_id AND branch_id = NEW.branch_id AND stock_location_id = NEW.stock_location_id AND product_id = NEW.product_id
        AND movement_count = 0;
    END IF;
    
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER sb_after_delete
AFTER DELETE ON stock_movements
FOR EACH ROW
BEGIN
    
    IF OLD.company_id IS NOT NULL THEN

        IF NOT EXISTS (
            SELECT 1
            FROM stock_balances
            WHERE company_id = OLD.company_id
              AND branch_id = OLD.branch_id
              AND stock_location_id = OLD.stock_location_id
              AND product_id = OLD.product_id
              AND movement_count > 0
            FOR UPDATE
        ) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Stock projection integrity failure';
        END IF;

        INSERT INTO stock_balances (company_id, branch_id, stock_location_id, product_id, signed_quantity, incoming_quantity, incoming_value, acquisition_quantity, acquisition_value, movement_count)
        VALUES (OLD.company_id, OLD.branch_id, OLD.stock_location_id, OLD.product_id, (-1) * (CASE
            WHEN OLD.quantity_in <> 0
              OR OLD.quantity_out <> 0
            THEN OLD.quantity_in - OLD.quantity_out
            WHEN OLD.movement_type IN ('sale_out', 'internal_sale_out', 'transfer_out', 'transfer_cancel_out', 'adjustment_out', 'damage_out', 'purchase_receipt_reversal', 'production_consumption', 'curing_release_out', 'curing_damage')
            THEN -OLD.quantity
            ELSE OLD.quantity
        END), (-1) * (CASE
            WHEN OLD.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
              AND OLD.unit_cost IS NOT NULL
            THEN OLD.quantity ELSE 0
        END), (-1) * (CASE
            WHEN OLD.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN OLD.quantity * COALESCE(OLD.unit_cost, 0)
            ELSE 0
        END), (-1) * (CASE
            WHEN OLD.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN OLD.quantity ELSE 0
        END), (-1) * (CASE
            WHEN OLD.movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN OLD.quantity * COALESCE(
                OLD.location_acquisition_unit_cost,
                OLD.unit_cost,
                0
            )
            ELSE 0
        END), (-1) * (1)) AS delta
        ON DUPLICATE KEY UPDATE
        signed_quantity = stock_balances.signed_quantity + delta.signed_quantity,
incoming_quantity = stock_balances.incoming_quantity + delta.incoming_quantity,
incoming_value = stock_balances.incoming_value + delta.incoming_value,
acquisition_quantity = stock_balances.acquisition_quantity + delta.acquisition_quantity,
acquisition_value = stock_balances.acquisition_value + delta.acquisition_value,
movement_count = stock_balances.movement_count + delta.movement_count;

        DELETE FROM stock_balances
        WHERE company_id = OLD.company_id AND branch_id = OLD.branch_id AND stock_location_id = OLD.stock_location_id AND product_id = OLD.product_id
        AND movement_count = 0;
    END IF;
    
END
SQL);

        DB::statement(<<<'SQL'
INSERT INTO stock_balances (company_id, branch_id, stock_location_id, product_id, signed_quantity, incoming_quantity, incoming_value, acquisition_quantity, acquisition_value, movement_count)
SELECT
    company_id, branch_id, stock_location_id, product_id,
    SUM(CASE
            WHEN quantity_in <> 0
              OR quantity_out <> 0
            THEN quantity_in - quantity_out
            WHEN movement_type IN ('sale_out', 'internal_sale_out', 'transfer_out', 'transfer_cancel_out', 'adjustment_out', 'damage_out', 'purchase_receipt_reversal', 'production_consumption', 'curing_release_out', 'curing_damage')
            THEN -quantity
            ELSE quantity
        END),
SUM(CASE
            WHEN movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
              AND unit_cost IS NOT NULL
            THEN quantity ELSE 0
        END),
SUM(CASE
            WHEN movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN quantity * COALESCE(unit_cost, 0)
            ELSE 0
        END),
SUM(CASE
            WHEN movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN quantity ELSE 0
        END),
SUM(CASE
            WHEN movement_type IN ('purchase_in', 'purchase_receipt', 'internal_sale_in', 'transfer_in', 'transfer_cancel_in', 'adjustment_in', 'return_in', 'direct_stock_in', 'opening_stock', 'production_output', 'curing_release_in')
            THEN quantity * COALESCE(
                location_acquisition_unit_cost,
                unit_cost,
                0
            )
            ELSE 0
        END),
SUM(1)
FROM stock_movements
WHERE company_id IS NOT NULL
GROUP BY company_id, branch_id, stock_location_id, product_id;
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS sb_after_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS sb_after_update');
        DB::unprepared('DROP TRIGGER IF EXISTS sb_after_delete');

        Schema::dropIfExists('stock_balances');
    }
};
