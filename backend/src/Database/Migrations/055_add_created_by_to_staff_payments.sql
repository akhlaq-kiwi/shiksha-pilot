ALTER TABLE staff_payments
ADD COLUMN created_by INT NULL DEFAULT NULL AFTER payment_date;
