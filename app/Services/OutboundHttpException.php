<?php

declare(strict_types=1);

namespace Pafish\Services;

/** 不向调用方回显可能包含地址或凭据的 cURL 原始错误。 */
final class OutboundHttpException extends \RuntimeException
{
    public function __construct(public readonly int $curlCode)
    {
        $message = match ($curlCode) {
            5, 6 => '域名解析失败，请检查服务器 DNS',
            7 => '无法建立连接，请检查服务器出站网络',
            18, 52, 55, 56 => '连接中断或响应不完整',
            23 => '响应超出允许的大小',
            28 => '请求超时，请检查服务器网络',
            35 => 'TLS 握手失败',
            51, 60 => '证书验证失败，请检查服务器时间和 CA 证书链',
            77 => '无法读取 CA 证书，请检查 PHP 的 curl.cainfo 配置',
            16, 92 => 'HTTP/2 连接异常',
            default => '网络请求失败',
        };
        parent::__construct($message . '（cURL ' . $curlCode . '）');
    }

    public function isTransient(): bool
    {
        return in_array($this->curlCode, [5, 6, 7, 16, 18, 28, 52, 55, 56, 92], true);
    }
}
