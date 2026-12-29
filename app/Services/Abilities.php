<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Core\Auth;

/**
 * 核心能力总线：把“可被 AI / 自动化调用的操作”注册成带描述与 JSON Schema 的能力。
 *
 * 核心内置能力（如 content.get_blocks）在首次访问时自动注册；
 * 插件与主题通过 ExtensionContext::ability() 声明式注册，扩展停用时随来源一起清理。
 * MCP 工具与后台 AI 助手都调用 call()，共用同一套权限校验与实现。
 *
 * 定义字段：
 * - title / description：展示与模型可见的一句话说明
 * - group：分组（如“内容”）
 * - capability：所需账号能力（非空时 call() 会先校验）
 * - write：是否为写操作（供调用方决定是否需要确认、快照与审计）
 * - entity：写操作对应的快照实体（如 post）
 * - inputSchema：JSON Schema（type=object）
 * - handler：callable(array $args, array $context): array
 * - source：注册来源（core 或 plugin:名称 / theme:名称），由总线维护
 */
final class Abilities
{
    /** @var array<string, array<string, mixed>> 按注册顺序保存 */
    private static array $abilities = [];
    private static bool $coreLoaded = false;
    private static bool $loadingCore = false;

    public static function register(string $name, array $definition): void
    {
        self::ensureCore();
        if (!self::validName($name)) {
            throw new \InvalidArgumentException('能力名不合法：' . $name);
        }
        $title = trim((string) ($definition['title'] ?? ''));
        if ($title === '') {
            throw new \InvalidArgumentException('能力缺少标题：' . $name);
        }
        if (!isset($definition['handler']) || !is_callable($definition['handler'])) {
            throw new \InvalidArgumentException('能力缺少可调用的处理器：' . $name);
        }
        if (isset(self::$abilities[$name])) {
            throw new \InvalidArgumentException('能力已注册：' . $name);
        }
        $schema = $definition['inputSchema'] ?? null;
        self::$abilities[$name] = [
            'name' => $name,
            'title' => $title,
            'description' => trim((string) ($definition['description'] ?? '')) ?: $title,
            'group' => trim((string) ($definition['group'] ?? '')) ?: '通用',
            'capability' => trim((string) ($definition['capability'] ?? '')),
            'write' => (bool) ($definition['write'] ?? false),
            'entity' => trim((string) ($definition['entity'] ?? '')),
            'inputSchema' => is_array($schema) ? $schema : ['type' => 'object', 'properties' => []],
            'handler' => $definition['handler'],
            'source' => trim((string) ($definition['source'] ?? '')) ?: 'core',
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        self::ensureCore();
        return self::$abilities;
    }

    /** @return array<string, mixed>|null */
    public static function find(string $name): ?array
    {
        self::ensureCore();
        return self::$abilities[$name] ?? null;
    }

    public static function has(string $name): bool
    {
        return self::find($name) !== null;
    }

    /**
     * 调用能力。能力声明了 capability 时先校验当前账号权限；处理器返回值原样返回。
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $context 调用上下文（调用方、通道等，处理器可读取）
     * @return mixed
     */
    public static function call(string $name, array $args = [], array $context = []): mixed
    {
        $ability = self::find($name);
        if ($ability === null) {
            throw new \InvalidArgumentException('未知能力：' . $name);
        }
        $capability = (string) $ability['capability'];
        if ($capability !== '' && empty($context['authorized']) && !Auth::can($capability)) {
            throw new \DomainException('当前账号缺少能力 ' . $capability . '，无法执行此操作。', 403);
        }
        return ($ability['handler'])($args, $context);
    }

    /**
     * 供 MCP 工具列表与后台助手发现的描述（不含处理器）。
     *
     * @return list<array{name:string,title:string,description:string,group:string,capability:string,write:bool,entity:string,inputSchema:array<string,mixed>,source:string}>
     */
    public static function definitions(): array
    {
        $out = [];
        foreach (self::all() as $ability) {
            unset($ability['handler']);
            $out[] = $ability;
        }
        return $out;
    }

    /** 移除某个扩展来源注册的全部能力（插件停用 / 主题切换时调用）。 */
    public static function forgetSource(string $source): void
    {
        if ($source === '') {
            return;
        }
        foreach (self::$abilities as $name => $ability) {
            if ($ability['source'] === $source) {
                unset(self::$abilities[$name]);
            }
        }
    }

    /** 清空注册表（测试用）；核心能力会在下次访问时重新加载。 */
    public static function reset(): void
    {
        self::$abilities = [];
        self::$coreLoaded = false;
        self::$loadingCore = false;
    }

    private static function ensureCore(): void
    {
        if (self::$coreLoaded || self::$loadingCore) {
            return;
        }
        self::$loadingCore = true;
        try {
            Abilities\CoreAbilities::register();
            self::$coreLoaded = true;
        } finally {
            self::$loadingCore = false;
        }
    }

    private static function validName(string $name): bool
    {
        return strlen($name) <= 80 && preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*){1,3}$/', $name) === 1;
    }
}
