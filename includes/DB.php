<?php

namespace UAMS_Search;

use InvalidArgumentException;
use ReflectionProperty;
use RuntimeException;

/** The plugin's tables: their names, creation, readiness and the writer lock. */
final class DB
{
    /**
     * Whether the index table was found, remembered for the request.
     *
     * @var bool|null Null until the first check.
     */
    private static ?bool $table_ready = null;

    /**
     * The full name of one of the plugin's tables.
     *
     * @param  string  $suffix  `index`, `queue`, `words`, `word_docs`, `misses`,
     *                          `stopwords` or `stage`.
     * @return string The name, with the network's base prefix.
     *
     * @throws InvalidArgumentException When the suffix is not one of those.
     */
    public static function table(string $suffix = 'index'): string
    {
        $wpdb = Database::get();
        // Accept only the plugin's own table names. A suffix is plain text that is never numeric, so a loose comparison with these names matches only when the strict one does.
        // @pest-mutate-ignore:TrueToFalse
        if (! \in_array($suffix, ['index', 'queue', 'words', 'word_docs', 'misses', 'stopwords', 'stage'], true)) {
            throw new InvalidArgumentException('Unknown table');
        }

        return $wpdb->base_prefix.'uams_search_'.$suffix;
    }

    /**
     * Run a statement and fail loudly.
     *
     * @param  string  $sql  A prepared statement.
     * @return int Rows affected.
     *
     * @throws RuntimeException When the database reports an error.
     */
    public static function exec(string $sql): int
    {
        $wpdb = Database::get();
        // Run the statement and stop on an error
        $result = $wpdb->query($sql);
        if ($result === false) {
            throw new RuntimeException($wpdb->last_error ?: 'Database operation failed');
        }

        // A schema statement reports success as `true`, which counts as one row
        return Cast::int($result);
    }

    /**
     * Whether the schema is installed at the current version.
     *
     * @return bool True when the stored schema version matches and the index
     *              table exists.
     */
    public static function ready(): bool
    {
        // Check the stored schema version
        if (get_site_option('uams_search_version') !== UAMS_SEARCH_SCHEMA_VERSION) {
            return false;
        }

        // Reuse the answer from earlier in the request
        if (self::$table_ready !== null) {
            return self::$table_ready;
        }

        // Look for the index table
        $wpdb = Database::get();
        $t = self::table();

        return self::$table_ready = $wpdb->get_var(self::prepared('SHOW TABLES LIKE %s', $wpdb->esc_like($t))) === $t;
    }

    /**
     * Create or update every table.
     *
     * @throws RuntimeException When a PHP extension or the database setting
     *                          `innodb_ft_min_token_size=3` is missing, or a statement fails.
     */
    public static function install(): void
    {
        $wpdb = Database::get();
        // Check the required PHP extensions. A test cannot unload one, so every test sees all three loaded and no combination of the three checks can be told apart.
        // owner: @joshdaugherty, review: 2027-01-24
        // @pest-mutate-ignore:BooleanOrToBooleanAnd
        $missing = ! \extension_loaded('mbstring') || ! \extension_loaded('zlib');
        // The same holds for the third extension.
        // owner: @joshdaugherty, review: 2027-01-24
        // @pest-mutate-ignore:BooleanOrToBooleanAnd
        if ($missing || ! \extension_loaded('iconv')) {
            throw new RuntimeException('UAMS Search requires the mbstring, zlib and iconv PHP extensions.');
        }

        // Check the full-text minimum token size
        if ((int) $wpdb->get_var('SELECT @@innodb_ft_min_token_size') !== 3) {
            throw new RuntimeException('UAMS Search requires innodb_ft_min_token_size=3. Run wp uams-search doctor.');
        }

        // Create the empty stopword table the index tables use
        $collation = $wpdb->get_charset_collate();
        $empty = self::table('stopwords');
        self::exec("CREATE TABLE IF NOT EXISTS `$empty` (`value` VARCHAR(30) NOT NULL) ENGINE=InnoDB $collation");
        // Point the session at the empty table while the full-text indexes are created
        $old = $wpdb->get_var('SELECT @@SESSION.innodb_ft_user_stopword_table');
        // MariaDB exposes enable_stopword globally only. An empty session word list needs no global grants.
        self::exec(self::prepared('SET SESSION innodb_ft_user_stopword_table = %s', self::database_name().'/'.$empty));
        try {
            // Create the index table
            $t = self::table();
            self::exec("CREATE TABLE IF NOT EXISTS `$t` (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                site_id BIGINT UNSIGNED NOT NULL, object_id BIGINT UNSIGNED NOT NULL,
                object_type VARCHAR(20) NOT NULL DEFAULT 'post', post_type VARCHAR(40) NOT NULL DEFAULT 'page',
                title TEXT NOT NULL, title_stem TEXT NOT NULL,
                content LONGTEXT NOT NULL, content_stem LONGTEXT NOT NULL,
                fields LONGTEXT NOT NULL, fields_stem LONGTEXT NOT NULL,
                terms LONGTEXT NOT NULL, terms_stem LONGTEXT NOT NULL,
                pdf LONGTEXT NOT NULL, pdf_stem LONGTEXT NOT NULL,
                short_tokens LONGTEXT NOT NULL, search_stem LONGTEXT NOT NULL, weighted_data LONGTEXT NOT NULL,
                url TEXT NOT NULL, published_at DATETIME NULL, modified_at DATETIME NULL,
                indexed_at DATETIME NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'ready', error TEXT NOT NULL,
                file_signature VARCHAR(64) NOT NULL DEFAULT '', file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (id), UNIQUE KEY object (site_id,object_id), KEY state (status,site_id,post_type),
                FULLTEXT KEY title_ft (title_stem), FULLTEXT KEY content_ft (content_stem),
                FULLTEXT KEY fields_ft (fields_stem), FULLTEXT KEY terms_ft (terms_stem),
                FULLTEXT KEY pdf_ft (pdf_stem), FULLTEXT KEY short_ft (short_tokens), FULLTEXT KEY search_ft (search_stem)
            ) ENGINE=InnoDB $collation");
            // Staging is durable but never searched. Copy includes the same indexes and stopword metadata.
            self::exec('CREATE TABLE IF NOT EXISTS `'.self::table('stage')."` LIKE `$t`");
            self::short_token_storage();
        } finally {
            // Restore the session's earlier stopword table
            self::exec($old === null ? 'SET SESSION innodb_ft_user_stopword_table = NULL' : self::prepared('SET SESSION innodb_ft_user_stopword_table = %s', $old));
        }

        // Create the queue table
        $q = self::table('queue');
        self::exec("CREATE TABLE IF NOT EXISTS `$q` (
            site_id BIGINT UNSIGNED NOT NULL, object_id BIGINT UNSIGNED NOT NULL,
            action VARCHAR(20) NOT NULL DEFAULT 'upsert', queued_at DATETIME NOT NULL,
            available_at DATETIME NOT NULL, attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
            PRIMARY KEY (site_id,object_id), KEY pending (attempts,available_at)
        ) ENGINE=InnoDB $collation");
        // Create the dictionary tables
        $w = self::table('words');
        self::exec("CREATE TABLE IF NOT EXISTS `$w` (
            word VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, phonetic VARCHAR(32) NOT NULL, word_length SMALLINT NOT NULL,
            frequency BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (word), KEY sounds (phonetic), KEY lengths (word_length,frequency)
        ) ENGINE=InnoDB $collation");
        $w = self::table('word_docs');
        self::exec("CREATE TABLE IF NOT EXISTS `$w` (
            site_id BIGINT UNSIGNED NOT NULL, object_id BIGINT UNSIGNED NOT NULL, word VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            PRIMARY KEY (site_id,object_id,word), KEY word (word)
        ) ENGINE=InnoDB $collation");
        // Make the dictionary words case and accent exact
        self::dictionary_collation();
        // Create the table of searches with no results
        $m = self::table('misses');
        self::exec("CREATE TABLE IF NOT EXISTS `$m` (
            site_id BIGINT UNSIGNED NOT NULL, search_hash CHAR(64) NOT NULL, search_text VARCHAR(200) NOT NULL,
            day DATE NOT NULL, count BIGINT UNSIGNED NOT NULL DEFAULT 1,
            PRIMARY KEY (site_id,search_hash,day), KEY retention (day)
        ) ENGINE=InnoDB $collation");
        // Record the installed schema version
        update_site_option('uams_search_version', UAMS_SEARCH_SCHEMA_VERSION);
        self::$table_ready = true;
    }

    /**
     * Give the dictionary's `word` columns the binary collation, under the lock.
     *
     * @throws RuntimeException When a column is missing or another indexer holds
     *                          the lock.
     */
    private static function dictionary_collation(): void
    {
        $wpdb = Database::get();
        // Find the tables whose word column needs the change
        $change = [];
        foreach (['words', 'word_docs'] as $suffix) {
            $table = self::table($suffix);
            $column = $wpdb->get_row("SHOW FULL COLUMNS FROM `$table` WHERE Field='word'", ARRAY_A);
            if (! $column) {
                throw new RuntimeException($wpdb->last_error ?: 'Missing dictionary word column');
            }

            if ($column['Collation'] !== 'utf8mb4_bin') {
                $change[] = $table;
            }
        }

        // Stop when no table needs it
        if ($change === []) {
            return;
        }

        // Take the lock for the change
        if (! self::lock()) {
            throw new RuntimeException('Another indexer is running. Retry schema setup after it finishes.');
        }

        try {
            // PHP's token deduplication compares Unicode bytes. Use the same identity
            // for dictionary keys so ligatures such as first/ﬁrst cannot collide.
            foreach ($change as $table) {
                self::exec("ALTER TABLE `$table` MODIFY word VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL");
            }
        } finally {
            self::unlock();
        }
    }

    /**
     * Widen the `short_tokens` columns to `LONGTEXT`, under the lock.
     *
     * @throws RuntimeException When a column is missing or another indexer holds
     *                          the lock.
     */
    private static function short_token_storage(): void
    {
        $wpdb = Database::get();
        // Find the tables whose column needs the change
        $change = [];
        foreach (['index', 'stage'] as $suffix) {
            $table = self::table($suffix);
            $column = $wpdb->get_row("SHOW FULL COLUMNS FROM `$table` WHERE Field='short_tokens'", ARRAY_A);
            if (! $column) {
                throw new RuntimeException($wpdb->last_error ?: 'Missing short-token column');
            }

            if (strtolower(Cast::string($column['Type'])) !== 'longtext') {
                $change[] = $table;
            }
        }

        // Stop when no table needs it
        if ($change === []) {
            return;
        }

        // Take the lock for the change
        if (! self::lock()) {
            throw new RuntimeException('Another indexer is running. Retry schema setup after it finishes.');
        }

        try {
            // Called while the session's empty stopword table is selected, since
            // this ALTER can rebuild the table and its full-text indexes.
            foreach ($change as $table) {
                self::exec("ALTER TABLE `$table` MODIFY short_tokens LONGTEXT NOT NULL");
            }
        } finally {
            self::unlock();
        }
    }

    /**
     * Try to take the writer lock without waiting.
     *
     * @return bool True when this connection now holds the lock.
     */
    public static function lock(): bool
    {
        $wpdb = Database::get();

        return Cast::int($wpdb->get_var(self::prepared('SELECT GET_LOCK(%s,0)', self::lock_name()))) === 1;
    }

    /**
     * The writer lock's name, unique to this database and table prefix.
     *
     * @return string The `GET_LOCK()` name.
     */
    private static function lock_name(): string
    {
        return 'uams-search-'.md5(self::database_name().Database::get()->base_prefix);
    }

    /**
     * The name of the database the connection uses.
     *
     * `wpdb` keeps it in a protected property, so it is read through reflection, which also reads the public property of a stand-in.
     *
     * @return string The database name.
     */
    private static function database_name(): string
    {
        $wpdb = Database::get();

        return Cast::string((new ReflectionProperty($wpdb, 'dbname'))->getValue($wpdb));
    }

    /**
     * Fill a statement's placeholders, and stop when the database object has no statement to give back.
     *
     * @param  literal-string  $query  The statement with `%s` placeholders.
     * @param  mixed  ...$args  The values for the placeholders.
     * @return string The prepared statement.
     *
     * @throws RuntimeException When `prepare()` returns nothing.
     */
    private static function prepared(string $query, mixed ...$args): string
    {
        $statement = Database::get()->prepare($query, ...$args);
        // `prepare()` returns nothing when it has no statement to give back, and an empty statement is a different statement from the one asked for
        if (! \is_string($statement)) {
            throw new RuntimeException('Database operation failed');
        }

        return $statement;
    }

    /**
     * Release the writer lock.
     */
    public static function unlock(): void
    {
        Database::get()->get_var(self::prepared('SELECT RELEASE_LOCK(%s)', self::lock_name()));
    }
}
