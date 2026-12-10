ALTER TABLE plus_orders
    ADD COLUMN checkout_reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    ADD UNIQUE KEY plus_orders_checkout_reference_uq (checkout_reference);
