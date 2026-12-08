-- Ejecutar UNA vez en phpMyAdmin (pestaña SQL) sobre tu BD `petworld` ya existente.
-- Impide que una misma orden de PayPal genere dos pedidos.
ALTER TABLE `pedidos` ADD UNIQUE KEY `uniq_paypal_order` (`paypal_order_id`);
