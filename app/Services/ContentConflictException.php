<?php

declare(strict_types=1);

namespace Pafish\Services;

/** 保存时 content_version 与库中不一致：内容已被他人或其它窗口修改（409）。 */
final class ContentConflictException extends \RuntimeException
{
    public function __construct(private readonly int $currentVersion, string $message = '内容已被其他人修改，请刷新页面后重试。')
    {
        parent::__construct($message, 409);
    }

    public function currentVersion(): int
    {
        return $this->currentVersion;
    }
}
