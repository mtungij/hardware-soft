-- Run after the incident audit. Use the verified company and the POS operator's selected location.
-- A transfer is evidence of stock movement between locations; stock is fungible.
SET @company_id = NULL, @pos_location_id = NULL;
SET TRANSACTION ISOLATION LEVEL REPEATABLE READ;
START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;

WITH received_lines AS (
    SELECT p.company_id, p.branch_id, p.reference_number, g.id AS grn_id, g.grn_number, g.posted_at,
           gi.id AS grn_line_id, gi.product_id, gi.stock_location_id, gi.received_quantity, gi.stock_quantity,
           loc.name AS received_location, pos.id AS pos_location_id, pos.name AS pos_location,
           pos.status AS pos_location_status, pos.is_active AS pos_location_active,
           pos.is_sellable AS pos_location_sellable, pos.can_sell AS pos_location_can_sell
    FROM purchases p
    JOIN goods_receiving_notes g ON g.purchase_id = p.id AND g.company_id = p.company_id
       AND g.branch_id = p.branch_id AND g.status = 'posted'
    JOIN goods_receiving_note_items gi ON gi.goods_receiving_note_id = g.id AND gi.company_id = p.company_id
       AND gi.branch_id = p.branch_id
    LEFT JOIN stock_locations loc ON loc.id = gi.stock_location_id AND loc.company_id = p.company_id
    LEFT JOIN stock_locations pos ON pos.id = @pos_location_id AND pos.company_id = p.company_id
       AND pos.branch_id = p.branch_id
    WHERE p.company_id = @company_id
      AND p.reference_number IN ('PO-20261210-0001','PO-20261210-0002','PO-20261210-0003','PO-20261210-0004')
),
transfer_totals AS (
    SELECT l.grn_line_id, t.id AS transfer_id, t.transfer_number, t.status, t.completed_at, t.cancelled_at,
           t.from_location_id, t.to_location_id, dest.name AS destination,
           SUM(CASE WHEN m.stock_location_id = t.from_location_id THEN
               CASE WHEN m.quantity_in <> 0 OR m.quantity_out <> 0 THEN m.quantity_in - m.quantity_out
                    WHEN m.movement_type = 'transfer_out' THEN -m.quantity ELSE m.quantity END
               ELSE 0 END) AS source_ledger_delta,
           SUM(CASE WHEN m.stock_location_id = t.to_location_id THEN
               CASE WHEN m.quantity_in <> 0 OR m.quantity_out <> 0 THEN m.quantity_in - m.quantity_out
                    WHEN m.movement_type = 'transfer_cancel_out' THEN -m.quantity ELSE m.quantity END
               ELSE 0 END) AS destination_ledger_delta,
           JSON_ARRAYAGG(m.id) AS movement_ids
    FROM received_lines l
    JOIN stock_transfers t ON t.company_id = l.company_id AND t.branch_id = l.branch_id
       AND t.from_location_id = l.stock_location_id AND t.completed_at >= l.posted_at
    JOIN stock_movements m ON m.company_id = l.company_id AND m.branch_id = l.branch_id
       AND m.product_id = l.product_id AND m.reference_id = t.id
       AND m.reference_type = CONCAT('App', CHAR(92), 'Models', CHAR(92), 'StockTransfer')
       AND m.movement_type IN ('transfer_in','transfer_out','transfer_cancel_in','transfer_cancel_out')
    LEFT JOIN stock_locations dest ON dest.id = t.to_location_id AND dest.company_id = l.company_id
    GROUP BY l.grn_line_id, t.id, t.transfer_number, t.status, t.completed_at, t.cancelled_at,
             t.from_location_id, t.to_location_id, dest.name
)
SELECT l.*,
       COALESCE((SELECT SUM(t.destination_ledger_delta) FROM transfer_totals t
                 WHERE t.grn_line_id = l.grn_line_id AND t.to_location_id = l.pos_location_id), 0)
           AS recorded_net_direct_transfer_to_pos,
       CASE
         WHEN l.pos_location_id IS NULL OR l.posted_at IS NULL OR l.received_location IS NULL
           THEN 'Insufficient evidence: verify branch, selected location and posting timestamp'
         WHEN l.pos_location_id = l.stock_location_id THEN 'Received at the selected POS location'
         WHEN EXISTS (SELECT 1 FROM transfer_totals t WHERE t.grn_line_id = l.grn_line_id
                 AND t.to_location_id = l.pos_location_id AND t.destination_ledger_delta > 0)
           THEN 'Subsequent direct stock credit to selected POS location found'
         WHEN EXISTS (SELECT 1 FROM transfer_totals t WHERE t.grn_line_id = l.grn_line_id
                 AND t.to_location_id = l.pos_location_id)
           THEN 'Direct transfer recorded without positive net POS credit; check cancellation'
         ELSE 'Different receiving location; no subsequent direct ledger transfer to selected POS location found'
       END AS transfer_screen,
       (SELECT JSON_ARRAYAGG(JSON_OBJECT('id', t.transfer_id, 'number', t.transfer_number,
                   'status', t.status, 'completed_at', t.completed_at, 'cancelled_at', t.cancelled_at,
                   'destination', t.destination, 'destination_id', t.to_location_id,
                   'source_delta', t.source_ledger_delta, 'destination_delta', t.destination_ledger_delta,
                   'movement_ids', t.movement_ids))
        FROM transfer_totals t WHERE t.grn_line_id = l.grn_line_id) AS subsequent_transfers_from_receiving_location
FROM received_lines l
ORDER BY l.reference_number, l.grn_id, l.grn_line_id;

ROLLBACK;
