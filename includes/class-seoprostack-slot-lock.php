<?php
/**
 * Shared per-UID file-lock slots for background tasks across installs on one
 * hosting account (used by Keep pages cached and LiteSpeed Cache's crawler).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 * SPDX-FileCopyrightText: 2026 Marcus Quinn
 * Additional terms (GPL-3.0 section 7(b)): SEOPROSTACK-ATTRIBUTION.txt
 * Provenance: wpas-5149fc42f5cbc37c. Copies, even of part, keep these lines.
 *
 * @package SEOProStack
 */

if (!defined('ABSPATH')) {
    exit;
}

final class SEOProStack_Slot_Lock {

    /**
     * Open lock file handles held by this request, keyed by lock prefix.
     *
     * @var array<string, resource>
     */
    private static $handles = array();

    /**
     * Whether this request already holds a slot for the given prefix.
     *
     * @param string $prefix Lock file name prefix.
     * @return bool
     */
    public static function has($prefix) {
        return isset(self::$handles[$prefix]);
    }

    /**
     * Take one of the hosting account's slots without waiting. A slot is a
     * lock on a file in the system's temporary folder named with the system
     * user's ID, so every install of that user shares the same slots; under
     * CloudLinux's CageFS that folder is the account's own. The system
     * releases the lock when the process ends, even if PHP stops mid-run.
     * Only a slot another process holds counts as taken: where no lock file
     * can be opened or locked (a file system without locks), callers go on.
     *
     * @param string $prefix Lock file name prefix (e.g. seoprostack-fill).
     * @param int    $slots  Maximum concurrent slots; values below 1 disable locking.
     * @return bool Whether this process may proceed.
     */
    public static function take($prefix, $slots) {
        $slots = (int) $slots;
        if ($slots < 1 || isset(self::$handles[$prefix])) {
            return true;
        }
        $user = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        $dir  = untrailingslashit(sys_get_temp_dir());
        if (!self::may_use($dir)) {
            return true;
        }
        $busy = false;
        for ($i = 1; $i <= $slots; $i++) {
            $file = self::open_slot($dir, $dir . '/' . $prefix . '-' . $user . '-' . $i . '.lock');
            if (!$file) {
                continue;
            }
            $held = 0;
            if (flock($file, LOCK_EX | LOCK_NB, $held)) {
                self::$handles[$prefix] = $file;
                return true;
            }
            $busy = $busy || (bool) $held;
            fclose($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }
        return !$busy;
    }

    /**
     * Release the slot held for the given prefix, if any.
     *
     * @param string $prefix Lock file name prefix.
     */
    public static function release($prefix) {
        if (!isset(self::$handles[$prefix])) {
            return;
        }
        flock(self::$handles[$prefix], LOCK_UN);
        fclose(self::$handles[$prefix]); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        unset(self::$handles[$prefix]);
    }

    /**
     * Open one slot's lock file, created if missing.
     *
     * @param string $dir  Its folder.
     * @param string $path The file.
     * @return resource|false
     */
    private static function open_slot($dir, $path) {
        if (file_exists($path) ? !is_writable($path) : !is_writable($dir)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- a lock file, as fopen() below.
            return false;
        }
        return fopen($path, 'c'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a lock between the account's sites.
    }

    /**
     * Whether PHP may open files in this folder: some hosts limit it to the
     * site's own (open_basedir), where checking the folder at all would log
     * a warning.
     *
     * @param string $dir Folder, without a trailing slash.
     * @return bool
     */
    private static function may_use($dir) {
        $allowed = (string) ini_get('open_basedir');
        if ('' === $allowed) {
            return true;
        }
        foreach (explode(PATH_SEPARATOR, $allowed) as $path) {
            $path = untrailingslashit($path);
            if ('' !== $path && 0 === strpos($dir . '/', $path . '/')) {
                return true;
            }
        }
        return false;
    }
}
