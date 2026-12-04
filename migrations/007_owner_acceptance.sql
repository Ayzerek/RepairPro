-- Existing rows are classified once. Future inserts, including the old mobile API,
-- require a paid acceptance unless the service creates a covered warranty return.
ALTER TABLE requests
    ADD COLUMN IF NOT EXISTS payment_required TINYINT(1) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS accepted_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS diagnosis_note TEXT NULL,
    ADD COLUMN IF NOT EXISTS client_instruction TEXT NULL;

UPDATE requests r
LEFT JOIN repair_service_details d ON d.request_id = r.id
LEFT JOIN repair_payments p ON p.request_id = r.id
SET r.payment_required = CASE
    WHEN d.received_at IS NOT NULL OR d.warranty_parent_id IS NOT NULL THEN 0
    WHEN p.stage IN ('selected','submitted','confirmed','rejected') THEN 1
    WHEN d.courier_status IN ('assigned','picked_up','delivered') THEN 0
    WHEN r.status IN ('Жаңа','Алып келуді күтуде','Р–Р°ТЈР°','РђР»С‹Рї РєРµР»СѓРґС– РєТЇС‚СѓРґРµ') THEN 1
    ELSE 0 END,
    r.accepted_at = CASE WHEN p.stage='confirmed' THEN COALESCE(r.accepted_at,p.reviewed_at) ELSE r.accepted_at END
WHERE r.payment_required IS NULL;

ALTER TABLE requests ALTER COLUMN payment_required SET DEFAULT 1;
ALTER TABLE repair_payments
    ADD COLUMN IF NOT EXISTS price_version INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS owner_price DECIMAL(10,2) NULL,
    ADD COLUMN IF NOT EXISTS price_set_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS price_set_by INT NULL;
ALTER TABLE repair_payment_links ADD COLUMN IF NOT EXISTS price_version INT UNSIGNED NOT NULL DEFAULT 0;

-- Preserve an invoice already issued by an owner on an installation using 006.
UPDATE repair_payments p
JOIN requests r ON r.id=p.request_id
JOIN repair_payment_links l ON l.id=(SELECT MAX(i.id) FROM repair_payment_links i
    WHERE i.request_id=p.request_id AND i.bank=p.bank AND i.amount=p.invoice_amount AND i.price_version=0)
SET p.price_set_at=l.created_at, p.price_set_by=l.issued_by, p.owner_price=l.amount
WHERE p.price_set_at IS NULL AND p.price_version=0 AND r.payment_required=1
    AND p.invoice_amount>0 AND r.agreed_price=p.invoice_amount;
