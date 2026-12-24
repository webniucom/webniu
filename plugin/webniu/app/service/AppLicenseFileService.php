<?php

namespace plugin\webniu\app\service;

use plugin\webniu\app\common\Util;
use plugin\webniu\app\model\Plugin;

/**
 * 应用授权文件同步服务
 *
 * 只负责从应用商城拉取授权令牌并落盘为静态 JSON 文件，不参与任何业务接口鉴权，
 * 也不在基座侧校验签名（密钥仅保留在商城服务端）。
 * 文件为合法 JSON：{"token":"base64url(payload).base64url(hmac)"}，
 * 不直接暴露明文授权字段；按应用落在 plugin/<identifier>/public/license.json，
 * 前端通过 /app/<identifier>/license.json 读取并做到期提示。
 * 付费/周期应用的令牌由商城签发；无商城授权的已安装应用由基座补发永久占位令牌，
 * 保证每个已安装应用都有授权文件、前端读取不出现 404。
 * 令牌 payload.site 绑定站点指纹，基座与前端均按本机指纹校验，防止授权文件跨站点拷贝。
 */
class AppLicenseFileService
{
    /**
     * 默认同步节流（秒）
     */
    const THROTTLE_SECONDS = 60;

    /**
     * 默认提前提醒天数（商城 payload 未带时使用）
     */
    const NOTIFY_DAYS = 7;

    /**
     * 指定应用的授权文件路径（随应用目录走）
     */
    public static function licenseFilePath(string $identifier): string
    {
        return base_path('plugin/' . $identifier . '/public/license.json');
    }

    /**
     * 旧版基座集中存放目录（仅用于清理历史遗留文件）
     */
    public static function legacyLicenseDir(): string
    {
        return base_path('plugin/webniu/public/license');
    }

    /**
     * 本机站点指纹（安装时生成并注册到应用商城）
     */
    public static function localFingerprint(): string
    {
        $setting = function_exists('options') ? (options('systemSetting')['systemSetting'] ?? []) : [];
        return trim((string)($setting['fingerprint'] ?? ''));
    }

    /**
     * 授权 payload 是否属于本机站点
     */
    protected static function matchesLocalSite(?array $payload): bool
    {
        if ($payload === null) {
            return false;
        }
        $local = self::localFingerprint();
        if ($local === '') {
            return true;
        }
        return trim((string)($payload['site'] ?? '')) === $local;
    }

    /**
     * 从商城同步授权令牌文件
     *
     * @param array|null $identifiers 指定插件标识，null 表示全部已授权应用
     * @param bool       $force       是否跳过节流
     * @return array{synced:int,items:array,error:string}
     */
    public static function sync(?array $identifiers = null, bool $force = false): array
    {
        if (!$force && self::isThrottled()) {
            return ['synced' => 0, 'items' => [], 'error' => ''];
        }

        $form = [];
        if ($identifiers) {
            $clean = array_values(array_filter(array_map(function ($item) {
                return preg_match('/^[a-zA-Z0-9_]+$/', (string)$item) ? (string)$item : '';
            }, $identifiers)));
            if ($clean) {
                $form['apps'] = $clean;
            }
        }

        try {
            $client   = Util::httpClient();
            $response = $client->post('/api/v1/license/token', $form ? ['form_params' => $form] : []);
            $json     = json_decode($response->getBody()->getContents(), true);
            if (($json['code'] ?? 0) != 200 || !is_array($json['data']['items'] ?? null)) {
                return ['synced' => 0, 'items' => [], 'error' => (string)($json['msg'] ?? '授权服务返回异常')];
            }
        } catch (\Throwable $e) {
            return ['synced' => 0, 'items' => [], 'error' => $e->getMessage()];
        }

        $synced   = 0;
        $items    = [];
        $licensed = [];
        foreach ($json['data']['items'] as $item) {
            $app   = (string)($item['app'] ?? '');
            $token = (string)($item['token'] ?? '');
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $app) || $token === '') {
                continue;
            }
            $content = self::tokenToFileJson($token);
            if ($content === null) {
                continue;
            }
            $payload = self::readLicenseJson($content);
            if (!self::matchesLocalSite($payload) || (string)($payload['app'] ?? '') !== $app) {
                continue;
            }
            $path = self::licenseFilePath($app);
            $dir  = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                continue;
            }
            $tmp = $path . '.tmp.' . getmypid();
            if (@file_put_contents($tmp, $content, LOCK_EX) !== false && @rename($tmp, $path)) {
                $synced++;
            } else {
                @unlink($tmp);
                continue;
            }
            $licensed[$app] = true;
            $items[] = [
                'app'       => $app,
                'status'    => (string)($item['status'] ?? ''),
                'end_time'  => $item['end_time'] ?? null,
                'days_left' => $item['days_left'] ?? null,
                'renew_url' => (string)($item['renew_url'] ?? ''),
            ];
        }

        // 为没有商城授权记录的已安装应用补发永久占位令牌，避免前端读取 404
        $placeholders = self::fillInstalledPlaceholders($licensed);
        self::markSynced($items, $placeholders);
        return ['synced' => $synced, 'items' => $items, 'error' => ''];
    }

    /**
     * 读取本地授权文件状态列表（供后台展示）
     */
    public static function status(): array
    {
        $list = [];
        foreach (glob(base_path('plugin/*/public/license.json') ?: []) as $file) {
            $content = @file_get_contents($file);
            $payload = is_string($content) ? self::readFile($content) : null;
            if ($payload === null) {
                continue;
            }
            $endTime = $payload['end_time'] ?? null;
            $endTs   = $endTime ? strtotime((string)$endTime) : null;
            $left    = $endTs ? (int)ceil(($endTs - time()) / 86400) : null;
            $revoked = !empty($payload['revoked']);
            $days    = max(1, (int)($payload['notify_days'] ?? self::NOTIFY_DAYS));
            $status  = 'perpetual';
            if ($revoked || ($left !== null && $left <= 0)) {
                $status = 'expired';
            } elseif ($left !== null && $left <= $days) {
                $status = 'expiring';
            }
            $list[] = [
                'app'       => (string)($payload['app'] ?? basename($file, '.json')),
                'status'    => $status,
                'start_time' => $payload['start_time'] ?? null,
                'end_time'  => $endTime,
                'days_left' => $left,
                'notify_days' => $days,
                'renew_url' => (string)($payload['renew_url'] ?? ''),
            ];
        }
        usort($list, fn($a, $b) => strcmp($a['app'], $b['app']));
        return $list;
    }

    /**
     * 解码令牌 payload（基座不验签，密钥仅保留在商城服务端）
     */
    public static function parseToken(string $token): ?array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2 || $parts[0] === '') {
            return null;
        }
        $json = self::decode($parts[0]);
        if ($json === null) {
            return null;
        }
        $payload = json_decode($json, true);
        return is_array($payload) ? $payload : null;
    }

    /**
     * 将商城令牌包装为落盘 JSON 文件内容
     *
     * 仅保留合法 JSON 外壳，令牌本身不解密、不展开明文 payload。
     */
    public static function tokenToFileJson(string $token): ?string
    {
        $token = trim($token);
        if (self::parseToken($token) === null) {
            return null;
        }
        return json_encode(['token' => $token], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /**
     * 读取授权 JSON 文件并返回 payload
     */
    public static function readLicenseJson(string $content): ?array
    {
        $data = json_decode($content, true);
        if (!is_array($data)) {
            return null;
        }
        $token = $data['token'] ?? '';
        return is_string($token) ? self::parseToken($token) : null;
    }

    /**
     * 读取授权文件内容（兼容旧版纯令牌字符串）
     */
    public static function readFile(string $content): ?array
    {
        $text = trim($content);
        if ($text === '') {
            return null;
        }
        $payload = $text[0] === '{' ? self::readLicenseJson($text) : self::parseToken($text);
        return self::matchesLocalSite($payload) ? $payload : null;
    }

    /**
     * 为无商城授权的已安装应用补发永久占位令牌
     *
     * 只补当前没有有效授权文件的应用，绝不覆盖商城已签发的令牌（含已过期令牌）。
     *
     * @param array $licensed 本次商城已签发令牌的应用标识
     * @return array 本次补发占位令牌的应用标识
     */
    protected static function fillInstalledPlaceholders(array $licensed): array
    {
        $created = [];
        try {
            $plugins = Plugin::where('installed', 1)->get();
        } catch (\Throwable $e) {
            return $created;
        }
        foreach ($plugins as $plugin) {
            $app = (string)($plugin->identifier ?? '');
            if ($app === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $app) || isset($licensed[$app])) {
                continue;
            }
            $path = self::licenseFilePath($app);
            if (is_file($path) && self::readFile((string)@file_get_contents($path)) !== null) {
                continue;
            }
            $content = self::tokenToFileJson(self::buildPerpetualToken($app, (string)($plugin->name ?? $app)));
            if ($content === null) {
                continue;
            }
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                continue;
            }
            $tmp = $path . '.tmp.' . getmypid();
            if (@file_put_contents($tmp, $content, LOCK_EX) !== false && @rename($tmp, $path)) {
                $created[] = $app;
            } else {
                @unlink($tmp);
            }
        }
        return $created;
    }

    /**
     * 生成永久占位令牌（无商城授权记录的应用使用，签名段留空占位）
     */
    protected static function buildPerpetualToken(string $app, string $appName): string
    {
        $payload = [
            'v'             => 1,
            'app'           => $app,
            'app_name'      => $appName !== '' ? $appName : $app,
            'site'          => self::localFingerprint(),
            'start_time'    => date('Y-m-d H:i:s'),
            'end_time'      => null,
            'duration_days' => 0,
            'notify_days'   => self::NOTIFY_DAYS,
            'revoked'       => 0,
            'iat'           => time(),
            'jti'           => random_string(16),
            'renew_url'     => '',
        ];
        return self::encode(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '.unsigned';
    }

    /**
     * base64url 编码
     */
    protected static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * 节流判断（跨 worker 共享）
     *
     * 时间未到且上次同步的授权文件都还在时才跳过；
     * 若本地文件被删除或损坏，立即放行重新补写。
     */
    protected static function isThrottled(): bool
    {
        $file  = runtime_path() . '/license_last_sync';
        $raw   = is_file($file) ? @file_get_contents($file) : '';
        $state = json_decode((string)$raw, true);
        if (!is_array($state)) {
            $state = ['at' => (int)$raw, 'apps' => []];
        }
        $at = (int)($state['at'] ?? 0);
        if ($at <= 0 || (time() - $at) >= self::THROTTLE_SECONDS) {
            return false;
        }
        $apps = $state['apps'] ?? [];
        if (!is_array($apps)) {
            $apps = [];
        }
        foreach ($apps as $app) {
            $app = (string)$app;
            if ($app === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $app)) {
                continue;
            }
            $path = self::licenseFilePath($app);
            if (!is_file($path) || self::readFile((string)@file_get_contents($path)) === null) {
                return false;
            }
        }
        return true;
    }

    /**
     * 记录本次同步时间与已落盘应用列表
     */
    protected static function markSynced(array $items = [], array $placeholders = []): void
    {
        $dir = runtime_path();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $apps = array_values(array_map(fn($item) => (string)($item['app'] ?? ''), $items));
        $state = [
            'at'   => time(),
            'apps' => array_values(array_unique(array_merge($apps, $placeholders))),
        ];
        @file_put_contents($dir . '/license_last_sync', json_encode($state), LOCK_EX);
    }

    /**
     * base64url 解码
     */
    protected static function decode(string $data): ?string
    {
        $raw = base64_decode(strtr($data, '-_', '+/'), true);
        return $raw === false ? null : $raw;
    }
}
