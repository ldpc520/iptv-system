<?php
/**
 * 脚本代理时效签名守卫（IPTV 管理系统 v1.3.11）
 *
 * 用法：把本文件和你的代理脚本（如触电 itouchtv.php）放同一目录，
 * 在代理脚本最开头加一行：
 *   require __DIR__ . '/timed-proxy-guard.php';
 * 之后无签名 / 签名不对 / 已过期的访问一律 403，不会执行后面的代理逻辑。
 *
 * 密钥（与 IPTV 系统共用同一把签名密钥）：优先读环境变量 TIMED_PROXY_SECRET；
 * 没有则读同目录 timed-proxy-key.php，该文件只写一行：
 *   <?php return '把 IPTV 后台「设置 → 防盗与代理」里显示的系统签名密钥填这里';
 * 密钥文件不要进仓库、不要打包外发。直接访问它只会执行 return、不输出内容；
 * 保险起见再在 Web 服务器里禁掉它（见后台设置页说明的 Nginx/Apache 规则）。
 * 后台轮换签名密钥后，记得同步更新这里的密钥，否则脚本地址会全部 403。
 *
 * 签名算法与 IPTV 系统 play.php 一致：HMAC-SHA256 覆盖除 sign 外的全部参数
 * （含 exp，参数排序后 http_build_query 拼接），改 id 等任何参数都会失效。
 */

if (!function_exists('timed_proxy_secret')) {
    function timed_proxy_secret(): string
    {
        $secret = getenv('TIMED_PROXY_SECRET') ?: '';
        if ($secret === '' && is_file(__DIR__ . '/timed-proxy-key.php')) {
            $secret = (string) require __DIR__ . '/timed-proxy-key.php';
        }
        if ($secret === '' && is_file(__DIR__ . '/timed-proxy-secret.php')) {
            $secret = (string) require __DIR__ . '/timed-proxy-secret.php';
        }
        return $secret;
    }
    // 给脚本自己生成带时效签名的地址用（如列表模式输出的每条频道地址，
    // 不签名的话点开会被守卫 403）。$ttlSeconds 默认 6 小时，与系统一致。
    function timed_proxy_signed_url(string $base, int $ttlSeconds = 21600): string
    {
        $parts = parse_url($base);
        if (!$parts) return $base;
        $params = [];
        if (!empty($parts['query'])) parse_str($parts['query'], $params);
        unset($params['exp'], $params['sign']);
        $params['exp'] = (string)(time() + $ttlSeconds);
        ksort($params);
        $params['sign'] = hash_hmac('sha256', http_build_query($params), timed_proxy_secret());
        $scheme = $parts['scheme'] ?? 'http';
        $host = $parts['host'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = $parts['path'] ?? '/';
        return $scheme . '://' . $host . $port . $path . '?' . http_build_query($params);
    }
}

(function () {
    $secret = timed_proxy_secret();
    if ($secret === '') {
        http_response_code(500);
        exit('timed proxy key not configured');
    }
    $exp = isset($_GET['exp']) ? (int)$_GET['exp'] : 0;
    $sign = isset($_GET['sign']) ? (string)$_GET['sign'] : '';
    $params = $_GET;
    unset($params['sign']);
    ksort($params);
    $expect = hash_hmac('sha256', http_build_query($params), $secret);
    if ($exp <= 0 || $exp < time() || !hash_equals($expect, $sign)) {
        http_response_code(403);
        exit('link expired or invalid');
    }
    // 校验通过，继续执行原代理脚本（生成 CDN 签名地址并跳转等）
})();
