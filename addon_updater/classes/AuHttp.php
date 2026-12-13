<?php
/**
 * Addon Updater — HTTPS downloads with tight limits.
 *
 * Only https, only public hosts (no localhost / private networks, so an
 * address entered in the backend cannot be used to probe the server's own
 * network), short timeouts, size limit, redirects only to https.
 */
defined('WB_PATH') or die('No direct access');

class AuHttp
{
    const UA = 'WBCE-AddonUpdater/0.1 (+https://wbce.org)';

    public static function available()
    {
        return function_exists('curl_init');
    }

    /** Is $url an https address of a public host? Returns error text or ''. */
    public static function checkUrl($url)
    {
        if (!is_string($url) || strlen($url) > 500 || !preg_match('~^https://~i', $url)) {
            return 'only https:// addresses are allowed';
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return 'invalid address';
        }
        $ips = @gethostbynamel($host);
        if (!$ips) {
            return 'host not found';
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return 'host is not public';
            }
        }
        return '';
    }

    /**
     * GET $url. With $toFile the body is written there instead of returned.
     * @return array{code:int, body:string, error:string, type:string}
     */
    public static function get($url, $maxBytes = 2097152, $toFile = null, array $headers = array(), $timeout = 15)
    {
        $out = array('code' => 0, 'body' => '', 'error' => '', 'type' => '');
        if (!self::available()) {
            $out['error'] = 'PHP extension curl missing';
            return $out;
        }
        $err = self::checkUrl($url);
        if ($err !== '') {
            $out['error'] = $err;
            return $out;
        }

        $fh = null;
        if ($toFile !== null) {
            $fh = @fopen($toFile, 'wb');
            if (!$fh) {
                $out['error'] = 'cannot write temporary file';
                return $out;
            }
        }
        $size = 0;
        $body = '';
        $tooBig = false;

        $ch = curl_init($url);
        $opts = array(
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => self::UA,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_ENCODING       => '',
            CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$size, &$body, &$tooBig, $fh, $maxBytes) {
                $len = strlen($chunk);
                $size += $len;
                if ($size > $maxBytes) {
                    $tooBig = true;
                    return 0;          // abort transfer
                }
                if ($fh) {
                    fwrite($fh, $chunk);
                } else {
                    $body .= $chunk;
                }
                return $len;
            },
        );
        if (defined('CURLOPT_PROTOCOLS')) {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $out['code'] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $out['type'] = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        if ($ok === false) {
            $out['error'] = $tooBig ? 'file too large' : ('download failed: ' . curl_error($ch));
        } elseif ($out['code'] !== 200) {
            $out['error'] = 'HTTP ' . $out['code'];
        }
        curl_close($ch);
        if ($fh) {
            fclose($fh);
        }
        $out['body'] = $body;
        return $out;
    }

    /** GET and decode JSON (GitHub API). @return array{0:?array,1:string} */
    public static function getJson($url)
    {
        $r = self::get($url, 1048576, null, array('Accept: application/vnd.github+json'));
        if ($r['error'] !== '') {
            return array(null, $r['error']);
        }
        $data = json_decode($r['body'], true);
        return is_array($data) ? array($data, '') : array(null, 'invalid JSON');
    }

    /** Temporary file inside WBCE's own temp folder (open_basedir safe). */
    public static function tempFile()
    {
        $dir = WB_PATH . '/temp/addon_updater';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
            @file_put_contents($dir . '/index.php', "<?php\nheader('Location: ../../index.php');\n");
        }
        return $dir . '/dl_' . bin2hex(random_bytes(6)) . '.zip';
    }
}
