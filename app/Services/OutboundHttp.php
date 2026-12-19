<?php

declare(strict_types=1);

namespace Pafish\Services;

/** 受控服务端 HTTP 出站网关：仅 http(s)，拒绝内网地址；GET 下载安全跟随有限次重定向。 */
final class OutboundHttp
{
    public static function get(string $url, int $maxBytes = 512000, array $headers = [], int $timeout = 20): string
    {
        $result = self::fetch($url, $maxBytes, $headers, $timeout);
        if ($result['status'] < 200 || $result['status'] >= 300) {
            throw new \RuntimeException('目标返回 HTTP ' . $result['status']);
        }
        return $result['body'];
    }

    /**
     * 与 get() 相同的安全校验与重定向处理，但返回状态码和响应头而不因非 2xx 抛错。
     *
     * ETag 条件请求要靠它：304 Not Modified 不是失败，而是一次成功的「没变」应答。
     *
     * @return array{status:int, body:string, headers:array<string,string>}
     */
    public static function fetch(string $url, int $maxBytes = 512000, array $headers = [], int $timeout = 20): array
    {
        $currentUrl = trim($url);
        $initialOrigin = self::origin($currentUrl);
        for ($redirect = 0; $redirect <= 3; $redirect++) {
            $requestHeaders = self::origin($currentUrl) === $initialOrigin
                ? $headers
                : array_values(array_filter($headers, static fn ($header): bool => stripos((string) $header, 'Authorization:') !== 0));
            $result = self::request('GET', $currentUrl, '', $requestHeaders, $maxBytes, $timeout, true);
            $status = (int) ($result['status'] ?? 0);
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if ($redirect >= 3) {
                    throw new \RuntimeException('目标重定向次数过多');
                }
                $location = (string) ($result['headers']['location'] ?? '');
                if ($location === '') {
                    throw new \RuntimeException('目标重定向缺少地址');
                }
                $currentUrl = self::resolveRedirectUrl($currentUrl, $location);
                continue;
            }
            return [
                'status' => $status,
                'body' => (string) ($result['body'] ?? ''),
                'headers' => (array) ($result['headers'] ?? []),
            ];
        }
        throw new \RuntimeException('目标重定向失败');
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) return '';
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        return $scheme . '://' . $host . ':' . $port;
    }

    /**
     * 受控 HTTP 请求。调用方可检查 HTTP 状态码；网络错误仍抛出异常。
     * @param string|array<string,mixed> $body
     * @param callable(string):void|null $onChunk Optional response-body callback, useful for SSE.
     * @return array{status:int,body:string,headers?:array<string,string>}
     */
    public static function request(
        string $method,
        string $url,
        string|array $body = '',
        array $headers = [],
        int $maxBytes = 512000,
        int $timeout = 20,
        bool $captureHeaders = false,
        ?callable $onChunk = null,
    ): array {
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('只支持公开的 http/https 地址');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1 || $port > 65535) {
            throw new \RuntimeException('URL 端口不合法');
        }
        $method = strtoupper(trim($method));
        if (!preg_match('/^[A-Z]{1,12}$/', $method)) {
            throw new \RuntimeException('HTTP 方法不合法');
        }
        if ($maxBytes < 1 || $maxBytes > 16 * 1024 * 1024) {
            throw new \RuntimeException('响应大小限制不合法');
        }
        $timeout = max(1, min($timeout, 60));
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : self::resolve($host);
        if ($ips === []) {
            throw new OutboundHttpException(6);
        }
        foreach ($ips as $ip) {
            if (self::isPrivate($ip)) {
                throw new \RuntimeException('目标地址不允许访问内网或本机');
            }
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('服务器未启用 cURL');
        }
        $ch = curl_init(trim($url));
        $buffer = '';
        $responseHeaders = [];
        $curlHeaders = array_values(array_filter(array_map(static function ($header): string {
            $header = (string) $header;
            if (str_contains($header, "\r") || str_contains($header, "\n")) {
                throw new \RuntimeException('请求头不合法');
            }
            return $header;
        }, $headers), static fn(string $header): bool => $header !== ''));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'pafish-extension-fetch/1.0',
            CURLOPT_HTTPHEADER => array_merge(['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.1'], $curlHeaders),
            CURLOPT_RESOLVE => self::resolveEntries($host, $port, $ips),
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$buffer, $maxBytes, $onChunk): int {
                if (strlen($buffer) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $buffer .= $chunk;
                if ($onChunk !== null) {
                    $onChunk($chunk);
                }
                return strlen($chunk);
            },
        ]);
        $caBundle = self::caBundle();
        if ($caBundle !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
        } elseif (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')
            && !ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        if ($captureHeaders) {
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($curl, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $value = trim($line);
                if (preg_match('/^([^:\s]+):\s*(.*?)\s*$/', $value, $match) === 1) {
                    $responseHeaders[strtolower($match[1])] = $match[2];
                }
                return $length;
            });
        }
        if ($body !== '' || !in_array($method, ['GET', 'HEAD'], true)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = (string) curl_error($ch);
        if ($ok === false || $error !== '') {
            throw new OutboundHttpException(curl_errno($ch));
        }
        $result = ['status' => $status, 'body' => $buffer];
        if ($captureHeaders) {
            $result['headers'] = $responseHeaders;
        }
        return $result;
    }

    /** 将 Location 解析为下一跳绝对 URL；每一跳会重新走公网地址校验。 */
    private static function resolveRedirectUrl(string $base, string $location): string
    {
        $location = trim($location);
        if (strlen($location) > 2048 || str_contains($location, "\r") || str_contains($location, "\n")) {
            throw new \RuntimeException('重定向地址不合法');
        }
        $target = parse_url($location);
        if (is_array($target) && isset($target['scheme'])) {
            $scheme = strtolower((string) $target['scheme']);
            if (!in_array($scheme, ['http', 'https'], true)) {
                throw new \RuntimeException('重定向协议不受支持');
            }
            $baseScheme = strtolower((string) (parse_url($base)['scheme'] ?? ''));
            if ($baseScheme === 'https' && $scheme !== 'https') {
                throw new \RuntimeException('不允许从 HTTPS 降级到 HTTP');
            }
            return $location;
        }
        $baseParts = parse_url($base);
        if (!is_array($baseParts) || (string) ($baseParts['host'] ?? '') === '') {
            throw new \RuntimeException('重定向基址不合法');
        }
        $scheme = strtolower((string) ($baseParts['scheme'] ?? ''));
        $authority = $scheme . '://' . $baseParts['host'];
        if (isset($baseParts['port'])) {
            $authority .= ':' . (int) $baseParts['port'];
        }
        $parts = parse_url($location);
        if ($location === '' || $location[0] === '#') {
            $path = (string) ($baseParts['path'] ?? '/');
            $query = isset($baseParts['query']) ? '?' . $baseParts['query'] : '';
        } elseif ($location[0] === '/') {
            $path = (string) ($parts['path'] ?? '/');
            $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        } else {
            $basePath = (string) ($baseParts['path'] ?? '/');
            $dir = rtrim(str_replace('\\', '/', dirname($basePath)), '/');
            $path = ($dir === '' ? '' : $dir) . '/' . ltrim((string) ($parts['path'] ?? $location), '/');
            $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        }
        return $authority . '/' . ltrim($path, '/') . $query;
    }

    /**
     * 证书链文件路径。
     *
     * Windows 上的 PHP 常把 curl.cainfo / openssl.cafile 留空，而 curl 自带的默认路径
     * （C:\Program Files\Common Files\SSL\cert.pem）往往不存在，结果是所有 HTTPS 请求
     * 都以 "SSL certificate problem" 失败。这里按顺序探测可用证书链，找不到就返回 null，
     * 由调用方使用系统信任库或 cURL 默认值。
     */
    private static function caBundle(): ?string
    {
        static $resolved = false;
        static $path = null;
        if ($resolved) {
            return $path;
        }
        $resolved = true;

        $candidates = [];
        $ini = (string) ini_get('curl.cainfo');
        if ($ini !== '') {
            $candidates[] = $ini;
        }
        $ini = (string) ini_get('openssl.cafile');
        if ($ini !== '') {
            $candidates[] = $ini;
        }

        $home = (string) (getenv('USERPROFILE') ?: getenv('HOME') ?: '');
        if ($home !== '') {
            $candidates[] = rtrim(str_replace('\\', '/', $home), '/') . '/.cacert.pem';
        }
        // 项目内自带的一份（runtime/ 已被 gitignore，不会进仓库）
        if (defined('PAFISH_ROOT')) {
            $candidates[] = rtrim((string) PAFISH_ROOT, '/\\') . '/runtime/cacert.pem';
        }
        $candidates[] = 'C:/Program Files/Common Files/SSL/cert.pem';

        foreach ($candidates as $candidate) {
            // These optional fallbacks may be outside PHP-FPM's open_basedir.
            // A failed probe is expected; keep it out of the PHP error log.
            if (@is_file($candidate) && @is_readable($candidate)) {
                $path = $candidate;
                return $path;
            }
        }
        return null;
    }

    /** Resolve all A/AAAA answers once so CURLOPT_RESOLVE pins the request. */
    private static function resolve(string $host): array
    {
        $ips = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
            foreach ($records as $record) {
                $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
                if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $ips[] = $ip;
                }
            }
        }
        if ($ips === []) {
            $ips = gethostbynamel($host) ?: [];
        }
        return array_values(array_unique($ips));
    }

    /** @param string[] $ips @return string[] */
    private static function resolveEntries(string $host, int $port, array $ips): array
    {
        // 同一 host:port 的多条规则会相互覆盖，将已校验的候选地址合并到一条规则。
        $addresses = [];
        foreach ($ips as $ip) {
            if (!str_contains($ip, ':')) $addresses[] = $ip;
        }
        if ((curl_version()['features'] & CURL_VERSION_IPV6) || $addresses === []) {
            foreach ($ips as $ip) {
                if (str_contains($ip, ':')) $addresses[] = '[' . $ip . ']';
            }
        }
        if (curl_version()['version_number'] < 0x073B00) {
            $addresses = array_slice($addresses, 0, 1);
        }
        return [$host . ':' . $port . ':' . implode(',', $addresses)];
    }

    private static function isPrivate(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
