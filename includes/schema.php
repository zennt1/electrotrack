<?php
// Incremental, retryable database upgrades. Each migration is isolated so one
// pre-existing schema difference cannot prevent unrelated required tables
// from being created.
function ensure_schema(PDO $pdo): void {
    // Always inspect the live database. Session flags can become stale after a partial upgrade.
    $allSucceeded = true;
    $run = static function (string $label, callable $migration) use (&$allSucceeded): void {
        try {
            $migration();
        } catch (Throwable $e) {
            $allSucceeded = false;
            error_log('ElectroTrack schema migration [' . $label . ']: ' . $e->getMessage());
        }
    };
    $hasTable = static function (string $table) use ($pdo): bool {
        $q = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
        $q->execute([$table]);
        return (bool)$q->fetchColumn();
    };
    $hasColumn = static function (string $table, string $column) use ($pdo, $hasTable): bool {
        if (!$hasTable($table)) return false;
        $q = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1');
        $q->execute([$table, $column]);
        return (bool)$q->fetchColumn();
    };

    // Product and transaction fields used by inventory adjustment.
    $run('products.stock_quantity', function () use ($pdo, $hasColumn) {
        if (!$hasColumn('products', 'stock_quantity')) {
            $pdo->exec('ALTER TABLE products ADD COLUMN stock_quantity INT NOT NULL DEFAULT 0');
        }
    });
    $run('products.image_path', function () use ($pdo, $hasColumn) {
        if (!$hasColumn('products', 'image_path')) {
            $pdo->exec('ALTER TABLE products ADD COLUMN image_path VARCHAR(255) NULL AFTER model');
        }
        // Match the supplied catalog images against existing product names/models only.
        $mappings = [
            ['hp-24-cb1000.webp', ['HP 24-cb1000', '24-cb1000']],
            ['dell-optiplex-3000.webp', ['Dell OptiPlex 3000', 'OptiPlex 3000']],
            ['acer-a515-57.webp', ['Acer A515-57', 'A515-57']],
            ['asus-x1504za.webp', ['ASUS X1504ZA', 'X1504ZA']],
            ['hp-15s-fq5000.webp', ['HP 15s-fq5000', '15s-fq5000']],
            ['lenovo-ideapad-3-15.webp', ['Lenovo IdeaPad 3 15', 'IdeaPad 3 15']],
        ];
        $find = $pdo->prepare("SELECT product_id FROM products WHERE LOWER(product_name) LIKE CONCAT('%',LOWER(?),'%') OR LOWER(model) LIKE CONCAT('%',LOWER(?),'%') LIMIT 1");
        $set = $pdo->prepare("UPDATE products SET image_path=? WHERE product_id=? AND (image_path IS NULL OR image_path='')");
        foreach ($mappings as [$file, $names]) {
            foreach ($names as $name) {
                $find->execute([$name, $name]);
                $productId = $find->fetchColumn();
                if ($productId) { $set->execute(['uploads/products/'.$file, (int)$productId]); break; }
            }
        }
    });
    $run('transactions.notes', function () use ($pdo, $hasColumn) {
        if (!$hasColumn('transactions', 'notes')) {
            $pdo->exec('ALTER TABLE transactions ADD COLUMN notes VARCHAR(500) NULL');
        }
    });
    $run('transactions adjustment types', function () use ($pdo, $hasTable) {
        if ($hasTable('transactions')) {
            $pdo->exec("ALTER TABLE transactions MODIFY transaction_type ENUM('stock_in','sale','return_in','adjustment_in','adjustment_out') NOT NULL");
        }
    });
    $run('serial_numbers adjusted_out status', function () use ($pdo, $hasColumn) {
        if ($hasColumn('serial_numbers', 'status')) {
            $pdo->exec("ALTER TABLE serial_numbers MODIFY status ENUM('available','reserved','sold','returned','defective','adjusted_out') NOT NULL DEFAULT 'available'");
        }
    });

    // Movement ledgers are created independently, even when the old database
    // is missing one of the newer columns above.
    $run('stock_movements table', function () use ($pdo, $hasTable) {
        if ($hasTable('transactions') && $hasTable('products') && $hasTable('users')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS stock_movements (
                movement_id INT AUTO_INCREMENT PRIMARY KEY,
                transaction_id INT NOT NULL,
                product_id INT NOT NULL,
                user_id INT NOT NULL,
                quantity_change INT NOT NULL,
                movement_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_stock_movement_date (movement_date),
                CONSTRAINT fk_sm_transaction FOREIGN KEY (transaction_id) REFERENCES transactions(transaction_id),
                CONSTRAINT fk_sm_product FOREIGN KEY (product_id) REFERENCES products(product_id),
                CONSTRAINT fk_sm_user FOREIGN KEY (user_id) REFERENCES users(user_id)
            ) ENGINE=InnoDB");
        }
    });
    $run('stock movement quantity snapshots', function () use ($pdo, $hasColumn, $hasTable) {
        if (!$hasTable('stock_movements')) return;
        if (!$hasColumn('stock_movements', 'stock_before')) {
            $pdo->exec('ALTER TABLE stock_movements ADD COLUMN stock_before INT NULL AFTER quantity_change');
        }
        if (!$hasColumn('stock_movements', 'stock_after')) {
            $pdo->exec('ALTER TABLE stock_movements ADD COLUMN stock_after INT NULL AFTER stock_before');
        }
    });

    $run('serial_movements table', function () use ($pdo, $hasTable) {
        if ($hasTable('transactions') && $hasTable('serial_numbers')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS serial_movements (
                serial_movement_id INT AUTO_INCREMENT PRIMARY KEY,
                serial_id INT NOT NULL,
                transaction_id INT NOT NULL,
                previous_status VARCHAR(30) NULL,
                new_status VARCHAR(30) NOT NULL,
                movement_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_ser_mov_serial FOREIGN KEY (serial_id) REFERENCES serial_numbers(serial_id),
                CONSTRAINT fk_ser_mov_transaction FOREIGN KEY (transaction_id) REFERENCES transactions(transaction_id)
            ) ENGINE=InnoDB");
        }
    });

    // Customer and supplier portal credentials, linked to existing records.
    $run('customer_portal_accounts table', function () use ($pdo, $hasTable) {
        if ($hasTable('customers')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS customer_portal_accounts (
                account_id INT AUTO_INCREMENT PRIMARY KEY,
                customer_id INT NOT NULL,
                username VARCHAR(80) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_cpa_customer_id (customer_id)
            ) ENGINE=InnoDB");
        }
    });
    $run('supplier_portal_accounts table', function () use ($pdo, $hasTable) {
        if ($hasTable('suppliers')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_portal_accounts (
                account_id INT AUTO_INCREMENT PRIMARY KEY,
                supplier_id INT NOT NULL,
                username VARCHAR(80) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_spa_supplier_id (supplier_id)
            ) ENGINE=InnoDB");
        }
    });

    // A customer or supplier may have more than one portal login. Keep a
    // regular lookup index for the relationship, but remove the old UNIQUE
    // constraint from that foreign-key column on upgraded installations.
    $run('allow multiple customer and supplier portal accounts', function () use ($pdo, $hasTable) {
        foreach ([
            'customer_portal_accounts' => 'customer_id',
            'supplier_portal_accounts' => 'supplier_id',
        ] as $table => $foreignKey) {
            if (!$hasTable($table)) continue;

            $indexCheck = $pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1');
            $indexName = $table === 'customer_portal_accounts' ? 'idx_cpa_customer_id' : 'idx_spa_supplier_id';
            $indexCheck->execute([$table, $indexName]);
            if (!$indexCheck->fetchColumn()) {
                $pdo->exec("ALTER TABLE `$table` ADD INDEX `$indexName` (`$foreignKey`)");
            }

            $uniqueIndexes = $pdo->prepare('SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS indexed_columns FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND non_unique = 0 GROUP BY index_name');
            $uniqueIndexes->execute([$table]);
            foreach ($uniqueIndexes->fetchAll(PDO::FETCH_ASSOC) as $index) {
                if ($index['index_name'] !== 'PRIMARY' && $index['indexed_columns'] === $foreignKey) {
                    $safeIndex = str_replace('`', '``', $index['index_name']);
                    $pdo->exec("ALTER TABLE `$table` DROP INDEX `$safeIndex`");
                }
            }
        }
    });

    // Purchase source and itemized purchase records (kept separate from stock receiving).
    $run('purchase_records table', function () use ($pdo, $hasTable) {
        if ($hasTable('products') && $hasTable('users')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_records (
                purchase_id INT AUTO_INCREMENT PRIMARY KEY,
                source_name VARCHAR(180) NOT NULL,
                source_contact VARCHAR(120) NULL,
                reference_no VARCHAR(100) NULL,
                purchase_date DATE NOT NULL,
                product_id INT NOT NULL,
                quantity INT NOT NULL,
                unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
                notes VARCHAR(500) NULL,
                created_by INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_purchase_date (purchase_date),
                INDEX idx_purchase_product (product_id),
                CONSTRAINT fk_purchase_product FOREIGN KEY (product_id) REFERENCES products(product_id),
                CONSTRAINT fk_purchase_user FOREIGN KEY (created_by) REFERENCES users(user_id)
            ) ENGINE=InnoDB");
        }
    });
    $run('purchase receiving progress', function () use ($pdo, $hasColumn, $hasTable) {
        if (!$hasTable('purchase_records')) return;
        if (!$hasColumn('purchase_records', 'received_quantity')) $pdo->exec('ALTER TABLE purchase_records ADD COLUMN received_quantity INT NOT NULL DEFAULT 0 AFTER quantity');
        if (!$hasColumn('purchase_records', 'updated_at')) $pdo->exec('ALTER TABLE purchase_records ADD COLUMN updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP');
    });

    $run('customer_messages table', function () use ($pdo, $hasTable) {
        if ($hasTable('customers') && $hasTable('users')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS customer_messages (
                message_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                customer_id INT NOT NULL,
                sent_by INT NOT NULL,
                recipient_email VARCHAR(150) NOT NULL,
                subject VARCHAR(180) NOT NULL,
                message_body TEXT NOT NULL,
                sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_customer_message_date (customer_id,sent_at),
                CONSTRAINT fk_customer_message_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id),
                CONSTRAINT fk_customer_message_user FOREIGN KEY (sent_by) REFERENCES users(user_id)
            ) ENGINE=InnoDB");
        }
    });

    // Profile and password-recovery fields. Keep each ALTER independent.
    $userColumns = [
        'email' => 'ALTER TABLE users ADD COLUMN email VARCHAR(150) NULL',
        'job_title' => 'ALTER TABLE users ADD COLUMN job_title VARCHAR(100) NULL',
        'address' => 'ALTER TABLE users ADD COLUMN address TEXT NULL',
        'contact_number' => 'ALTER TABLE users ADD COLUMN contact_number VARCHAR(30) NULL',
        'profile_photo' => 'ALTER TABLE users ADD COLUMN profile_photo VARCHAR(255) NULL',
        'reset_token_hash' => 'ALTER TABLE users ADD COLUMN reset_token_hash CHAR(64) NULL',
        'reset_expires' => 'ALTER TABLE users ADD COLUMN reset_expires DATETIME NULL',
    ];
    foreach ($userColumns as $column => $sql) {
        $run('users.' . $column, function () use ($pdo, $hasColumn, $sql, $column) {
            if (!$hasColumn('users', $column)) $pdo->exec($sql);
        });
    }
    $run('password_reset_otps table', function () use ($pdo, $hasTable) {
        if ($hasTable('users')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_otps (
                otp_id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                otp_hash VARCHAR(255) NOT NULL,
                expires_at DATETIME NOT NULL,
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_reset_otp_user (user_id),
                CONSTRAINT fk_reset_otp_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
        }
    });
    $run('customer_password_reset_otps table', function () use ($pdo, $hasTable) {
        if ($hasTable('customer_portal_accounts')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS customer_password_reset_otps (
                otp_id INT AUTO_INCREMENT PRIMARY KEY,
                account_id INT NOT NULL,
                otp_hash VARCHAR(255) NOT NULL,
                expires_at DATETIME NOT NULL,
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_customer_reset_otp_account (account_id),
                CONSTRAINT fk_customer_reset_otp_account FOREIGN KEY (account_id) REFERENCES customer_portal_accounts(account_id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
        }
    });

    // Login throttling: keyed by hashes of username and client IP, never stored in clear text.
    $run('login_attempts table', function () use ($pdo, $hasTable) {
        if ($hasTable('users')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
                attempt_key CHAR(64) PRIMARY KEY,
                attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                window_started_at DATETIME NOT NULL,
                locked_until DATETIME NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_login_attempts_lock (locked_until)
            ) ENGINE=InnoDB");
        }
    });

    // Common dashboard and history filters. Add only when an equivalent leading-column index is absent.
    $run('operational query indexes', function () use ($pdo, $hasTable) {
        $indexes = [
            'serial_numbers' => ['idx_serial_product_status' => ['product_id','status']],
            'transactions' => ['idx_transaction_status_date' => ['status','transaction_date'], 'idx_transaction_type_date' => ['transaction_type','transaction_date']],
            'transaction_items' => ['idx_item_transaction_product' => ['transaction_id','product_id']],
        ];
        foreach ($indexes as $table => $wanted) {
            if (!$hasTable($table)) continue;
            foreach ($wanted as $name => $columns) {
                $check = $pdo->prepare('SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) cols FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? GROUP BY index_name');
                $check->execute([$table]);
                $found = false;
                foreach ($check->fetchAll(PDO::FETCH_ASSOC) as $idx) {
                    $existing = explode(',', (string)$idx['cols']);
                    if (array_slice($existing, 0, count($columns)) === $columns) { $found = true; break; }
                }
                if (!$found) {
                    $quoted = implode(',', array_map(static fn($c) => '`' . str_replace('`','``',$c) . '`', $columns));
                    $pdo->exec("ALTER TABLE `$table` ADD INDEX `$name` ($quoted)");
                }
            }
        }
    });

    // In-app notification center (per-user read state and deduplication key).
    $run('notifications table', function () use ($pdo, $hasTable) {
        if ($hasTable('users')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
                notification_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                event_key VARCHAR(190) NOT NULL,
                title VARCHAR(160) NOT NULL,
                message VARCHAR(500) NOT NULL,
                notification_type VARCHAR(30) NOT NULL DEFAULT 'info',
                target_url VARCHAR(255) NULL,
                is_read TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                read_at DATETIME NULL,
                UNIQUE KEY uq_notification_user_event (user_id,event_key),
                INDEX idx_notification_user_read_date (user_id,is_read,created_at),
                CONSTRAINT fk_notification_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
        }
    });

    // Customer self-service profile, security questions, and customer-submitted orders.
    $run('customer portal profile fields', function () use ($pdo, $hasColumn, $hasTable) {
        if (!$hasTable('customer_portal_accounts')) return;
        $columns = [
            'profile_photo' => 'ALTER TABLE customer_portal_accounts ADD COLUMN profile_photo VARCHAR(255) NULL',
            'security_question' => 'ALTER TABLE customer_portal_accounts ADD COLUMN security_question VARCHAR(255) NULL',
            'security_answer_hash' => 'ALTER TABLE customer_portal_accounts ADD COLUMN security_answer_hash VARCHAR(255) NULL',
        ];
        foreach ($columns as $column => $sql) if (!$hasColumn('customer_portal_accounts', $column)) $pdo->exec($sql);
    });
    $run('customer portal notifications table', function () use ($pdo, $hasTable) {
        if ($hasTable('customer_portal_accounts')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS customer_notifications (
                notification_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                account_id INT NOT NULL,
                event_key VARCHAR(190) NOT NULL,
                title VARCHAR(160) NOT NULL,
                message VARCHAR(500) NOT NULL,
                target_url VARCHAR(255) NULL,
                is_read TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                read_at DATETIME NULL,
                UNIQUE KEY uq_customer_notification_event (account_id,event_key),
                INDEX idx_customer_notification_read (account_id,is_read,created_at),
                CONSTRAINT fk_customer_notification_account FOREIGN KEY (account_id) REFERENCES customer_portal_accounts(account_id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
        }
    });

    $run('customer orders tables', function () use ($pdo, $hasTable) {
        if (!$hasTable('customers') || !$hasTable('products')) return;
        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_orders (
            order_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            order_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            delivery_name VARCHAR(150) NOT NULL,
            delivery_contact VARCHAR(30) NULL,
            delivery_email VARCHAR(150) NULL,
            delivery_address TEXT NOT NULL,
            customer_note VARCHAR(500) NULL,
            status ENUM('pending','approved','processing','completed','cancelled') NOT NULL DEFAULT 'pending',
            INDEX idx_customer_order_date(customer_id,order_date),
            INDEX idx_customer_order_status(status),
            CONSTRAINT fk_customer_order_customer FOREIGN KEY(customer_id) REFERENCES customers(customer_id)
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_order_items (
            order_item_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            order_id BIGINT UNSIGNED NOT NULL,
            product_id INT NOT NULL,
            quantity INT NOT NULL,
            unit_price DECIMAL(12,2) NOT NULL,
            CONSTRAINT fk_customer_order_item_order FOREIGN KEY(order_id) REFERENCES customer_orders(order_id) ON DELETE CASCADE,
            CONSTRAINT fk_customer_order_item_product FOREIGN KEY(product_id) REFERENCES products(product_id)
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_order_messages (
            message_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            order_id BIGINT UNSIGNED NOT NULL,
            sender_type ENUM('customer','staff') NOT NULL,
            sender_id INT NULL,
            sender_name VARCHAR(150) NOT NULL,
            message TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_order_message_thread(order_id,created_at),
            CONSTRAINT fk_order_message_order FOREIGN KEY(order_id) REFERENCES customer_orders(order_id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
    });

    $run('customer order approval and inventory audit fields', function () use ($pdo, $hasTable, $hasColumn) {
        if (!$hasTable('customer_orders')) return;
        $columns = [
            'approved_by' => 'ALTER TABLE customer_orders ADD COLUMN approved_by INT NULL',
            'approved_at' => 'ALTER TABLE customer_orders ADD COLUMN approved_at DATETIME NULL',
            'rejected_by' => 'ALTER TABLE customer_orders ADD COLUMN rejected_by INT NULL',
            'rejected_at' => 'ALTER TABLE customer_orders ADD COLUMN rejected_at DATETIME NULL',
            'rejection_reason' => 'ALTER TABLE customer_orders ADD COLUMN rejection_reason VARCHAR(500) NULL',
            'inventory_deducted' => 'ALTER TABLE customer_orders ADD COLUMN inventory_deducted TINYINT(1) NOT NULL DEFAULT 0',
            'transaction_id' => 'ALTER TABLE customer_orders ADD COLUMN transaction_id INT NULL',
        ];
        foreach ($columns as $column => $sql) if (!$hasColumn('customer_orders', $column)) $pdo->exec($sql);
        $pdo->exec("ALTER TABLE customer_orders MODIFY status ENUM('pending','approved','rejected','processing','completed','cancelled') NOT NULL DEFAULT 'pending'");
    });

    // No session completion flag: lightweight schema checks run on every request,
    // so missing columns/tables are repaired even in an already-open browser session.
}
