-- 004: add-ons on a bill line (client decision 2026-11-29, SPEC §5).
--  * Mixed plate: an ice cream Half gets a second flavour's Half "in the same plate"
--    (price = the two halves added up).
--  * Scoop: a lassi or shake gets a scoop of ice cream (price = that flavour's Half).
-- An add-on is its own order line linked to the line above it, so reports and stock keep counting
-- every flavour. categories.addon_role says which categories give flavours and which take a scoop;
-- the owner can change it in admin → Menu.

ALTER TABLE categories
  ADD COLUMN addon_role ENUM('none','flavour','drink') NOT NULL DEFAULT 'none' AFTER sort_order;

-- Existing menus (seed ids): Ice Cream gives the flavours, Lassi and Shakes take a scoop.
-- A fresh install gets the same from seed.sql.
UPDATE categories SET addon_role = 'flavour' WHERE id = 1 AND name_en = 'Ice Cream';
UPDATE categories SET addon_role = 'drink' WHERE (id = 2 AND name_en = 'Lassi') OR (id = 3 AND name_en = 'Shakes');

ALTER TABLE order_items
  ADD COLUMN parent_id INT NULL AFTER order_id,
  ADD COLUMN addon ENUM('flavour','scoop') NULL AFTER parent_id,
  ADD KEY idx_parent (parent_id),
  ADD CONSTRAINT fk_order_items_parent FOREIGN KEY (parent_id) REFERENCES order_items(id) ON DELETE CASCADE;
