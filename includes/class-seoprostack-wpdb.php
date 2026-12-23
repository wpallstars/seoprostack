<?php
/**
 * WordPress database class wrapper loaded by wp-content/db.php for SEO Pro
 * Stack's Database connections feature.
 *
 * Adds persistent web connections ('p:' prefix), per-UID sliding-window
 * new-connection pacing (SEOProStack_Db_Pacer), and jittered retry on
 * transient connection-refusal / limit errors without changing query behaviour.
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

    /** MySQL/MariaDB connect errno values safe to retry. */
    const TRANSIENT_ERRNOS = array(1040, 1203, 1226, 2002, 2006, 2013);

    /** Errnos indicating connection-slot saturation (switch off persistent mode). */
    const LIMIT_ERRNOS = array(1040, 1203, 1226);

    /** Errnos indicating a stale cached persistent socket. */
    const STALE_ERRNOS = array(2006, 2013);

    /** Backoff base delays in milliseconds for retry attempts 1..4. */
    const BACKOFF_MS = array(200, 450, 900, 1200);

    /** @var int Drop-in schema version passed by wp-content/db.php. */
    public $sps_dropin_version = 1;

    /** @var bool Whether persistent web connections are configured on. */
    protected $sps_persistent_enabled = true;

    /** @var int Per-UID maximum new connections per window (0 disables pacing). */
    protected $sps_rate_limit = self::DEFAULT_RATE_LIMIT;

    /** @var int Maximum transient retries before final fallback attempt. */
    protected $sps_max_retries = self::DEFAULT_RETRIES;

    /** @var bool Whether the current connection used persistent mode ('p:'). */
    protected $sps_persistent_used = false;

    /** @var bool Whether the current connection reused a warm persistent link. */
    protected $sps_reused = false;

    /** @var float Milliseconds spent waiting in the per-UID pacer on this request. */
    protected $sps_paced_ms = 0.0;

    /** @var int Number of transient retries executed on this request. */
    protected $sps_retries = 0;

    /** @var bool Whether this request fell back from persistent to non-persistent. */
    protected $sps_fallback = false;

    /** @var bool Tracks first connection in this subclass without wpdb's private property. */
    protected $sps_has_connected = false;

    /**
     * Constructor. Applies drop-in config and wp-config.php constant overrides
     * before calling wpdb::__construct().
     *
     * @param string $dbuser     Database user.
     * @param string $dbpassword Database password.
     * @param string $dbname     Database name.
     * @param string $dbhost     Database host.
     * @param array  $config     Optional drop-in config.
     */
    public function __construct($dbuser, $dbpassword, $dbname, $dbhost, array $config = array()) {
        $this->sps_dropin_version     = SEOProStack_Db_Stats::int_val($config, 'version', 1, 1, 999);
        $this->sps_persistent_enabled = !isset($config['persistent']) || (bool) $config['persistent'];
        $this->sps_rate_limit         = SEOProStack_Db_Stats::int_const('SEOPROSTACK_DB_CONN_LIMIT', SEOProStack_Db_Stats::int_val($config, 'rate', self::DEFAULT_RATE_LIMIT, 0, 5000), 0, 5000);
        $this->sps_max_retries        = SEOProStack_Db_Stats::int_const('SEOPROSTACK_DB_CONNECT_RETRIES', SEOProStack_Db_Stats::int_val($config, 'retries', self::DEFAULT_RETRIES, 0, 10), 0, 10);
        if (defined('SEOPROSTACK_DB_PERSISTENT')) {
            $this->sps_persistent_enabled = (bool) constant('SEOPROSTACK_DB_PERSISTENT');
        }
        parent::__construct($dbuser, $dbpassword, $dbname, $dbhost);
    }

    /**
     * Connect to MySQL/MariaDB with persistent web reuse, per-UID pacing and
     * jittered retry on transient refusals.
     *
     * @param bool $allow_bail Optional. Allow bailing with error screen. Default true.
     * @return bool
     */
    public function db_connect($allow_bail = true) {
        if (!function_exists('mysqli_init') || !function_exists('mysqli_real_connect')) {
            return $this->fallback_parent_connect($allow_bail);
        }
        $this->is_mysql            = true;
        $this->sps_persistent_used = false;
        $this->sps_reused          = false;
        $this->sps_fallback        = false;

        // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_report -- matches core wpdb::db_connect() for PHP 8.1+.
        mysqli_report(MYSQLI_REPORT_OFF);

        return $this->run_connect_loop($allow_bail);
    }

    /**
     * Close the current connection and reset our charset-init flag.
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
            'persistent_ini'        => SEOProStack_Db_Stats::ini_bool('mysqli.allow_persistent'),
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
     * Execute connection attempts with pacing and jittered retry.
     *
     * @param bool $allow_bail Whether core may bail on final failure.
     * @return bool
     */
    private function run_connect_loop($allow_bail) {
        $ctx              = $this->build_connect_context();
        $try_persistent   = $ctx['persistent'];
        $last_errno       = 0;
        $stale_fast_tried = false;

        for ($attempt = 0; $attempt < $ctx['attempts']; $attempt++) {
            $cached_before = $try_persistent ? self::cached_plinks() : 0;
            $this->maybe_pace($attempt, $try_persistent, $cached_before, $ctx['window'], $ctx['max_wait']);

            $errno = $this->attempt_once($ctx, $try_persistent, $attempt);
            if (0 === $errno && $this->dbh instanceof mysqli) {
                $this->note_persistent_outcome($try_persistent, $cached_before, $ctx['window']);
                return $this->finish_connect();
            }

            $last_errno = $errno;
            $this->dbh  = null;
            if (!in_array($errno, self::TRANSIENT_ERRNOS, true) || $attempt === $ctx['attempts'] - 1) {
                break;
            }
            $this->prepare_retry($errno, $attempt, $try_persistent, $stale_fast_tried);
        }

        return $this->finish_failure($allow_bail, $last_errno, $ctx['window'], $ctx['max_wait']);
    }

    /**
     * Resolve host, flags, persistent eligibility and pacing parameters.
     *
     * @return array{host:string,port:int|null,socket:string|null,flags:int,persistent:bool,window:float,max_wait:float,attempts:int}
     */
    private function build_connect_context() {
        list($host, $port, $socket, $explicit) = $this->resolve_host((string) $this->dbhost);
        $is_cli       = in_array(PHP_SAPI, array('cli', 'phpdbg'), true);
        $default_wait = $is_cli ? SEOProStack_Db_Pacer::DEFAULT_CLI_MAX_WAIT : SEOProStack_Db_Pacer::DEFAULT_WEB_MAX_WAIT;

        return array(
            'host'       => $host,
            'port'       => $port,
            'socket'     => $socket,
            'flags'      => defined('MYSQL_CLIENT_FLAGS') ? (int) constant('MYSQL_CLIENT_FLAGS') : 0,
            'persistent' => $this->should_use_persistent($is_cli, $explicit),
            'window'     => SEOProStack_Db_Stats::float_const('SEOPROSTACK_DB_PACE_WINDOW', SEOProStack_Db_Pacer::DEFAULT_WINDOW, 0.1, 10.0),
            'max_wait'   => SEOProStack_Db_Stats::float_const('SEOPROSTACK_DB_PACE_MAX_WAIT', $default_wait, 0.5, 30.0),
            'attempts'   => $this->sps_max_retries + 1,
        );
    }

    /**
     * Whether persistent mysqli links should be attempted for this request.
     *
     * @param bool $is_cli   Running in CLI or phpdbg.
     * @param bool $explicit DB_HOST already started with 'p:'.
     * @return bool
     */
    private function should_use_persistent($is_cli, $explicit) {
        if ($is_cli || !SEOProStack_Db_Stats::ini_bool('mysqli.allow_persistent')) {
            return false;
        }
        if (defined('SEOPROSTACK_DB_PERSISTENT') && !(bool) constant('SEOPROSTACK_DB_PERSISTENT')) {
            return false;
        }
        return $this->sps_persistent_enabled || $explicit;
    }

    /**
     * Pace this attempt when it will open a brand-new database connection.
     *
     * @param int   $attempt        Zero-based attempt index.
     * @param bool  $try_persistent Persistent mode active.
     * @param int   $cached_before  Worker cached links before connect.
     * @param float $window         Sliding window length in seconds.
     * @param float $max_wait       Maximum wait in seconds.
     */
    private function maybe_pace($attempt, $try_persistent, $cached_before, $window, $max_wait) {
        if ($this->sps_rate_limit <= 0 || (0 === $attempt && $try_persistent && $cached_before > 0)) {
            return;
        }
        $this->sps_paced_ms += SEOProStack_Db_Pacer::acquire($this->sps_rate_limit, $window, $max_wait);
    }

    /**
     * Execute one mysqli_init + mysqli_real_connect attempt.
     *
     * @param array{host:string,port:int|null,socket:string|null,flags:int,persistent:bool,window:float,max_wait:float,attempts:int} $ctx Context.
     * @param bool  $try_persistent Whether to prefix 'p:'.
     * @param int   $attempt        Zero-based attempt index.
     * @return int 0 on success, non-zero errno on failure.
     */
    private function attempt_once(array $ctx, $try_persistent, $attempt) {
        $dbh = mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- wpdb::db_connect() subclass.
        if (!($dbh instanceof mysqli)) {
            $this->dbh = null;
            return -1;
        }
        $this->dbh = $dbh;
        $host      = $this->format_host($ctx['host'], $try_persistent);
        $silent    = ($attempt < $ctx['attempts'] - 1) || !defined('WP_DEBUG') || !WP_DEBUG;
        $connect   = function () use ($dbh, $host, $ctx) {
            return mysqli_real_connect($dbh, $host, $this->dbuser, $this->dbpassword, null, $ctx['port'], $ctx['socket'], $ctx['flags']); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_real_connect -- wpdb::db_connect() subclass.
        };
        $ok = $silent ? (bool) SEOProStack_Db_Pacer::quiet_call($connect) : (bool) $connect();
        if ($ok && 0 === $dbh->connect_errno) {
            return 0;
        }
        return self::read_connect_errno($dbh);
    }

    /**
     * Format the mysqli host argument with optional 'p:' persistent prefix.
     *
     * @param string $host           Parsed host name or IP.
     * @param bool   $try_persistent Whether to request a persistent link.
     * @return string
     */
    private function format_host($host, $try_persistent) {
        if (!$try_persistent) {
            return $host;
        }
        return 'p:' . ('' !== $host ? $host : 'localhost');
    }

    /**
     * Record whether a successful persistent connect reused a warm socket.
     *
     * @param bool  $try_persistent Persistent mode was used.
     * @param int   $cached_before  Worker cached links before connect.
     * @param float $window         Sliding window length in seconds.
     */
    private function note_persistent_outcome($try_persistent, $cached_before, $window) {
        $this->sps_persistent_used = $try_persistent;
        if (!$try_persistent || $cached_before <= 0) {
            return;
        }
        if (self::cached_plinks() < $cached_before) {
            $this->sps_reused = true;
            return;
        }
        SEOProStack_Db_Pacer::record($this->sps_rate_limit, $window);
    }

    /**
     * Update retry state and sleep before the next transient-error retry.
     *
     * @param int  $errno            Failed connect errno.
     * @param int  $attempt          Zero-based attempt index.
     * @param bool $try_persistent   Passed by reference; cleared on limit errnos.
     * @param bool $stale_fast_tried Passed by reference; allows one fast retry on stale socket.
     */
    private function prepare_retry($errno, $attempt, &$try_persistent, &$stale_fast_tried) {
        if ($try_persistent && in_array($errno, self::LIMIT_ERRNOS, true)) {
            $try_persistent     = false;
            $this->sps_fallback = true;
        }
        $this->sps_retries++;
        if ($try_persistent && !$stale_fast_tried && in_array($errno, self::STALE_ERRNOS, true)) {
            $stale_fast_tried = true;
            return;
        }
        $base_ms = self::BACKOFF_MS[min($attempt, count(self::BACKOFF_MS) - 1)];
        usleep(SEOProStack_Db_Pacer::jitter_us($base_ms * 1000, (int) ($base_ms * 1800)));
    }

    /**
     * Complete WordPress database setup after connect succeeds.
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
     * Handle exhausted attempts and delegate final bail to core wpdb.
     *
     * @param bool  $allow_bail Whether core may bail.
     * @param int   $last_errno Last connect errno.
     * @param float $window     Sliding window length.
     * @param float $max_wait   Max wait.
     * @return bool
     */
    private function finish_failure($allow_bail, $last_errno, $window, $max_wait) {
        SEOProStack_Db_Pacer::note_event($this->sps_paced_ms, $this->sps_retries, $this->sps_fallback, true, $last_errno);
        if (!$allow_bail) {
            return false;
        }
        if ($this->sps_rate_limit > 0 && in_array($last_errno, self::TRANSIENT_ERRNOS, true)) {
            $this->sps_paced_ms += SEOProStack_Db_Pacer::acquire($this->sps_rate_limit, $window, $max_wait);
        }
        return $this->fallback_parent_connect(true);
    }

    /**
     * Call core wpdb::db_connect() with any leading 'p:' stripped.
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
     * @return array{0:string,1:int|null,2:string|null,3:bool}
     */
    private function resolve_host($raw_host) {
        $explicit  = 0 === strpos($raw_host, 'p:');
        $clean     = $explicit ? substr($raw_host, 2) : $raw_host;
        $host_data = $this->parse_db_host($clean);
        if (!is_array($host_data)) {
            return array($clean, null, null, $explicit);
        }
        $host   = (string) $host_data[0];
        $port   = null === $host_data[1] ? null : (int) $host_data[1];
        $socket = null === $host_data[2] ? null : (string) $host_data[2];
        if ((bool) $host_data[3] && extension_loaded('mysqlnd')) {
            $host = '[' . $host . ']';
        }
        return array($host, $port, $socket, $explicit);
    }

    /**
     * Extract non-zero errno after a failed mysqli_real_connect().
     *
     * @param mysqli $dbh Handle.
     * @return int
     */
    private static function read_connect_errno($dbh) {
        $errno = (int) $dbh->connect_errno;
        if (0 === $errno && function_exists('mysqli_connect_errno')) {
            $errno = (int) mysqli_connect_errno(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_connect_errno -- reads failed connect errno.
        }
        return $errno > 0 ? $errno : -1;
    }

    /** @return int Cached persistent mysqli links in this PHP worker. */
    private static function cached_plinks() {
        if (!function_exists('mysqli_get_links_stats')) {
            return 0;
        }
        // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_get_links_stats -- checks worker cached persistent links.
        $stats = mysqli_get_links_stats();
        return isset($stats['cached_plinks']) ? (int) $stats['cached_plinks'] : 0;
    }
}
