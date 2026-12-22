-- Least privilege for the sync user: it never deletes and never touches other tables.
CREATE USER 'stock_sync'@'%' IDENTIFIED BY 'change-me';
GRANT SELECT, UPDATE ON shop.products TO 'stock_sync'@'%';
GRANT SELECT ON shop.listings TO 'stock_sync'@'%';
GRANT SELECT, INSERT, UPDATE ON shop.sync_queue TO 'stock_sync'@'%';
