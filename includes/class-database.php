<?php
/**
 * Writes the site's tables to SQL files and reads them back, in small steps.
 *
 * Every statement is on one line, so a file can be read line by line. It can also be imported by hand with any
 * MySQL tool.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions -- whole tables are copied and streamed to local files

class CYBS3_Database {

    /**
     * Names of the tables a restore works with: "n" = imported, not in use yet, "o" = replaced, about to be removed.
     * Two sites can share a database, so the names differ from site to site.
     */
    private static function temporary($kind) {
        global $wpdb;
        return 'cybs3' . $kind . '_' . substr(md5($wpdb->prefix), 0, 8) . '_';
    }

    /** Keys WordPress keeps in the options table when wp-config.php has none. They protect sign-ins and the storage key. */
    const SALTS = "'secret_key', 'auth_key', 'auth_salt', 'secure_auth_key', 'secure_auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt'";

    /** Settings for this connection that make a dump independent of the server's own. Returns the previous ones. */
    private static function begin() {
        global $wpdb;
        $old = $wpdb->get_row('SELECT @@SESSION.sql_mode m, @@SESSION.time_zone z, @@SESSION.foreign_key_checks f');
        $wpdb->query("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', time_zone = '+00:00', foreign_key_checks = 0");
        return $old;
    }

    private static function end($old) {
        global $wpdb;
        $wpdb->query($wpdb->prepare('SET SESSION sql_mode = %s, time_zone = %s, foreign_key_checks = %d', $old->m, $old->z, $old->f));
    }

    /** Runs a statement as it is: wpdb::query() would inspect and slow down every large insert. @return string error or '' */
    private static function run($sql) {
        global $wpdb;
        $db = $wpdb->dbh;
        if ($db instanceof mysqli) {
            return mysqli_query($db, $sql) === false ? mysqli_error($db) : '';
        }
        return $wpdb->query($sql) === false ? ($wpdb->last_error !== '' ? $wpdb->last_error : 'error') : '';
    }

    private static function name($table) {
        return '`' . str_replace('`', '``', $table) . '`';
    }

    /** Tables of this site. Another WordPress in the same database whose prefix begins like ours is left out. */
    public static function tables() {
        global $wpdb;
        $all = $wpdb->get_col($wpdb->prepare(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME",
            $wpdb->esc_like($wpdb->prefix) . '%'
        ));
        $others = array();
        foreach ($all as $table) {
            $prefix = substr($table, 0, -7);
            if (substr($table, -7) === 'options' && $prefix !== $wpdb->prefix && in_array($prefix . 'posts', $all, true) && in_array($prefix . 'users', $all, true)) {
                $others[] = $prefix;
            }
        }
        return array_values(array_filter($all, function ($table) use ($others) {
            foreach ($others as $prefix) {
                if (strpos($table, $prefix) === 0) {
                    return false;
                }
            }
            return true;
        }));
    }

    /* ==== writing ======================================================== */

    /**
     * Adds rows to $file for a few seconds, or until the file is large enough.
     *
     * @param array $db tables, table (index of the current one), cursor, limit (rows at a time), length (bytes of $file that count)
     * @return bool true when all tables are finished
     * @throws CYBS3_Job_Error
     */
    public static function dump(&$db, $file, $seconds, $max_bytes) {
        // Whatever an interrupted step wrote after the last saved position is cut off.
        $fh = fopen($file, 'c');
        if (!$fh || !ftruncate($fh, $db['length'])) {
            throw new CYBS3_Job_Error(__('Could not write to the temporary folder on this server.', 'cyberin-s3-block-storage'));
        }
        fclose($fh);
        $gz  = gzopen($file, 'ab6');
        $old = self::begin();
        $ok  = true;
        try {
            if ($db['length'] === 0) {
                $ok = gzwrite($gz, "SET NAMES utf8mb4;\nSET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', time_zone = '+00:00', foreign_key_checks = 0;\n") !== false;
            }
            $end  = microtime(true) + $seconds;
            $raw  = 0;
            while ($ok && isset($db['tables'][$db['table']]) && microtime(true) < $end && $raw < $max_bytes) {
                $sql  = self::dump_some($db);
                $raw += strlen($sql);
                $ok   = $sql === '' || gzwrite($gz, $sql) === strlen($sql);
            }
        } finally {
            self::end($old);
            $ok = gzclose($gz) && $ok;
        }
        if (!$ok) {
            throw new CYBS3_Job_Error(__('The disk of this server is full.', 'cyberin-s3-block-storage'));
        }
        clearstatcache();
        $db['length'] = filesize($file);
        return !isset($db['tables'][$db['table']]);
    }

    /** The structure of the current table, or its next rows. */
    private static function dump_some(&$db) {
        global $wpdb;
        $table = $db['tables'][$db['table']];
        $sql   = '';
        if ($db['cursor'] === null) {
            $create = $wpdb->get_row('SHOW CREATE TABLE ' . self::name($table), ARRAY_N);
            if (!$create) {
                $db['table']++; // removed since the backup began
                return '';
            }
            // Line breaks inside of texts are written as \n by the server, so these are only layout.
            $sql = 'DROP TABLE IF EXISTS ' . self::name($table) . ";\n" . str_replace(array("\r", "\n"), ' ', $create[1]) . ";\n";
            $db['cursor'] = '';
            $db['limit']  = 10;
        }

        $columns = array();
        foreach ($wpdb->get_results('SHOW COLUMNS FROM ' . self::name($table)) as $c) {
            if (!preg_match('/(VIRTUAL|STORED|PERSISTENT)( GENERATED)?$/i', $c->Extra)) {
                $columns[$c->Field] = preg_match('/^(tiny|small|medium|big)?int|^(decimal|float|double|bit)/i', $c->Type) ? 'number'
                    : (preg_match('/blob|binary|geometry|point|linestring|polygon/i', $c->Type) ? 'binary' : 'text');
            }
        }
        $keys  = $wpdb->get_col('SHOW KEYS FROM ' . self::name($table) . " WHERE Key_name = 'PRIMARY'", 4);
        $key   = count($keys) === 1 && isset($columns[$keys[0]]) ? $keys[0] : null;
        $limit = $db['limit'];

        $where = array();
        if ($table === $wpdb->options) {
            // Short-lived data, and the storage connection: its key can only be read on this site.
            $where[] = "option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND option_name NOT LIKE 'cybs3\\_backup%' AND option_name <> 'cybs3_connection' AND option_name NOT IN (" . self::SALTS . ')';
        }
        if ($key !== null && $db['cursor'] !== '') {
            $where[] = self::name($key) . ' > ' . $db['cursor'];
        }
        $rows = $wpdb->get_results(
            'SELECT ' . implode(', ', array_map(array(__CLASS__, 'name'), array_keys($columns))) . ' FROM ' . self::name($table)
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ($key !== null ? ' ORDER BY ' . self::name($key) . ' LIMIT ' . $limit : ' LIMIT ' . (int) $db['cursor'] . ', ' . $limit),
            ARRAY_N
        );
        if ($wpdb->last_error !== '') {
            throw new CYBS3_Job_Error(__('A database table could not be read:', 'cyberin-s3-block-storage') . ' ' . $table);
        }

        $kinds  = array_values($columns);
        $start  = 'INSERT INTO ' . self::name($table) . ' (' . implode(', ', array_map(array(__CLASS__, 'name'), array_keys($columns))) . ') VALUES ';
        $values = '';
        $last   = null;
        foreach ($rows as $row) {
            foreach ($row as $i => $value) {
                $row[$i] = self::literal($value, $kinds[$i]);
            }
            $last    = $row;
            $values .= ($values === '' ? '' : ',') . '(' . implode(',', $row) . ')';
            if (strlen($values) > 500 * KB_IN_BYTES) {
                $sql   .= $start . $values . ";\n";
                $values = '';
            }
        }
        if ($values !== '') {
            $sql .= $start . $values . ";\n";
        }

        if (count($rows) < $limit) {
            $db['table']++;
            $db['cursor'] = null;
        } else {
            $db['cursor'] = $key !== null ? $last[array_search($key, array_keys($columns), true)] : (string) ((int) $db['cursor'] + $limit);
        }
        // As many rows at a time as fit well into memory.
        if (strlen($sql) < MB_IN_BYTES) {
            $db['limit'] = min(2000, $limit * 2);
        } elseif (strlen($sql) > 4 * MB_IN_BYTES) {
            $db['limit'] = max(1, (int) ($limit / 4));
        }
        $wpdb->flush();
        $wpdb->queries = array(); // only filled when SAVEQUERIES is on
        return $sql;
    }

    private static function literal($value, $kind) {
        global $wpdb;
        if ($value === null) {
            return 'NULL';
        }
        if ($kind === 'number' && is_numeric($value)) {
            return $value;
        }
        if ($kind === 'binary' && $value !== '') {
            return '0x' . bin2hex($value);
        }
        return "'" . $wpdb->remove_placeholder_escape($wpdb->_real_escape($value)) . "'";
    }

    /* ==== reading ======================================================== */

    /**
     * Runs the statements of one file for a few seconds. Everything goes into new tables next to the ones in use.
     *
     * @param string[] $tables table names in the backup; the position is the number of the new table
     * @param int      $offset position in the unpacked file
     * @return int|true the new position, or true at the end of the file
     * @throws CYBS3_Job_Error
     */
    public static function import($file, $tables, $offset, $seconds) {
        $gz = gzopen($file, 'rb');
        if (!$gz || gzseek($gz, $offset) === -1) {
            throw new CYBS3_Job_Error(__('The backup file could not be read.', 'cyberin-s3-block-storage'));
        }
        $number = array_flip($tables);
        $end    = microtime(true) + $seconds;
        $old    = self::begin();
        try {
            while (microtime(true) < $end) {
                $line = '';
                do {
                    $piece = gzgets($gz, MB_IN_BYTES);
                    $line .= $piece;
                } while ($piece !== false && substr($piece, -1) !== "\n");
                if ($line === '') {
                    return true;
                }
                self::import_line($line, $number);
            }
            return gztell($gz);
        } finally {
            self::end($old);
            gzclose($gz);
        }
    }

    /** Only the two kinds of statements that dump() writes are run, and only on tables of the backup. */
    private static function import_line($line, $number) {
        if (preg_match('/^(SET |DROP TABLE IF EXISTS )/', $line)) {
            return;
        }
        if (substr($line, -2) !== ";\n" || !preg_match('/^(INSERT INTO|CREATE TABLE) `([^`]+)` /', $line, $m) || !isset($number[$m[2]])) {
            throw new CYBS3_Job_Error(__('The backup contains something unexpected, so it was not restored.', 'cyberin-s3-block-storage'));
        }
        $table = '`' . self::temporary('n') . $number[$m[2]] . '`';
        $rest  = substr($line, strlen($m[0]), -2);
        // With all quoted texts and names taken out, rows hold only numbers and NULL, and a table definition
        // never reads from somewhere else.
        $bare = preg_replace(array("/'(?:[^'\\\\]++|\\\\.|'')*+'/s", '/`[^`]*+`/'), '', $rest);
        $fine = $m[1] === 'INSERT INTO'
            ? preg_match('/^\([, ]*\) VALUES (.+)$/sD', $bare, $values) && !preg_match('/[^0-9a-fxA-FNUL(),.+-]/', $values[1])
            : preg_match('/^\((?!\s*LIKE\b)/i', (string) $bare) && !preg_match('/\b(SELECT|TABLE|UNION|DIRECTORY|CONNECTION)\b/i', $bare);
        if (!$fine) {
            throw new CYBS3_Job_Error(__('The backup contains something unexpected, so it was not restored.', 'cyberin-s3-block-storage'));
        }
        if ($m[1] === 'CREATE TABLE') {
            self::run('DROP TABLE IF EXISTS ' . $table);
            // Names of foreign keys must be unique in the database, so the server chooses new ones.
            $rest = preg_replace('/CONSTRAINT `[^`]+` FOREIGN KEY/', 'FOREIGN KEY', $rest);
            $rest = preg_replace_callback('/ REFERENCES `([^`]+)`/', function ($r) use ($number) {
                return isset($number[$r[1]]) ? ' REFERENCES `' . self::temporary('n') . $number[$r[1]] . '`' : $r[0];
            }, $rest);
        }
        $error = self::run($m[1] . ' ' . $table . ' ' . $rest);
        if ($error !== '' && $m[1] === 'CREATE TABLE') {
            // A sorting order that only the other brand of database server knows.
            $error = self::run($m[1] . ' ' . $table . ' ' . preg_replace('/utf8mb4_(0900|uca1400)_\w+/', 'utf8mb4_unicode_520_ci', $rest));
        }
        if ($error !== '') {
            throw new CYBS3_Job_Error(__('The database refused a part of the backup:', 'cyberin-s3-block-storage') . ' ' . $m[2]);
        }
    }

    public static function drop_temporary() {
        global $wpdb;
        $old = self::begin();
        foreach (array(self::temporary('n'), self::temporary('o')) as $prefix) {
            foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%')) as $table) {
                self::run('DROP TABLE IF EXISTS ' . self::name($table));
            }
        }
        self::end($old);
    }

    private static function exists($table) {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== null;
    }

    /**
     * Puts the imported tables into use, all at once.
     *
     * @param string[] $tables table names in the backup
     * @param string   $prefix table prefix in the backup
     * @throws CYBS3_Job_Error
     */
    public static function switch_tables($tables, $prefix) {
        global $wpdb;
        $number  = array_flip($tables);
        $new     = self::temporary('n');
        $options = $new . $number[$prefix . 'options'];
        if (!self::exists($options)) {
            return; // done already, by a step that could not report it
        }
        $old = self::begin();
        try {
            // Kept from the running site: its address, its secret keys, the storage connection and this job.
            $keep = "option_name IN ('siteurl', 'home', " . self::SALTS . ") OR option_name LIKE 'cybs3\\_%'";
            $wpdb->query("DELETE FROM `$options` WHERE $keep");
            $wpdb->query("INSERT INTO `$options` (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE $keep");

            $active = @unserialize((string) $wpdb->get_var("SELECT option_value FROM `$options` WHERE option_name = 'active_plugins'"), array('allowed_classes' => false)); // phpcs:ignore
            $active = is_array($active) ? $active : array();
            if (!in_array(CYBS3_BASENAME, $active, true)) {
                $active[] = CYBS3_BASENAME;
                $wpdb->query($wpdb->prepare("REPLACE INTO `$options` (option_name, option_value, autoload) VALUES ('active_plugins', %s, 'yes')", serialize(array_values($active)))); // phpcs:ignore
            }
            // Sign-ins of the past do not come back to life; those of now stay valid, so the administrator stays signed in.
            $usermeta = $new . $number[$prefix . 'usermeta'];
            $users    = $new . $number[$prefix . 'users'];
            $wpdb->query("DELETE FROM `$usermeta` WHERE meta_key = 'session_tokens'");
            $wpdb->query("INSERT INTO `$usermeta` (user_id, meta_key, meta_value) SELECT m.user_id, m.meta_key, m.meta_value FROM {$wpdb->usermeta} m
                JOIN {$wpdb->users} a ON a.ID = m.user_id JOIN `$users` b ON b.ID = a.ID AND b.user_login = a.user_login WHERE m.meta_key = 'session_tokens'");
            if ($prefix !== $wpdb->prefix) {
                $wpdb->query($wpdb->prepare("UPDATE `$options` SET option_name = %s WHERE option_name = %s", $wpdb->prefix . 'user_roles', $prefix . 'user_roles'));
                $wpdb->query($wpdb->prepare("UPDATE `$usermeta` SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s", $wpdb->prefix, strlen($prefix) + 1, $wpdb->esc_like($prefix) . '%'));
            }
            $rename = array();
            foreach ($tables as $i => $table) {
                $live = $wpdb->prefix . substr($table, strlen($prefix));
                if (self::exists($live)) {
                    $rename[] = self::name($live) . ' TO `' . self::temporary('o') . $i . '`';
                }
                $rename[] = '`' . $new . $i . '` TO ' . self::name($live);
            }
            $error = self::run('RENAME TABLE ' . implode(', ', $rename));
            if ($error !== '') {
                throw new CYBS3_Job_Error(__('The restored database could not be put into use. Your site was not changed.', 'cyberin-s3-block-storage'));
            }
        } finally {
            self::end($old);
        }
        wp_cache_flush();
    }
}
