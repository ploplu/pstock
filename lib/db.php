<?php
declare(strict_types=1);

/** The shared connection slot (a reference, so db_close() can empty it). */
function &db_handle(): ?PDO
{
    static $pdo = null;
    return $pdo;
}

/** Close the database (e.g. before the file is replaced by a restore); the next db() call reopens it. */
function db_close(): void
{
    $pdo = &db_handle();
    $pdo = null;
    gc_collect_cycles();
}

function db(): PDO
{
    $pdo = &db_handle();
    if ($pdo !== null) {
        return $pdo;
    }

    $path = $GLOBALS['config']['db_path'];
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');

    migrate($pdo);
    return $pdo;
}

/** Run a prepared query and return the statement. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function setting_get(string $key, ?string $default = null): ?string
{
    $v = q('SELECT value FROM settings WHERE key = ?', [$key])->fetchColumn();
    return $v === false ? $default : $v;
}

function setting_set(string $key, ?string $value): void
{
    if ($value === null) {
        q('DELETE FROM settings WHERE key = ?', [$key]);
        return;
    }
    q('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value', [$key, $value]);
}

/** Schema migrations, tracked with PRAGMA user_version. */
function migrate(PDO $pdo): void
{
    $migrations = [
        1 => <<<SQL
            CREATE TABLE settings (
                key   TEXT PRIMARY KEY,
                value TEXT
            );

            CREATE TABLE locations (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                name        TEXT NOT NULL,
                type        TEXT NOT NULL CHECK (type IN ('room', 'shelf', 'box')),
                parent_id   INTEGER REFERENCES locations(id) ON DELETE RESTRICT,
                description TEXT,
                created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE INDEX idx_locations_parent ON locations(parent_id);

            CREATE TABLE item_types (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                name        TEXT NOT NULL UNIQUE COLLATE NOCASE,
                description TEXT
            );

            CREATE TABLE custom_fields (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                name         TEXT NOT NULL,
                field_type   TEXT NOT NULL CHECK (field_type IN ('text', 'textarea', 'number', 'date', 'checkbox', 'select', 'url')),
                options      TEXT,
                required     INTEGER NOT NULL DEFAULT 0,
                sort_order   INTEGER NOT NULL DEFAULT 0,
                item_type_id INTEGER REFERENCES item_types(id) ON DELETE CASCADE -- NULL = applies to all types
            );

            CREATE TABLE collections (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                name        TEXT NOT NULL UNIQUE COLLATE NOCASE,
                description TEXT
            );

            CREATE TABLE items (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                name        TEXT NOT NULL,
                brand       TEXT,
                location_id INTEGER REFERENCES locations(id) ON DELETE RESTRICT,
                type_id     INTEGER REFERENCES item_types(id) ON DELETE SET NULL,
                insert_date TEXT NOT NULL DEFAULT (date('now', 'localtime')),
                buy_date    TEXT,
                comment     TEXT,
                updated_at  TEXT
            );
            CREATE INDEX idx_items_location ON items(location_id);
            CREATE INDEX idx_items_type ON items(type_id);

            CREATE TABLE item_collections (
                item_id       INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                collection_id INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
                PRIMARY KEY (item_id, collection_id)
            );

            CREATE TABLE item_field_values (
                item_id  INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                field_id INTEGER NOT NULL REFERENCES custom_fields(id) ON DELETE CASCADE,
                value    TEXT,
                PRIMARY KEY (item_id, field_id)
            );
            SQL,

        // Collections live in a location and group items (an item belongs to at most one collection
        // and shares its location). Free-form tags on items.
        2 => <<<SQL
            ALTER TABLE collections ADD COLUMN location_id INTEGER REFERENCES locations(id) ON DELETE RESTRICT;
            ALTER TABLE items ADD COLUMN collection_id INTEGER REFERENCES collections(id) ON DELETE SET NULL;
            UPDATE items SET collection_id = (SELECT MIN(ic.collection_id) FROM item_collections ic WHERE ic.item_id = items.id);
            DROP TABLE item_collections;
            CREATE INDEX idx_items_collection ON items(collection_id);
            CREATE INDEX idx_collections_location ON collections(location_id);

            CREATE TABLE tags (
                id   INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE COLLATE NOCASE
            );
            CREATE TABLE item_tags (
                item_id INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                tag_id  INTEGER NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
                PRIMARY KEY (item_id, tag_id)
            );
            CREATE INDEX idx_item_tags_tag ON item_tags(tag_id);
            SQL,

        // Location types are validated in PHP now (building, floor, room, shelf, box): rebuild the table
        // without the CHECK constraint. Items get a unique short code for labels / QR codes.
        3 => function (PDO $pdo) {
            $pdo->exec(<<<SQL
                CREATE TABLE locations_new (
                    id          INTEGER PRIMARY KEY AUTOINCREMENT,
                    name        TEXT NOT NULL,
                    type        TEXT NOT NULL,
                    parent_id   INTEGER REFERENCES locations(id) ON DELETE RESTRICT,
                    description TEXT,
                    created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
                );
                INSERT INTO locations_new (id, name, type, parent_id, description, created_at)
                    SELECT id, name, type, parent_id, description, created_at FROM locations;
                DROP TABLE locations;
                ALTER TABLE locations_new RENAME TO locations;
                CREATE INDEX idx_locations_parent ON locations(parent_id);

                ALTER TABLE items ADD COLUMN code TEXT;
                SQL);
            foreach ($pdo->query('SELECT id FROM items')->fetchAll(PDO::FETCH_COLUMN) as $itemId) {
                $pdo->prepare('UPDATE items SET code = ? WHERE id = ?')->execute([item_code_generate($pdo), $itemId]);
            }
            $pdo->exec('CREATE UNIQUE INDEX idx_items_code ON items(code COLLATE NOCASE)');
        },

        // Collections became global inventories sharing all locations: they no longer have a location.
        4 => 'UPDATE collections SET location_id = NULL',

        // Users with roles: admins manage everything; other users are editor or viewer per collection.
        // Locations get an icon and a manual order, item types an image.
        5 => <<<SQL
            CREATE TABLE users (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                username      TEXT NOT NULL UNIQUE COLLATE NOCASE,
                password_hash TEXT NOT NULL,
                is_admin      INTEGER NOT NULL DEFAULT 0,
                created_at    TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE TABLE user_collections (
                user_id       INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                collection_id INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
                role          TEXT NOT NULL CHECK (role IN ('editor', 'viewer')),
                PRIMARY KEY (user_id, collection_id)
            );
            -- the existing admin password becomes the user "admin"
            INSERT INTO users (username, password_hash, is_admin)
                SELECT 'admin', value, 1 FROM settings WHERE key = 'admin_password_hash';
            DELETE FROM settings WHERE key = 'admin_password_hash';

            ALTER TABLE locations ADD COLUMN icon TEXT;
            ALTER TABLE locations ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE item_types ADD COLUMN image TEXT;
            SQL,

        // Icons belong to location types (stored in settings), not to single locations
        6 => 'UPDATE locations SET icon = NULL',

        // Images belong to items (several per item), not to item types
        7 => <<<SQL
            CREATE TABLE item_images (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                item_id    INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                file       TEXT NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE INDEX idx_item_images_item ON item_images(item_id);
            UPDATE item_types SET image = NULL;
            SQL,

        // Location types become editable (name, icon, colour, order). locations.type keeps referencing the key.
        8 => function (PDO $pdo) {
            $pdo->exec('CREATE TABLE location_types (
                key        TEXT PRIMARY KEY,
                name       TEXT NOT NULL UNIQUE COLLATE NOCASE,
                icon       TEXT,
                color      TEXT,
                sort_order INTEGER NOT NULL DEFAULT 0
            )');
            $custom = json_decode((string)$pdo->query("SELECT value FROM settings WHERE key = 'location_type_icons'")->fetchColumn(), true) ?: [];
            $defaults = [
                'building' => ['Building', '🏢', '#64748b'],
                'floor'    => ['Floor', '🧱', '#0d9488'],
                'room'     => ['Room', '🚪', '#0891b2'],
                'shelf'    => ['Shelf', '🗄️', '#7c3aed'],
                'box'      => ['Box', '📦', '#d97706'],
            ];
            $ins = $pdo->prepare('INSERT INTO location_types (key, name, icon, color, sort_order) VALUES (?, ?, ?, ?, ?)');
            $order = 0;
            foreach ($defaults as $key => [$name, $icon, $color]) {
                $ins->execute([$key, $name, $custom[$key] ?? $icon, $color, $order += 10]);
            }
            // any other type already used by a location
            foreach ($pdo->query('SELECT DISTINCT type FROM locations')->fetchAll(PDO::FETCH_COLUMN) as $key) {
                if (!isset($defaults[$key])) {
                    $ins->execute([$key, ucfirst($key), '📍', '#64748b', $order += 10]);
                }
            }
            $pdo->exec("DELETE FROM settings WHERE key = 'location_type_icons'");
        },

        // Users get a display name and an e-mail address (also usable to log in).
        // Items remember the reference of the system they were imported from (Homebox) to avoid duplicates.
        9 => <<<SQL
            ALTER TABLE users ADD COLUMN display_name TEXT;
            ALTER TABLE users ADD COLUMN email TEXT;
            CREATE UNIQUE INDEX idx_users_email ON users(email COLLATE NOCASE) WHERE email IS NOT NULL;
            ALTER TABLE items ADD COLUMN import_ref TEXT;
            CREATE INDEX idx_items_import_ref ON items(import_ref);
            SQL,

        // (was: custom field sub-fields - feature removed; databases that ran it keep an unused custom_fields.parent_id)
        10 => 'SELECT 1',

        // Field kinds are validated in PHP (FIELD_TYPES) so new kinds like "currency" need no schema change:
        // rebuild custom_fields without the CHECK constraint (this also drops the unused parent_id column).
        11 => <<<SQL
            CREATE TABLE custom_fields_new (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                name         TEXT NOT NULL,
                field_type   TEXT NOT NULL,
                options      TEXT,
                required     INTEGER NOT NULL DEFAULT 0,
                sort_order   INTEGER NOT NULL DEFAULT 0,
                item_type_id INTEGER REFERENCES item_types(id) ON DELETE CASCADE -- NULL = applies to all types
            );
            INSERT INTO custom_fields_new (id, name, field_type, options, required, sort_order, item_type_id)
                SELECT id, name, field_type, options, required, sort_order, item_type_id FROM custom_fields;
            DROP TABLE custom_fields;
            ALTER TABLE custom_fields_new RENAME TO custom_fields;
            SQL,

        // Model, quantity, purchase place and purchase price become standard item fields.
        // Values of the global custom fields with these names are moved over, then those custom fields are removed.
        12 => function (PDO $pdo) {
            $pdo->exec('ALTER TABLE items ADD COLUMN model TEXT');
            $pdo->exec('ALTER TABLE items ADD COLUMN quantity REAL');
            $pdo->exec('ALTER TABLE items ADD COLUMN purchase_from TEXT');
            $pdo->exec('ALTER TABLE items ADD COLUMN purchase_price REAL');
            $moves = [
                'model'          => ['model', 'model number'],
                'quantity'       => ['quantity'],
                'purchase_from'  => ['purchased from', 'purchase from'],
                'purchase_price' => ['purchase price'],
            ];
            foreach ($moves as $column => $names) {
                $in = implode(',', array_map(fn($n) => $pdo->quote($n), $names));
                $ids = $pdo->query("SELECT id FROM custom_fields WHERE item_type_id IS NULL AND lower(name) IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
                if (!$ids) {
                    continue;
                }
                $idList = implode(',', array_map('intval', $ids));
                $value = "(SELECT v.value FROM item_field_values v WHERE v.item_id = items.id AND v.field_id IN ($idList) AND trim(v.value) <> '' ORDER BY v.field_id LIMIT 1)";
                $expr = in_array($column, ['quantity', 'purchase_price'], true) ? "CAST(REPLACE($value, ',', '.') AS REAL)" : $value;
                $pdo->exec("UPDATE items SET $column = $expr WHERE $column IS NULL AND $value IS NOT NULL");
                // migrations run with foreign keys off, so the values are removed explicitly
                $pdo->exec("DELETE FROM item_field_values WHERE field_id IN ($idList)");
                $pdo->exec("DELETE FROM custom_fields WHERE id IN ($idList)");
            }
        },

        // Photos get an optional label, and every item with photos has exactly one default photo
        // (initially its current first photo, so thumbnails don't change)
        13 => <<<SQL
            ALTER TABLE item_images ADD COLUMN label TEXT;
            ALTER TABLE item_images ADD COLUMN is_default INTEGER NOT NULL DEFAULT 0;
            UPDATE item_images SET is_default = 1 WHERE id IN (
                SELECT (SELECT i2.id FROM item_images i2 WHERE i2.item_id = i1.item_id ORDER BY i2.sort_order, i2.id LIMIT 1)
                FROM item_images i1 GROUP BY i1.item_id
            );
            SQL,

        // Audit log: who changed what (the username and label are snapshots, kept when the user/item is deleted)
        14 => <<<SQL
            CREATE TABLE audit_log (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                created_at    TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                user_id       INTEGER REFERENCES users(id) ON DELETE SET NULL,
                username      TEXT,
                action        TEXT NOT NULL,
                entity        TEXT NOT NULL,
                entity_id     INTEGER,
                label         TEXT,
                collection_id INTEGER,
                changes       TEXT
            );
            CREATE INDEX idx_audit_entity ON audit_log(entity, entity_id);
            CREATE INDEX idx_audit_created ON audit_log(created_at);
            CREATE INDEX idx_audit_user ON audit_log(user_id);
            SQL,

        // Audit right (history & audit log; initially given to the administrators), colour themes chosen per user
        // (Dark = the former dark mode, Light = the former default colours), and photos for locations
        15 => function (PDO $pdo) {
            $pdo->exec(<<<SQL
                ALTER TABLE users ADD COLUMN can_audit INTEGER NOT NULL DEFAULT 0;
                UPDATE users SET can_audit = 1 WHERE is_admin = 1;

                CREATE TABLE themes (
                    id         INTEGER PRIMARY KEY AUTOINCREMENT,
                    name       TEXT NOT NULL UNIQUE COLLATE NOCASE,
                    css        TEXT NOT NULL DEFAULT '',
                    sort_order INTEGER NOT NULL DEFAULT 0
                );
                ALTER TABLE users ADD COLUMN theme_id INTEGER REFERENCES themes(id) ON DELETE SET NULL;

                CREATE TABLE location_images (
                    id          INTEGER PRIMARY KEY AUTOINCREMENT,
                    location_id INTEGER NOT NULL REFERENCES locations(id) ON DELETE CASCADE,
                    file        TEXT NOT NULL,
                    sort_order  INTEGER NOT NULL DEFAULT 0,
                    label       TEXT,
                    is_default  INTEGER NOT NULL DEFAULT 0,
                    created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
                );
                CREATE INDEX idx_location_images_location ON location_images(location_id);
                SQL);
            $st = $pdo->prepare('INSERT INTO themes (name, css, sort_order) VALUES (?, ?, ?)');
            $st->execute(['Dark', THEME_DARK_CSS, 10]);
            $darkId = (int)$pdo->lastInsertId();
            $st->execute(['Light', THEME_LIGHT_CSS, 20]);
            $pdo->prepare("INSERT INTO settings (key, value) VALUES ('default_theme', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value")
                ->execute([(string)$darkId]);
        },

        // Item types are now called item categories (tables, columns, audit entity and the "type" item field key)
        16 => function (PDO $pdo) {
            $pdo->exec(<<<SQL
                ALTER TABLE item_types RENAME TO item_categories;
                ALTER TABLE items RENAME COLUMN type_id TO category_id;
                ALTER TABLE custom_fields RENAME COLUMN item_type_id TO item_category_id;
                DROP INDEX idx_items_type;
                CREATE INDEX idx_items_category ON items(category_id);
                UPDATE audit_log SET entity = 'item_category' WHERE entity = 'item_type';
                SQL);
            $rename = fn(array $keys): array => array_map(fn($k) => $k === 'type' ? 'category' : $k, $keys);
            $get = $pdo->prepare('SELECT value FROM settings WHERE key = ?');
            $set = $pdo->prepare('UPDATE settings SET value = ? WHERE key = ?');
            foreach (['item_field_order', 'item_field_required', 'label_design_items'] as $key) {
                $get->execute([$key]);
                $value = json_decode((string)$get->fetchColumn(), true);
                if ($key === 'label_design_items' && is_array($value['fields'] ?? null)) {
                    $value['fields'] = $rename($value['fields']);
                } elseif ($key !== 'label_design_items' && is_array($value)) {
                    $value = $rename($value);
                } else {
                    continue;
                }
                $set->execute([json_encode($value), $key]);
            }
        },

        // Items get a free-text type; item_types is the list of predefined types offered as suggestions
        17 => <<<SQL
            CREATE TABLE item_types (
                id   INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE COLLATE NOCASE
            );
            ALTER TABLE items ADD COLUMN type TEXT;
            CREATE INDEX idx_items_type ON items(type COLLATE NOCASE);
            SQL,

        // The "purchase" group became three ordinary fields (grouped by an item field line titled "Purchase");
        // a saved order from before the type field gets it after the model (instead of at the very end)
        18 => function (PDO $pdo) {
            $order = json_decode((string)$pdo->query("SELECT value FROM settings WHERE key = 'item_field_order'")->fetchColumn(), true);
            if (!is_array($order)) {
                return;
            }
            if (($pos = array_search('purchase', $order, true)) !== false) {
                array_splice($order, $pos, 1, ['buy_date', 'purchase_from', 'purchase_price']);
            }
            if (!in_array('type', $order, true)) {
                $pos = array_search('model', $order, true);
                array_splice($order, $pos !== false ? $pos + 1 : count($order), 0, ['type']);
            }
            $pdo->prepare("UPDATE settings SET value = ? WHERE key = 'item_field_order'")->execute([json_encode($order)]);
        },

        // The quantity of an item is at least 1 (default 1)
        19 => 'UPDATE items SET quantity = 1 WHERE quantity IS NULL OR quantity < 1',

        // Items can be sub-items of another item (same location as the parent)
        20 => function (PDO $pdo) {
            $pdo->exec('ALTER TABLE items ADD COLUMN parent_id INTEGER REFERENCES items(id) ON DELETE SET NULL');
            $pdo->exec('CREATE INDEX idx_items_parent ON items(parent_id)');
            // "Part of: <name>" comment lines (Homebox import) become links when the name is unique in the collection
            $find = $pdo->prepare('SELECT id, location_id FROM items WHERE name = ? COLLATE NOCASE AND id <> ? AND collection_id IS ?');
            $set = $pdo->prepare('UPDATE items SET parent_id = ?, location_id = ?, comment = ? WHERE id = ?');
            foreach ($pdo->query("SELECT id, collection_id, comment FROM items WHERE comment LIKE '%Part of: %'")->fetchAll() as $it) {
                $lines = preg_split('/\r\n|\r|\n/', (string)$it['comment']);
                foreach ($lines as $i => $line) {
                    if (!preg_match('/^Part of: (.+)$/', trim($line), $m)) {
                        continue;
                    }
                    $find->execute([trim($m[1]), $it['id'], $it['collection_id']]);
                    $parents = $find->fetchAll();
                    if (count($parents) === 1) {
                        unset($lines[$i]);
                        $comment = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
                        $set->execute([$parents[0]['id'], $parents[0]['location_id'], $comment !== '' ? $comment : null, $it['id']]);
                    }
                    break;
                }
            }
            // the new "Part of" field follows the location in a saved field order
            $order = json_decode((string)$pdo->query("SELECT value FROM settings WHERE key = 'item_field_order'")->fetchColumn(), true);
            if (is_array($order) && !in_array('parent', $order, true)) {
                $pos = array_search('location', $order, true);
                array_splice($order, $pos !== false ? $pos + 1 : count($order), 0, ['parent']);
                $pdo->prepare("UPDATE settings SET value = ? WHERE key = 'item_field_order'")->execute([json_encode($order)]);
            }
        },

        // Items can be inactive (e.g. sold, broken, lent out): kept, but left out of the dashboard statistics
        21 => function (PDO $pdo) {
            $pdo->exec('ALTER TABLE items ADD COLUMN active INTEGER NOT NULL DEFAULT 1');
            $pdo->exec('CREATE INDEX idx_items_active ON items(active)');
            // the new "Active" field follows the ID in a saved field order
            $order = json_decode((string)$pdo->query("SELECT value FROM settings WHERE key = 'item_field_order'")->fetchColumn(), true);
            if (is_array($order) && !in_array('active', $order, true)) {
                $pos = array_search('code', $order, true);
                array_splice($order, $pos !== false ? $pos + 1 : count($order), 0, ['active']);
                $pdo->prepare("UPDATE settings SET value = ? WHERE key = 'item_field_order'")->execute([json_encode($order)]);
            }
        },

        // Failed logins, for brute-force throttling (see login_throttled())
        22 => <<<SQL
            CREATE TABLE login_attempts (
                id         INTEGER PRIMARY KEY,
                ip         TEXT NOT NULL,
                username   TEXT NOT NULL,
                created_at INTEGER NOT NULL
            );
            CREATE INDEX idx_login_attempts_ip ON login_attempts(ip, created_at);
            CREATE INDEX idx_login_attempts_user ON login_attempts(username, created_at);
            SQL,

        // Validity check of date custom fields (expiry dates) with alert mails, see lib/date_alerts.php.
        // Users choose to get the mails (initially the administrators); sent alerts are remembered to mail each once.
        23 => <<<SQL
            ALTER TABLE custom_fields ADD COLUMN validity INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE custom_fields ADD COLUMN warn_days INTEGER NOT NULL DEFAULT 30;
            ALTER TABLE users ADD COLUMN date_alerts INTEGER NOT NULL DEFAULT 0;
            UPDATE users SET date_alerts = 1 WHERE is_admin = 1;
            CREATE TABLE date_alerts_sent (
                item_id  INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                field_id INTEGER NOT NULL REFERENCES custom_fields(id) ON DELETE CASCADE,
                value    TEXT NOT NULL,
                state    TEXT NOT NULL,
                sent_at  TEXT NOT NULL,
                PRIMARY KEY (item_id, field_id)
            );
            SQL,

        // Collections have a kind: items (default) or food. Food items have a best-before date and a quantity unit
        // (and may have a quantity below 1). Sent date alerts are keyed by field ("cf<id>" or "best_before").
        24 => <<<SQL
            ALTER TABLE collections ADD COLUMN kind TEXT NOT NULL DEFAULT 'items';
            ALTER TABLE items ADD COLUMN best_before TEXT;
            ALTER TABLE items ADD COLUMN unit TEXT;
            CREATE INDEX idx_items_best_before ON items(best_before) WHERE best_before IS NOT NULL;
            CREATE TABLE date_alerts_sent_new (
                item_id INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                field   TEXT NOT NULL,
                value   TEXT NOT NULL,
                state   TEXT NOT NULL,
                sent_at TEXT NOT NULL,
                PRIMARY KEY (item_id, field)
            );
            INSERT INTO date_alerts_sent_new (item_id, field, value, state, sent_at)
                SELECT item_id, 'cf' || field_id, value, state, sent_at FROM date_alerts_sent;
            DROP TABLE date_alerts_sent;
            ALTER TABLE date_alerts_sent_new RENAME TO date_alerts_sent;
            SQL,

        // A collection can have a default category for its new items
        25 => 'ALTER TABLE collections ADD COLUMN default_category_id INTEGER REFERENCES item_categories(id) ON DELETE SET NULL',

        // Date-alert recipients are set per location (users or free addresses, inherited by sub-locations)
        // instead of the per-user opt-in. Shopping lists: one per collection, entries optionally linked to an item.
        26 => function (PDO $pdo) {
            $pdo->exec(<<<SQL
                CREATE TABLE location_alert_recipients (
                    id          INTEGER PRIMARY KEY AUTOINCREMENT,
                    location_id INTEGER NOT NULL REFERENCES locations(id) ON DELETE CASCADE,
                    user_id     INTEGER REFERENCES users(id) ON DELETE CASCADE,
                    email       TEXT,
                    CHECK ((user_id IS NULL) <> (email IS NULL))
                );
                CREATE UNIQUE INDEX idx_lar_user ON location_alert_recipients(location_id, user_id) WHERE user_id IS NOT NULL;
                CREATE UNIQUE INDEX idx_lar_email ON location_alert_recipients(location_id, email COLLATE NOCASE) WHERE email IS NOT NULL;

                CREATE TABLE shopping_items (
                    id            INTEGER PRIMARY KEY AUTOINCREMENT,
                    collection_id INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
                    name          TEXT NOT NULL,
                    amount        REAL,
                    unit          TEXT,
                    item_id       INTEGER REFERENCES items(id) ON DELETE SET NULL,
                    done          INTEGER NOT NULL DEFAULT 0,
                    done_at       TEXT,
                    done_by       INTEGER REFERENCES users(id) ON DELETE SET NULL,
                    created_by    INTEGER REFERENCES users(id) ON DELETE SET NULL,
                    created_at    TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
                );
                CREATE INDEX idx_shopping_collection ON shopping_items(collection_id, done);
                CREATE INDEX idx_shopping_item ON shopping_items(item_id);
                SQL);
            try {
                $pdo->exec('ALTER TABLE users DROP COLUMN date_alerts'); // SQLite 3.35+; older versions keep the unused column
            } catch (PDOException $e) {
            }
        },

        // Product data looked up for scanned EAN/UPC barcodes (public databases), see lib/ean.php
        27 => <<<SQL
            CREATE TABLE ean_cache (
                ean        TEXT PRIMARY KEY,
                data       TEXT,            -- JSON of the product, NULL = not found
                fetched_at TEXT NOT NULL
            );
            SQL,

        // Custom fields for all categories can be limited to one collection (NULL = all collections)
        28 => <<<SQL
            ALTER TABLE custom_fields ADD COLUMN collection_id INTEGER REFERENCES collections(id) ON DELETE SET NULL;
            SQL,

        // Item categories decide whether their items can be put on the shopping list (Admin → Item categories)
        29 => <<<SQL
            ALTER TABLE item_categories ADD COLUMN shopping INTEGER NOT NULL DEFAULT 1;
            SQL,

        // Recurring maintenance tasks per item (e.g. "change the battery every 12 months") with a log of when they were done;
        // lending (who has an item, since when, until when); the recycle bin for deleted items (lib/trash.php)
        30 => <<<SQL
            CREATE TABLE maintenance_tasks (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                item_id    INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                name       TEXT NOT NULL,
                every      INTEGER NOT NULL,          -- interval: every N units
                unit       TEXT NOT NULL,             -- day | week | month | year
                next_due   TEXT NOT NULL,             -- YYYY-MM-DD
                last_done  TEXT,
                warn_days  INTEGER NOT NULL DEFAULT 7,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE INDEX idx_maintenance_item ON maintenance_tasks(item_id);
            CREATE TABLE maintenance_log (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                task_id    INTEGER NOT NULL REFERENCES maintenance_tasks(id) ON DELETE CASCADE,
                done_on    TEXT NOT NULL,
                user_id    INTEGER REFERENCES users(id) ON DELETE SET NULL,
                note       TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE INDEX idx_maintenance_log_task ON maintenance_log(task_id);

            CREATE TABLE item_loans (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                item_id     INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                borrower    TEXT NOT NULL,
                lent_on     TEXT NOT NULL,
                due_on      TEXT,                      -- planned return date (optional)
                returned_on TEXT,                      -- NULL = still lent out
                note        TEXT,
                created_by  INTEGER REFERENCES users(id) ON DELETE SET NULL,
                created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE INDEX idx_loans_item ON item_loans(item_id);
            CREATE INDEX idx_loans_open ON item_loans(item_id) WHERE returned_on IS NULL;

            CREATE TABLE trash_items (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                item_id       INTEGER NOT NULL,        -- the deleted item's id (reused on restore)
                code          TEXT,
                name          TEXT NOT NULL,
                collection_id INTEGER,                 -- for the permission check; no foreign key, the snapshot stays as it was
                location_id   INTEGER,
                data          TEXT NOT NULL,           -- JSON snapshot: item row, field values, tags, photos, tasks, loans, …
                deleted_at    TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                deleted_by    INTEGER REFERENCES users(id) ON DELETE SET NULL
            );
            CREATE INDEX idx_trash_deleted ON trash_items(deleted_at);
            SQL,

        // Personal calendar feed (calendar.php): a secret token per user, NULL = no feed
        31 => <<<SQL
            ALTER TABLE users ADD COLUMN ical_token TEXT;
            CREATE UNIQUE INDEX idx_users_ical_token ON users(ical_token) WHERE ical_token IS NOT NULL;
            SQL,

        // Category defaults: a default value per custom field (new items) and default maintenance tasks per category.
        // Weekly change summary mail (opt-in per user). Floor plans: a plan image per location with pins of locations on it.
        32 => <<<SQL
            ALTER TABLE custom_fields ADD COLUMN default_value TEXT;
            CREATE TABLE category_tasks (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                category_id INTEGER NOT NULL REFERENCES item_categories(id) ON DELETE CASCADE,
                name        TEXT NOT NULL,
                every       INTEGER NOT NULL,
                unit        TEXT NOT NULL,
                warn_days   INTEGER NOT NULL DEFAULT 7
            );
            CREATE INDEX idx_category_tasks_category ON category_tasks(category_id);

            ALTER TABLE users ADD COLUMN weekly_digest INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE users ADD COLUMN digest_sent_at TEXT;

            CREATE TABLE location_plans (
                location_id INTEGER PRIMARY KEY REFERENCES locations(id) ON DELETE CASCADE,
                file        TEXT NOT NULL,
                created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE TABLE location_plan_pins (
                plan_id     INTEGER NOT NULL REFERENCES location_plans(location_id) ON DELETE CASCADE,
                location_id INTEGER NOT NULL REFERENCES locations(id) ON DELETE CASCADE,
                x           REAL NOT NULL,             -- position on the image in % (0–100) from the left
                y           REAL NOT NULL,             -- … and from the top
                PRIMARY KEY (plan_id, location_id)
            );
            SQL,

        // Item journal (dated notes), retired items (sold, given away, …), favourites per user,
        // a person in charge per item and per location (inherited by sub-locations), the interface language per user
        33 => <<<SQL
            CREATE TABLE item_journal (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                item_id    INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                entry_date TEXT NOT NULL,             -- YYYY-MM-DD
                text       TEXT NOT NULL,
                user_id    INTEGER REFERENCES users(id) ON DELETE SET NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE INDEX idx_journal_item ON item_journal(item_id);

            ALTER TABLE items ADD COLUMN retired_on TEXT;      -- NULL = in use
            ALTER TABLE items ADD COLUMN retired_how TEXT;     -- key of RETIRE_HOW
            ALTER TABLE items ADD COLUMN retired_note TEXT;
            ALTER TABLE items ADD COLUMN retired_price REAL;   -- sale price (optional)

            CREATE TABLE favourite_items (
                user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                item_id    INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                PRIMARY KEY (user_id, item_id)
            );
            CREATE TABLE favourite_locations (
                user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                location_id INTEGER NOT NULL REFERENCES locations(id) ON DELETE CASCADE,
                created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                PRIMARY KEY (user_id, location_id)
            );

            ALTER TABLE items ADD COLUMN owner_id INTEGER REFERENCES users(id) ON DELETE SET NULL;
            ALTER TABLE locations ADD COLUMN owner_id INTEGER REFERENCES users(id) ON DELETE SET NULL;
            CREATE INDEX idx_items_owner ON items(owner_id);

            ALTER TABLE users ADD COLUMN lang TEXT;            -- '' / NULL = English
            SQL,

        // Translations edited in Admin → Translations (they win over lang/translations.php), and the untranslated
        // texts collected while browsing in another language (lib/i18n.php)
        34 => <<<SQL
            CREATE TABLE i18n_texts (
                en         TEXT PRIMARY KEY,
                de         TEXT,
                fr         TEXT,
                updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                updated_by INTEGER REFERENCES users(id) ON DELETE SET NULL
            );
            CREATE TABLE i18n_missing (
                en        TEXT PRIMARY KEY,
                page      TEXT,                       -- where it was last seen
                seen      INTEGER NOT NULL DEFAULT 1,
                last_seen TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                ignored   INTEGER NOT NULL DEFAULT 0
            );
            SQL,

        // Per item category: which item page features are offered (CATEGORY_FEATURES in lib/helpers.php)
        35 => <<<SQL
            ALTER TABLE item_categories ADD COLUMN feat_subitems INTEGER NOT NULL DEFAULT 1;
            ALTER TABLE item_categories ADD COLUMN feat_maintenance INTEGER NOT NULL DEFAULT 1;
            ALTER TABLE item_categories ADD COLUMN feat_lending INTEGER NOT NULL DEFAULT 1;
            ALTER TABLE item_categories ADD COLUMN feat_retire INTEGER NOT NULL DEFAULT 1;
            SQL,

        // … and the journal
        36 => 'ALTER TABLE item_categories ADD COLUMN feat_journal INTEGER NOT NULL DEFAULT 1',

        // Saved item filters (per user, or shared), guest pages of items (public, by token), missing items
        37 => <<<SQL
            CREATE TABLE saved_filters (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id      INTEGER REFERENCES users(id) ON DELETE CASCADE, -- the owner
                shared       INTEGER NOT NULL DEFAULT 0,                     -- 1 = every user sees it
                name         TEXT NOT NULL,
                query        TEXT NOT NULL,                                  -- the items page query string
                on_dashboard INTEGER NOT NULL DEFAULT 0,
                created_at   TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE INDEX idx_saved_filters_user ON saved_filters(user_id);

            ALTER TABLE items ADD COLUMN guest_token TEXT;   -- NULL = no guest page
            ALTER TABLE items ADD COLUMN guest_text TEXT;    -- Markdown shown to guests
            CREATE UNIQUE INDEX idx_items_guest_token ON items(guest_token) WHERE guest_token IS NOT NULL;
            ALTER TABLE custom_fields ADD COLUMN guest_visible INTEGER NOT NULL DEFAULT 0;

            ALTER TABLE items ADD COLUMN missing_since TEXT; -- NULL = where it should be
            ALTER TABLE items ADD COLUMN missing_by INTEGER REFERENCES users(id) ON DELETE SET NULL;
            SQL,

        // A missing item that is moved anywhere (item form, bulk edit, scanner, sub-item following its parent) counts as found
        38 => <<<SQL
            CREATE TRIGGER items_found_when_moved AFTER UPDATE OF location_id ON items
            WHEN NEW.missing_since IS NOT NULL AND NEW.location_id IS NOT OLD.location_id
            BEGIN
                UPDATE items SET missing_since = NULL, missing_by = NULL WHERE id = NEW.id;
            END;
            SQL,

        // Guest pages per item category (CATEGORY_FEATURES)
        39 => 'ALTER TABLE item_categories ADD COLUMN feat_guest INTEGER NOT NULL DEFAULT 1',

        // Packing lists (lib/packing.php), reservations of items (lib/maintenance.php, with lending), costs of maintenance work
        40 => <<<SQL
            CREATE TABLE packing_lists (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                name       TEXT NOT NULL,
                note       TEXT,
                created_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE TABLE packing_list_items (
                list_id    INTEGER NOT NULL REFERENCES packing_lists(id) ON DELETE CASCADE,
                item_id    INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                packed     INTEGER NOT NULL DEFAULT 0,
                sort_order INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (list_id, item_id)
            );
            CREATE TABLE reservations (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                item_id    INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
                who        TEXT NOT NULL,
                from_date  TEXT NOT NULL,
                to_date    TEXT NOT NULL,
                note       TEXT,
                created_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE INDEX idx_reservations_item ON reservations(item_id, from_date);
            ALTER TABLE maintenance_log ADD COLUMN cost REAL;
            ALTER TABLE maintenance_log ADD COLUMN supplier TEXT;
            SQL,

        // Read-only share links of packing lists and saved filters (share.php); a log of food use (food_stats.php)
        41 => <<<SQL
            ALTER TABLE packing_lists ADD COLUMN share_token TEXT;
            ALTER TABLE saved_filters ADD COLUMN share_token TEXT;
            CREATE UNIQUE INDEX idx_packing_share ON packing_lists(share_token) WHERE share_token IS NOT NULL;
            CREATE UNIQUE INDEX idx_filters_share ON saved_filters(share_token) WHERE share_token IS NOT NULL;
            CREATE TABLE food_usage (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                item_id     INTEGER REFERENCES items(id) ON DELETE SET NULL,
                name        TEXT NOT NULL,                -- the item's name then (kept when the item is deleted)
                category_id INTEGER,
                amount      REAL,                         -- what was used
                unit        TEXT,
                used_up     INTEGER NOT NULL DEFAULT 0,   -- 1 = "Used up" (nothing left)
                best_before TEXT,                         -- the item's best-before date at that moment
                used_on     TEXT NOT NULL,                -- YYYY-MM-DD
                user_id     INTEGER REFERENCES users(id) ON DELETE SET NULL
            );
            CREATE INDEX idx_food_usage_date ON food_usage(used_on);
            SQL,

        // Product barcodes move from the item ID into the EAN custom field (lib/ean.php): items whose ID is a barcode and
        // to which an EAN field applies get the barcode in that field and a generated ID. Old labels / links with the
        // barcode still find the item (item.php). Items without an EAN field keep the barcode as their ID.
        42 => function (PDO $pdo) {
            require_once __DIR__ . '/ean.php';
            $fields = array_values(array_filter(
                $pdo->query('SELECT id, name, item_category_id, collection_id FROM custom_fields ORDER BY item_category_id IS NOT NULL, sort_order, id')->fetchAll(PDO::FETCH_ASSOC),
                fn($f) => ean_field_name_matches((string)$f['name'])));
            if (!$fields) {
                return;
            }
            $value = $pdo->prepare('SELECT value FROM item_field_values WHERE item_id = ? AND field_id = ?');
            $setValue = $pdo->prepare('INSERT OR REPLACE INTO item_field_values (item_id, field_id, value) VALUES (?, ?, ?)');
            $setCode = $pdo->prepare('UPDATE items SET code = ? WHERE id = ?');
            $log = $pdo->prepare("INSERT INTO audit_log (username, action, entity, entity_id, label, collection_id, changes) VALUES ('system', 'update', 'item', ?, ?, ?, ?)");
            foreach ($pdo->query('SELECT id, code, name, category_id, collection_id FROM items')->fetchAll(PDO::FETCH_ASSOC) as $it) {
                $ean = (string)$it['code'];
                if (!ean_valid($ean)) {
                    continue;
                }
                // the item's EAN field, like custom_field_applies()
                $field = null;
                foreach ($fields as $f) {
                    if ($f['item_category_id'] !== null ? (int)$f['item_category_id'] === (int)$it['category_id'] && $it['category_id'] !== null
                        : $f['collection_id'] === null || (int)$f['collection_id'] === (int)$it['collection_id'] && $it['collection_id'] !== null) {
                        $field = $f;
                        break;
                    }
                }
                if (!$field) {
                    continue;
                }
                $value->execute([$it['id'], $field['id']]);
                $old = preg_replace('/[\s-]/', '', trim((string)$value->fetchColumn()));
                if ($old !== '' && $old !== $ean) {
                    continue; // the EAN field already holds another barcode: keep the ID, so neither is lost
                }
                $code = item_code_generate($pdo);
                $setValue->execute([$it['id'], $field['id'], $ean]);
                $setCode->execute([$code, $it['id']]);
                $log->execute([$it['id'], mb_substr((string)$it['name'], 0, 255), $it['collection_id'],
                    json_encode(['ID' => [$ean, $code], $field['name'] => [$old, $ean]], JSON_UNESCAPED_UNICODE)]);
            }
        },

        // Category custom fields "Brand" and "Quantity" (food) duplicate standard item data: "Brand" values move into the
        // item's Brand (where that is empty; a different brand stays in the item's comment), "Quantity" (a number filled
        // from the barcode databases) was the package size, also in the "Package" field, not the stock Qty: it is dropped.
        // Remembered list columns of these fields (items list, contents sheets) switch to the standard Brand or go.
        43 => function (PDO $pdo) {
            $fields = $pdo->query("SELECT id, name, field_type FROM custom_fields WHERE item_category_id IS NOT NULL
                                   AND (lower(trim(name)) = 'brand' OR (lower(trim(name)) = 'quantity' AND field_type = 'number'))")->fetchAll(PDO::FETCH_ASSOC);
            if (!$fields) {
                return;
            }
            $log = $pdo->prepare("INSERT INTO audit_log (username, action, entity, entity_id, label, collection_id, changes) VALUES ('system', 'update', 'item', ?, ?, ?, ?)");
            $changes = []; // item id => [label => [old, new]]
            $items = [];
            $columnKey = []; // list column key ("f<id>") => replacement ('brand' or null)
            foreach ($fields as $f) {
                $isBrand = strtolower(trim($f['name'])) === 'brand';
                $columnKey['f' . (int)$f['id']] = $isBrand ? 'brand' : null;
                $rows = $pdo->query('SELECT i.id, i.name, i.brand, i.comment, i.collection_id, v.value FROM item_field_values v JOIN items i ON i.id = v.item_id
                                     WHERE v.field_id = ' . (int)$f['id'] . " AND trim(v.value) <> ''")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $r) {
                    $id = (int)$r['id'];
                    $items[$id] = $r;
                    $value = trim((string)$r['value']);
                    $changes[$id][$f['name'] . ' (custom field)'] = [$value, ''];
                    if (!$isBrand) {
                        continue;
                    }
                    $current = trim((string)$r['brand']);
                    if ($current === '') {
                        $pdo->prepare('UPDATE items SET brand = ? WHERE id = ?')->execute([$value, $id]);
                        $changes[$id]['Brand'] = ['', $value];
                    } elseif (mb_strtolower($current) !== mb_strtolower($value)) {
                        $note = 'Brand (custom field): ' . $value;
                        $comment = trim((string)$r['comment']);
                        $pdo->prepare('UPDATE items SET comment = ? WHERE id = ?')->execute([$comment !== '' ? $comment . "\n" . $note : $note, $id]);
                        $changes[$id]['Comment'] = [$comment, $comment !== '' ? $comment . "\n" . $note : $note];
                    }
                }
                // migrations run with foreign keys off, so the values are removed explicitly
                $pdo->exec('DELETE FROM item_field_values WHERE field_id = ' . (int)$f['id']);
                $pdo->exec('DELETE FROM custom_fields WHERE id = ' . (int)$f['id']);
            }
            foreach ($changes as $id => $c) {
                $log->execute([$id, mb_substr((string)$items[$id]['name'], 0, 255), $items[$id]['collection_id'], json_encode($c, JSON_UNESCAPED_UNICODE)]);
            }
            // remembered columns: items_cols_u<user> = [keys], sheet_cols_<loc> = [keys], sheet_options_<loc> = {"cols": [keys], …}
            $set = $pdo->prepare('UPDATE settings SET value = ? WHERE key = ?');
            $fix = fn(array $cols) => array_values(array_unique(array_filter(array_map(fn($c) => array_key_exists($c, $columnKey) ? $columnKey[$c] : $c, $cols), 'is_string')));
            foreach ($pdo->query("SELECT key, value FROM settings WHERE key LIKE 'items_cols_u%' OR key LIKE 'sheet_cols_%' OR key LIKE 'sheet_options_%'")->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $v = json_decode((string)$s['value'], true);
                if (is_array($v) && array_is_list($v)) {
                    $set->execute([json_encode($fix($v)), $s['key']]);
                } elseif (is_array($v) && is_array($v['cols'] ?? null)) {
                    $v['cols'] = $fix($v['cols']);
                    $set->execute([json_encode($v), $s['key']]);
                }
            }
        },

        // A custom field can have a comment (Admin → Custom fields), shown as a hint under the field in the item form
        44 => <<<SQL
            ALTER TABLE custom_fields ADD COLUMN comment TEXT;
            SQL,

        // Picture library (Admin → Picture library): default images that can be added to items in the item form.
        // The item gets its own copy of the file; the files live in the photo folder like all other photos.
        45 => <<<SQL
            CREATE TABLE library_images (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                file        TEXT NOT NULL,
                name        TEXT NOT NULL,
                category_id INTEGER REFERENCES item_categories(id) ON DELETE SET NULL, -- NULL = offered for every category
                created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            SQL,

        // Custom fields with several values (custom_fields.multiple: text, URL, IP, MAC, NIC), stored as a JSON list in the
        // one value row; the kind NIC (network interface) is always a JSON list of {"type": "LAN"|"WLAN"|"VPN", "ip": "", "mac": ""}
        // (lib/helpers.php field_entries()). Two views list the single values for SQL:
        //   item_field_entries: every value of the fields other than NIC (one row per entry of a list field)
        //   item_addresses:     every IP / MAC address of IP, MAC and NIC fields (nic = the NIC's type, else NULL)
        // A list field may still hold a plain value (written before it had several values, or by the barcode lookup).
        46 => <<<SQL
            ALTER TABLE custom_fields ADD COLUMN multiple INTEGER NOT NULL DEFAULT 0;

            CREATE VIEW item_field_entries AS
                SELECT v.item_id, v.field_id, f.field_type, v.value
                  FROM item_field_values v JOIN custom_fields f ON f.id = v.field_id
                 WHERE f.field_type <> 'nic' AND f.multiple = 0 AND COALESCE(v.value, '') <> ''
                UNION ALL
                SELECT v.item_id, v.field_id, f.field_type, CAST(j.value AS TEXT)
                  FROM item_field_values v JOIN custom_fields f ON f.id = v.field_id
                  JOIN json_each(CASE WHEN json_valid(v.value) AND json_type(v.value) = 'array' THEN v.value ELSE json_array(v.value) END) j
                 WHERE f.field_type <> 'nic' AND f.multiple = 1 AND COALESCE(v.value, '') <> '' AND COALESCE(CAST(j.value AS TEXT), '') <> '';

            CREATE VIEW item_addresses AS
                SELECT e.item_id, e.field_id, e.field_type AS kind, e.value, NULL AS nic
                  FROM item_field_entries e WHERE e.field_type IN ('ip', 'mac')
                UNION ALL
                SELECT v.item_id, v.field_id, k.kind, json_extract(j.value, '$.' || k.kind), json_extract(j.value, '$.type')
                  FROM item_field_values v JOIN custom_fields f ON f.id = v.field_id
                  JOIN json_each(CASE WHEN json_valid(v.value) AND json_type(v.value) = 'array' THEN v.value ELSE '[]' END) j
                  JOIN (SELECT 'ip' AS kind UNION ALL SELECT 'mac') k
                 WHERE f.field_type = 'nic' AND json_type(j.value) = 'object' AND COALESCE(json_extract(j.value, '$.' || k.kind), '') <> '';
            SQL,

        // The custom fields IP-LAN, MAC-LAN, IP-WLAN and MAC-WLAN of a category become one NIC field "NIC" with several
        // values: per item a LAN NIC (when it had a LAN IP or MAC) and a WLAN NIC (likewise); no IP = DHCP. The four fields
        // go, also from remembered list columns; items in the recycle bin are converted too, so they come back with their NICs.
        47 => function (PDO $pdo) {
            $fields = $pdo->query("SELECT * FROM custom_fields WHERE item_category_id IS NOT NULL AND field_type IN ('ip', 'mac')
                                   AND lower(replace(replace(trim(name), ' ', ''), '_', '-')) IN ('ip-lan', 'mac-lan', 'ip-wlan', 'mac-wlan')")->fetchAll(PDO::FETCH_ASSOC);
            $byCategory = [];
            foreach ($fields as $f) {
                [$kind, $type] = explode('-', strtolower(str_replace([' ', '_'], ['', '-'], trim($f['name']))));
                if ($f['field_type'] === $kind) { // "IP-LAN" must be an IP field, "MAC-…" a MAC field
                    $byCategory[(int)$f['item_category_id']][strtoupper($type)][$kind] = $f;
                }
            }
            // the values of one field (a list when it had several values), and one item's NICs from its four fields
            $list = function (?string $v, array $f): array {
                $v = trim((string)$v);
                $d = !empty($f['multiple']) ? json_decode($v, true) : null;
                return $v === '' ? [] : (is_array($d) ? array_values(array_filter(array_map('strval', $d), fn($x) => trim($x) !== '')) : [$v]);
            };
            $nics = function (array $types, callable $value) use ($list): array {
                $out = [];
                foreach (['LAN', 'WLAN'] as $type) {
                    $ips = isset($types[$type]['ip']) ? $list($value($types[$type]['ip']), $types[$type]['ip']) : [];
                    $macs = isset($types[$type]['mac']) ? $list($value($types[$type]['mac']), $types[$type]['mac']) : [];
                    for ($n = 0; $n < max(count($ips), count($macs)); $n++) { // several values: paired in their order
                        $out[] = ['type' => $type, 'ip' => $ips[$n] ?? '', 'mac' => $macs[$n] ?? ''];
                    }
                }
                return $out;
            };
            $text = fn(array $nics): string => implode('; ', array_map(fn($e) => implode(', ', array_filter([$e['type'], $e['ip'] !== '' ? $e['ip'] : 'DHCP', $e['mac']])), $nics));
            $json = fn(array $nics): string => json_encode($nics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $log = $pdo->prepare("INSERT INTO audit_log (username, action, entity, entity_id, label, collection_id, changes) VALUES ('system', ?, ?, ?, ?, ?, ?)");
            $remap = [];

            foreach ($byCategory as $categoryId => $types) {
                $old = array_merge(...array_map('array_values', array_values($types))); // the field rows
                $oldIds = array_map(fn($f) => (int)$f['id'], $old);
                $ipHttps = array_filter($old, fn($f) => $f['field_type'] === 'ip' && trim((string)$f['options']) === 'https');
                $pdo->prepare("INSERT INTO custom_fields (name, field_type, options, required, sort_order, item_category_id, guest_visible, multiple)
                               VALUES ('NIC', 'nic', ?, 0, ?, ?, ?, 1)")
                    ->execute([$ipHttps ? 'https' : null, min(array_column($old, 'sort_order')), $categoryId, max(array_column($old, 'guest_visible'))]);
                $nicId = (int)$pdo->lastInsertId();
                $log->execute(['create', 'custom_field', $nicId, 'NIC', null, json_encode(['Name' => ['', 'NIC'], 'Kind' => ['', 'Network interface (NIC)'],
                    'Multiple values' => ['', 'Yes'], 'Converted from' => ['', implode(', ', array_column($old, 'name'))]], JSON_UNESCAPED_UNICODE)]);

                // items
                $values = [];
                foreach ($pdo->query('SELECT item_id, field_id, value FROM item_field_values WHERE field_id IN (' . implode(',', $oldIds) . ')') as $r) {
                    $values[(int)$r['item_id']][(int)$r['field_id']] = $r['value'];
                }
                $insert = $pdo->prepare('INSERT OR REPLACE INTO item_field_values (item_id, field_id, value) VALUES (?, ?, ?)');
                foreach ($values as $itemId => $vals) {
                    $list_ = $nics($types, fn($f) => $vals[(int)$f['id']] ?? null);
                    if (!$list_) {
                        continue;
                    }
                    $insert->execute([$itemId, $nicId, $json($list_)]);
                    $changes = [];
                    foreach ($old as $f) {
                        if (trim((string)($vals[(int)$f['id']] ?? '')) !== '') {
                            $changes[$f['name']] = [implode('; ', $list((string)$vals[(int)$f['id']], $f)), ''];
                        }
                    }
                    $changes['NIC'] = ['', $text($list_)];
                    $item = $pdo->query('SELECT name, collection_id FROM items WHERE id = ' . $itemId)->fetch(PDO::FETCH_ASSOC);
                    $log->execute(['update', 'item', $itemId, (string)($item['name'] ?? ''), $item['collection_id'] ?? null, json_encode($changes, JSON_UNESCAPED_UNICODE)]);
                }

                // recycle bin snapshots: the four fields' values → one NIC value
                foreach ($pdo->query('SELECT id, data FROM trash_items')->fetchAll(PDO::FETCH_ASSOC) as $t) {
                    $snap = json_decode((string)$t['data'], true);
                    $fv = is_array($snap['fields'] ?? null) ? $snap['fields'] : [];
                    $vals = [];
                    foreach ($fv as $e) {
                        $vals[(int)($e['field_id'] ?? 0)] = $e['value'] ?? null;
                    }
                    $list_ = $nics($types, fn($f) => $vals[(int)$f['id']] ?? null);
                    if (!$list_) {
                        continue;
                    }
                    $snap['fields'] = array_values(array_filter($fv, fn($e) => !in_array((int)($e['field_id'] ?? 0), $oldIds, true)));
                    $snap['fields'][] = ['field_id' => $nicId, 'value' => $json($list_)];
                    $pdo->prepare('UPDATE trash_items SET data = ? WHERE id = ?')->execute([json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $t['id']]);
                }

                // the old fields (migrations run without foreign keys: their values are deleted explicitly)
                $pdo->exec('DELETE FROM item_field_values WHERE field_id IN (' . implode(',', $oldIds) . ')');
                $pdo->exec('DELETE FROM custom_fields WHERE id IN (' . implode(',', $oldIds) . ')');
                foreach ($old as $f) {
                    $log->execute(['delete', 'custom_field', (int)$f['id'], $f['name'], null, json_encode(['Name' => [$f['name'], ''], 'Converted into' => ['', 'NIC']], JSON_UNESCAPED_UNICODE)]);
                    $remap['f' . $f['id']] = 'f' . $nicId;
                }
            }

            // remembered list columns (items list, contents sheets): the old fields' columns become the NIC column
            if ($remap) {
                $fix = fn(array $cols) => array_values(array_unique(array_map(fn($c) => is_string($c) && isset($remap[$c]) ? $remap[$c] : $c, $cols)));
                $set = $pdo->prepare('UPDATE settings SET value = ? WHERE key = ?');
                foreach ($pdo->query("SELECT key, value FROM settings WHERE key LIKE 'items_cols_u%' OR key LIKE 'sheet_cols_%' OR key LIKE 'sheet_options_%'")->fetchAll(PDO::FETCH_ASSOC) as $s) {
                    $v = json_decode((string)$s['value'], true);
                    if (is_array($v) && array_is_list($v)) {
                        $set->execute([json_encode($fix($v)), $s['key']]);
                    } elseif (is_array($v) && is_array($v['cols'] ?? null)) {
                        $v['cols'] = $fix($v['cols']);
                        $set->execute([json_encode($v), $s['key']]);
                    }
                }
            }
        },

        // "Content in description" (Admin → Locations): the location's content is written in its description, it takes no
        // items and counts as one item. The pages refuse such a location with a message; the triggers are the safety net.
        // (A migration that rebuilds the items table must create these triggers again.)
        48 => <<<SQL
            ALTER TABLE locations ADD COLUMN content_in_description INTEGER NOT NULL DEFAULT 0;

            CREATE TRIGGER items_location_takes_items_insert BEFORE INSERT ON items
                WHEN NEW.location_id IS NOT NULL AND (SELECT content_in_description FROM locations WHERE id = NEW.location_id) = 1
                BEGIN SELECT RAISE(ABORT, 'This location takes no items: its content is in the description.'); END;

            CREATE TRIGGER items_location_takes_items_update BEFORE UPDATE OF location_id ON items
                WHEN NEW.location_id IS NOT NULL AND NEW.location_id IS NOT OLD.location_id
                     AND (SELECT content_in_description FROM locations WHERE id = NEW.location_id) = 1
                BEGIN SELECT RAISE(ABORT, 'This location takes no items: its content is in the description.'); END;
            SQL,
    ];

    $current = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($current >= max(array_keys($migrations))) {
        return;
    }

    // Table rebuilds need foreign keys off; they are checked again before committing.
    $pdo->exec('PRAGMA foreign_keys = OFF');
    try {
        foreach ($migrations as $version => $migration) {
            if ($version <= $current) {
                continue;
            }
            $pdo->beginTransaction();
            try {
                is_callable($migration) ? $migration($pdo) : $pdo->exec($migration);
                if ($pdo->query('PRAGMA foreign_key_check')->fetch()) {
                    throw new RuntimeException("Migration $version broke foreign key integrity.");
                }
                $pdo->exec('PRAGMA user_version = ' . (int)$version);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }
    } finally {
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
}

/** Random, unambiguous 6-character code (no 0/O, 1/I) that no item uses yet. */
function item_code_generate(?PDO $pdo = null): string
{
    $pdo ??= db();
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $st = $pdo->prepare('SELECT 1 FROM items WHERE code = ? COLLATE NOCASE');
        $st->execute([$code]);
    } while ($st->fetchColumn());
    return $code;
}
