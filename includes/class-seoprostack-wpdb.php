<?php
/**
 * WordPress database class wrapper loaded by wp-content/db.php for SEO Pro
 * Stack's Database connections feature.
 *
 * Adds three layers of protection without changing query behaviour:
 * 1. Persistent mysqli connections ('p:' host prefix) for web SAPI workers
 *    only (never CLI/phpdbg), properly parsed past wpdb::parse_db_host()'s
 *    colon splitting so warm PHP workers reuse existing connections with zero
 *    new MySQL connections per request.
 * 2. Per-UID sliding-window pacing (SEOProStack_Db_Pacer) before brand-new
 *    connections across every WordPress install under the same system user,
 *    keeping bursts and concurrent cron/WP-CLI runs below shared-host
 *    per-second new-connection limits.
 * 3. Jittered retry on transient connection-refusal / limit errors (2002,
 *    2006, 2013, 1040, 1203, 1226), with automatic non-persistent fallback
 *    when max-connection limits occur, and full parity with core's
 *    parent::db_connect() bail / db-error.php handling on final failure.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 * SPDX-FileCopyrightText: 2026 Marcus Quinn
 * Additional terms (GPL-3.0 section 7(b)): SEOPROSTACK-ATTRIBUTION.txt
 * Provenance: wpas-5149fc42f5cbc37c. Copies, even of part, keep these lines.
 *
 * @package SEOProStack
 * @since 1.3.243
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-seoprostack-db-pacer.php';

class SEOProStack_WPDB extends wpdb {

    /** Default per-UID new-connection rate limit per sliding window. */
    const DEFAULT_RATE_LIMIT = 15;

    /** Default maximum transient connection retries before final attempt. */
    const DEFAULT_RETRIES = 4;

    /**
     * MySQL / MariaDB connect errno values that represent transient refusal,
     * connection-limit or stale-socket failures safe to retry.
     *
     * 1040: ER_CON_COUNT_ERROR (Too many connections)
     * 1203: ER_USER_LIMIT_REACHED (max_user_connections)
     * 1226: ER_USER_LIMIT_REACHED (resource limit per user/hour)
     * 2002: CR_CONNECTION_ERROR / CR_SOCKET_CREATE_ERROR (connection refused)
     * 2006: CR_SERVER_GONE_ERROR (MySQL server has gone away / stale plink)
     * 2013: CR_SERVER_LOST (Lost connection during handshake)
     */
    const TRANSIENT_ERRNOS = array(1040, 1203, 1226, 2002, 2006, 2013);

    /** Errnos indicating connection-slot saturation where persistent sockets should not be pinned. */
    const LIMIT_ERRNOS = array(1040, 1203, 1226);

    /** Errnos indicating a stale cached persistent socket that can be retried once immediately. */
    const STALE_ERRNOS = array(2006, 2013);

    /** Backoff base delays in milliseconds for retry attempts 1..4. */
    const BACKOFF_MS = array(200, 450, 900, 1200);

    /**
     * Drop-in schema version passed by wp-content/db.php.
     *
     * @var int
     */
    public $sps_dropin_version = 1;

    /**
     * Whether persistent web connections are configured on.
     *
     * @var bool
     */
    protected $sps_persistent_enabled = true;

    /**
     * Per-UID maximum new connections per sliding window (0 disables pacing).
     *
     * @var int
     */
    protected $sps_rate_limit = self::DEFAULT_RATE_LIMIT;

    /**
     * Maximum transient retries before final fallback attempt.
     *
     * @var int
     */
    protected $sps_max_retries = self::DEFAULT_RETRIES;

    /**
     * Whether the current connection used persistent mode ('p:').
     *
     * @var bool
     */
    protected $sps_persistent_used = false;

    /**
     * Whether the current connection reused a warm cached persistent link.
     *
     * @var bool
     */
    protected $sps_reused = false;

    /**
     * Milliseconds spent waiting in the per-UID pacer on this request.
     *
     * @var float
     */
    protected $sps_paced_ms = 0.0;

    /**
     * Number of transient retries executed on this request.
     *
     * @var int
     */
    protected $sps_retries = 0;

    /**
     * Whether this request fell back from persistent to non-persistent.
     *
     * @var bool
     */
    protected $sps_fallback = false;

    /**
     * Tracks first connection in this subclass without accessing wpdb's
     * private $has_connected property.
     *
     * @var bool
     */
    protected $sps_has_connected = false;

    /**
     * Constructor. Stores drop-in configuration (with wp-config.php constant
     * overrides) before calling wpdb::__construct(), which invokes db_connect().
     *
     * @param string $dbuser     Database user.
     * @param string $dbpassword Database password.
     * @param string $dbname     Database name.
     * @param string $dbhost     Database host.
     * @param array  $config     Optional drop-in config (version, persistent, rate, retries).
     */
    public function __construct($dbuser, $dbpassword, $dbname, $dbhost, array $config = array()) {
        if (isset($config['version']) && is_numeric($config['version'])) {
            $this->sps_dropin_version = (int) $config['version'];
        }
        $this->sps_persistent_enabled = isset($config['persistent']) ? (bool) $config['persistent'] : true;
        $this->sps_rate_limit         = isset($config['rate']) && is_numeric($config['rate']) ? max(0, (int) $config['rate']) : self::DEFAULT_RATE_LIMIT;
        $this->sps_max_retries        = isset($config['retries']) && is_numeric($config['retries']) ? max(0, min(10, (int) $config['retries'])) : self::DEFAULT_RETRIES;

        if (defined('SEOPROSTACK_DB_PERSISTENT')) {
            $this->sps_persistent_enabled = (bool) constant('SEOPROSTACK_DB_PERSISTENT');
        }
        if (defined('SEOPROSTACK_DB_CONN_LIMIT') && is_numeric(constant('SEOPROSTACK_DB_CONN_LIMIT'))) {
            $this->sps_rate_limit = max(0, (int) constant('SEOPROSTACK_DB_CONN_LIMIT'));
        }
        if (defined('SEOPROSTACK_DB_CONNECT_RETRIES') && is_numeric(constant('SEOPROSTACK_DB_CONNECT_RETRIES'))) {
            $this->sps_max_retries = max(0, min(10, (int) constant('SEOPROSTACK_DB_CONNECT_RETRIES')));
        }

        parent::__construct($dbuser, $dbpassword, $dbname, $dbhost);
    }

    /**
     * Connect to MySQL/MariaDB with optional web persistent reuse, per-UID
     * new-connection pacing and jittered retry on transient refusals.
     *
     * @param bool $allow_bail Optional. Allow bailing with error screen. Default true.
     * @return bool True on successful connection, false otherwise.
     */
    public function db_connect($allow_bail = true) {
        if (!function_exists('mysqli_init') || !function_exists('mysqli_real_connect')) {
            return $this->fallback_parent_connect($allow_bail);
        }

        $this->is_mysql            = true;
        $this->sps_persistent_used = false;
        $this->sps_reused          = false;
        $this->sps_fallback        = false;

        $client_flags = defined('MYSQL_CLIENT_FLAGS') ? (int) constant('MYSQL_CLIENT_FLAGS') : 0;

        // Match WordPress core: disable mysqli exceptions (default since PHP 8.1).
        // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_report -- matches core wpdb::db_connect() for PHP 8.1+.
        mysqli_report(MYSQLI_REPORT_OFF);

        list($host, $port, $socket, $explicit_persistent) = $this->resolve_host((string) $this->dbhost);

        $is_cli         = self::is_cli_sapi();
        $ini_persistent = self::ini_bool('mysqli.allow_persistent');
        $persistent_off = defined('SEOPROSTACK_DB_PERSISTENT') && !(bool) constant('SEOPROSTACK_DB_PERSISTENT');
        $try_persistent = !$is_cli && $ini_persistent && !$persistent_off && ($this->sps_persistent_enabled || $explicit_persistent);

        $window   = self::pace_window();
        $max_wait = self::pace_max_wait($is_cli);
        $attempts = $this->sps_max_retries + 1;

        $last_errno       = 0;
        $last_transient   = false;
        $stale_fast_tried = false;

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $cached_before = $try_persistent ? self::cached_plinks() : 0;
            $need_pace     = $this->sps_rate_limit > 0 && ($attempt > 0 || !$try_persistent || 0 === $cached_before);

            if ($need_pace) {
                $this->sps_paced_ms += SEOProStack_Db_Pacer::acquire($this->sps_rate_limit, $window, $max_wait);
            }

            $target_host = $try_persistent ? 'p:' . ('' !== $host ? $host : 'localhost') : $host;
            $is_last     = ($attempt === $attempts - 1);
            $silent      = !$is_last || !defined('WP_DEBUG') || !WP_DEBUG;

            $errno = $this->connect_attempt($target_host, $port, $socket, $client_flags, $silent);

            if (0 === $errno && $this->dbh instanceof mysqli) {
                $this->sps_persistent_used = $try_persistent;
                if ($try_persistent && $cached_before > 0) {
                    if (self::cached_plinks() < $cached_before) {
                        $this->sps_reused = true;
                    } elseif ($this->sps_rate_limit > 0) {
                        // Warm worker held a cached link for another DB user and opened a new one.
                        SEOProStack_Db_Pacer::record($this->sps_rate_limit, $window);
                    }
                }
                return $this->finish_connect();
            }

            $last_errno     = $errno;
            $last_transient = in_array($errno, self::TRANSIENT_ERRNOS, true);
            $this->dbh      = null;

            if (!$last_transient || $is_last) {
                break;
            }

            // If persistent link failed due to connection-count limit, switch to non-persistent for retries.
            if ($try_persistent && in_array($errno, self::LIMIT_ERRNOS, true)) {
                $try_persistent     = false;
                $this->sps_fallback = true;
            }

            $this->sps_retries++;

            // A stale persistent socket (wait_timeout) gets one immediate retry without backoff.
            if ($try_persistent && !$stale_fast_tried && in_array($errno, self::STALE_ERRNOS, true)) {
                $stale_fast_tried = true;
                continue;
            }

            $this->backoff_sleep($attempt);
        }

        SEOProStack_Db_Pacer::note_event($this->sps_paced_ms, $this->sps_retries, $this->sps_fallback, true, $last_errno);

        if (!$allow_bail) {
            return false;
        }

        // Delegate final bail (and db-error.php / translations / status_header(500)) to core wpdb.
        if ($last_transient && $this->sps_rate_limit > 0) {
            $this->sps_paced_ms += SEOProStack_Db_Pacer::acquire($this->sps_rate_limit, $window, $max_wait);
        }
        return $this->fallback_parent_connect(true);
    }

    /**
     * Runtime telemetry for this request (admin panel, Site Health, WP-CLI).
     *
     * @return array{active:bool,dropin_version:int,sapi:string,persistent_configured:bool,persistent_ini:bool,persistent_used:bool,reused:bool,rate_limit:int,max_retries:int,paced_ms:float,retries:int,fallback:bool}
     */
    public function sps_info() {
        return array(
            'active'                => true,
            'dropin_version'        => $this->sps_dropin_version,
            'sapi'                  => PHP_SAPI,
            'persistent_configured' => $this->sps_persistent_enabled,
            'persistent_ini'        => self::ini_bool('mysqli.allow_persistent'),
            'persistent_used'       => $this->sps_persistent_used,
            'reused'                => $this->sps_reused,
            'rate_limit'            => $this->sps_rate_limit,
            'max_retries'           => $this->sps_max_retries,
            'paced_ms'              => round($this->sps_paced_ms, 2),
            'retries'               => $this->sps_retries,
            'fallback'              => $this->sps_fallback,
        );
    }

    /**
     * Execute a single mysqli_init + mysqli_real_connect attempt.
     *
     * @param string      $host         Host (optionally prefixed with 'p:').
     * @param int|null    $port         Port or null.
     * @param string|null $socket       Unix socket or null.
     * @param int         $client_flags MYSQL_CLIENT_FLAGS bitmask.
     * @param bool        $silent       Suppress PHP warnings on intermediate attempts.
     * @return int 0 on success, non-zero mysqli connect errno (or -1 on init failure) on failure.
     */
    private function connect_attempt($host, $port, $socket, $client_flags, $silent) {
        $dbh = mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- wpdb::db_connect() subclass for persistent reuse, pacing and retry.
        if (!($dbh instanceof mysqli)) {
            $this->dbh = null;
            return -1;
        }
        $this->dbh = $dbh;

        if ($silent) {
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_real_connect,WordPress.PHP.NoSilencedErrors.Discouraged -- suppresses transient warnings on intermediate retries (matches core wpdb).
            $ok = @mysqli_real_connect($this->dbh, $host, $this->dbuser, $this->dbpassword, null, $port, $socket, $client_flags);
        } else {
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_real_connect -- wpdb::db_connect() subclass.
            $ok = mysqli_real_connect($this->dbh, $host, $this->dbuser, $this->dbpassword, null, $port, $socket, $client_flags);
        }

        if ($ok && 0 === $this->dbh->connect_errno) {
            return 0;
        }

        $errno = (int) $this->dbh->connect_errno;
        if (0 === $errno && function_exists('mysqli_connect_errno')) {
            $errno = (int) mysqli_connect_errno(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_connect_errno -- reads failure errno from failed mysqli_real_connect().
        }
        return $errno > 0 ? $errno : -1;
    }

    /**
     * Complete WordPress database setup after mysqli_real_connect() succeeds,
     * matching core wpdb::db_connect().
     *
     * @return bool
     */
    private function finish_connect() {
        if (!$this->sps_has_connected) {
            $this->init_charset();
        }

        $this->sps_has_connected = true;
        $dbh                     = $this->dbh instanceof mysqli ? $this->dbh : null;
        if (null !== $dbh) {
            $this->set_charset($dbh);
        }
        $this->ready = true;
        $this->set_sql_mode();
        $this->select($this->dbname, $dbh);

        SEOProStack_Db_Pacer::note_event($this->sps_paced_ms, $this->sps_retries, $this->sps_fallback, false, 0);

        return true;
    }

    /**
     * Close the current connection and reset our charset-init flag to match
     * core wpdb::close().
     *
     * @return bool
     */
    public function close() {
        $closed = parent::close();
        if ($closed) {
            $this->sps_has_connected = false;
        }
        return $closed;
    }

    /**
     * Call core wpdb::db_connect() with any leading 'p:' stripped from dbhost
     * so wpdb::parse_db_host() never misparses 'p:' as host='p'.
     *
     * @param bool $allow_bail Whether core may bail.
     * @return bool
     */
    private function fallback_parent_connect($allow_bail) {
        $original = (string) $this->dbhost;
        $stripped = 0 === strpos($original, 'p:');
        if ($stripped) {
            $this->dbhost = substr($original, 2);
        }
        try {
            return (bool) parent::db_connect($allow_bail);
        } finally {
            if ($stripped) {
                $this->dbhost = $original;
            }
        }
    }

    /**
     * Parse DB_HOST cleanly even if a leading 'p:' persistent prefix was set.
     *
     * @param string $raw_host Raw DB_HOST value.
     * @return array{0:string,1:int|null,2:string|null,3:bool} Host, port, socket, explicit_persistent.
     */
    private function resolve_host($raw_host) {
        $explicit_persistent = 0 === strpos($raw_host, 'p:');
        $clean_host          = $explicit_persistent ? substr($raw_host, 2) : $raw_host;

        $host    = $clean_host;
        $port    = null;
        $socket  = null;
        $is_ipv6 = false;

        $host_data = $this->parse_db_host($clean_host);
        if (is_array($host_data)) {
            $host    = (string) $host_data[0];
            $port    = null === $host_data[1] ? null : (int) $host_data[1];
            $socket  = null === $host_data[2] ? null : (string) $host_data[2];
            $is_ipv6 = (bool) $host_data[3];
        }

        if ($is_ipv6 && extension_loaded('mysqlnd')) {
            $host = '[' . $host . ']';
        }

        return array($host, $port, $socket, $explicit_persistent);
    }

    /**
     * Jittered exponential backoff sleep between transient retries.
     *
     * @param int $attempt Zero-based attempt index that just failed.
     */
    private function backoff_sleep($attempt) {
        $idx     = min($attempt, count(self::BACKOFF_MS) - 1);
        $base_ms = self::BACKOFF_MS[$idx];
        $min_us  = $base_ms * 1000;
        $max_us  = (int) ($base_ms * 1800);
        usleep(SEOProStack_Db_Pacer::jitter_us($min_us, $max_us));
    }

    /**
     * Cached persistent mysqli links currently pooled inside this PHP worker.
     *
     * @return int
     */
    private static function cached_plinks() {
        if (!function_exists('mysqli_get_links_stats')) {
            return 0;
        }
        // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_get_links_stats -- checks whether this PHP worker already holds a cached persistent mysqli socket.
        $stats = mysqli_get_links_stats();
        return isset($stats['cached_plinks']) ? (int) $stats['cached_plinks'] : 0;
    }

    /**
     * Whether PHP is running under a command-line SAPI (where persistent
     * connections provide no benefit and must stay off).
     *
     * @return bool
     */
    private static function is_cli_sapi() {
        return in_array(PHP_SAPI, array('cli', 'phpdbg'), true);
    }

    /**
     * Parse a boolean php.ini directive safely across PHP 7.4 - 8.5.
     *
     * @param string $key INI directive name.
     * @return bool
     */
    private static function ini_bool($key) {
        $val = ini_get($key);
        if (false === $val) {
            return false;
        }
        return in_array(strtolower(trim((string) $val)), array('1', 'on', 'true', 'yes'), true);
    }

    /**
     * Configured sliding-window length in seconds.
     *
     * @return float
     */
    private static function pace_window() {
        if (defined('SEOPROSTACK_DB_PACE_WINDOW') && is_numeric(constant('SEOPROSTACK_DB_PACE_WINDOW'))) {
            return max(0.1, min(10.0, (float) constant('SEOPROSTACK_DB_PACE_WINDOW')));
        }
        return SEOProStack_Db_Pacer::DEFAULT_WINDOW;
    }

    /**
     * Configured maximum pacing wait in seconds.
     *
     * @param bool $is_cli Whether running in CLI/phpdbg.
     * @return float
     */
    private static function pace_max_wait($is_cli) {
        if (defined('SEOPROSTACK_DB_PACE_MAX_WAIT') && is_numeric(constant('SEOPROSTACK_DB_PACE_MAX_WAIT'))) {
            return max(0.5, min(30.0, (float) constant('SEOPROSTACK_DB_PACE_MAX_WAIT')));
        }
        return $is_cli ? SEOProStack_Db_Pacer::DEFAULT_CLI_MAX_WAIT : SEOProStack_Db_Pacer::DEFAULT_WEB_MAX_WAIT;
    }
}
