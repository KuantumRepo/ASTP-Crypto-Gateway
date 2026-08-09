<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- webhook rate limiter.
 *
 * DELIBERATELY DOES NOT USE THE DATABASE.
 *
 * The whole point of a rate limit on this endpoint is to make flooding it
 * cheap for us and useless for the attacker. A limiter that reads a table has
 * already paid the cost the limiter exists to avoid: it turns one unauthenticated
 * packet into one query, which is the amplification an attacker wants. So the
 * counter lives on the filesystem and the check completes before the add-on
 * opens a database connection at all.
 *
 * Fixed window rather than sliding: a sliding window needs the timestamp of
 * every hit, which is unbounded memory per key under exactly the flood this is
 * meant to survive. A fixed window costs two integers per key. The cost is the
 * usual boundary burst -- up to 2x the limit across a window edge -- which is
 * acceptable here because the limit exists to stop floods, not to meter a
 * paying API.
 *
 * State is one file per key, holding "<window_start> <count>", mutated under
 * an exclusive flock so concurrent workers cannot lose increments.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Crypto_ratelimit
{
    /** @var string Directory holding the counter files. */
    private $dir;

    /** @var int Requests permitted per window, per key. */
    private $limit;

    /** @var int Window length in seconds. */
    private $window;

    /**
     * @param array $params  dir, limit, window -- all optional.
     */
    public function __construct($params = array())
    {
        $params = is_array($params) ? $params : array();

        $this->dir = isset($params['dir'])
            ? (string) $params['dir']
            : rtrim(sys_get_temp_dir(), '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'astpp_crypto_ratelimit';

        // 120/minute is far above anything a processor retrying deliveries will
        // produce, and far below what a flood needs to be effective.
        $this->limit  = isset($params['limit'])  ? (int) $params['limit']  : 120;
        $this->window = isset($params['window']) ? (int) $params['window'] : 60;

        if ($this->limit < 1) {
            $this->limit = 1;
        }
        if ($this->window < 1) {
            $this->window = 1;
        }
    }

    /**
     * Consume one unit against $key.
     *
     * FAILS OPEN. If the counter directory cannot be created or the file
     * cannot be locked, this returns TRUE. A broken limiter must not take the
     * payment endpoint offline: the signature check is the security boundary,
     * the rate limit is a cost control. Failing closed here would convert a
     * full disk into "no customer can ever be credited again".
     *
     * @param  string $key  Caller-chosen identity, typically the client IP.
     * @return bool   TRUE when the request may proceed.
     */
    public function allow($key)
    {
        $path = $this->_path($key);
        if ($path === null) {
            return true;
        }

        $fh = @fopen($path, 'c+');
        if ($fh === false) {
            return true;
        }

        $allowed = true;

        if (@flock($fh, LOCK_EX)) {
            $now   = time();
            $raw   = stream_get_contents($fh);
            $parts = explode(' ', trim((string) $raw));

            $start = isset($parts[0]) ? (int) $parts[0] : 0;
            $count = isset($parts[1]) ? (int) $parts[1] : 0;

            // A window that has run out, or a file we cannot make sense of,
            // starts a fresh window.
            if ($start <= 0 || ($now - $start) >= $this->window) {
                $start = $now;
                $count = 0;
            }

            $count++;
            $allowed = ($count <= $this->limit);

            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, $start . ' ' . $count);
            fflush($fh);
            flock($fh, LOCK_UN);
        }

        fclose($fh);

        return $allowed;
    }

    /**
     * Counter file for $key. Returns NULL when the directory is unusable, which
     * the caller turns into fail-open.
     */
    private function _path($key)
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            return null;
        }

        // Hashed so an attacker-supplied key can never escape the directory or
        // collide with a path separator.
        return $this->dir . DIRECTORY_SEPARATOR . sha1((string) $key) . '.rl';
    }

    /** Test support: forget every counter. Never called by the webhook path. */
    public function reset_all()
    {
        if (!is_dir($this->dir)) {
            return;
        }
        foreach ((array) glob($this->dir . DIRECTORY_SEPARATOR . '*.rl') as $f) {
            @unlink($f);
        }
    }
}
