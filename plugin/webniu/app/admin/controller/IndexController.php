<?php

namespace plugin\webniu\app\admin\controller;

use plugin\webniu\app\common\Util;
use plugin\webniu\app\model\User;
use plugin\webniu\app\model\Admin;
use plugin\webniu\app\model\Plugin;
use plugin\webniu\app\model\Statistics;
use support\exception\BusinessException;
use support\Request;
use support\Response;
use think\db\Where;
use Throwable;
use Workerman\Worker;

class IndexController
{

    /**
     * 无需登录的方法
     * @var string[]
     */
    protected $noNeedLogin = ['index'];

    /**
     * 不需要鉴权的方法
     *
     * @var string[]
     */
    protected $noNeedAuth = [];

    /**
     * 后台主页
     * @param Request $request
     * @return Response
     * @throws BusinessException|Throwable
     */
    public function index(Request $request): Response
    {
        if (is_file(base_path('plugin/webniu/config/database.php'))) {
            statistics();
        }
        return public_view('admin/dist/index', [
            'confit_url' => '/webniu/admin/config',
            'worktab' => 'webniu'
        ]);
    }

    /**
     * 仪表板
     *
     * 整包结果缓存 60 秒，运行环境信息单独缓存 1 小时，
     * 近 15 天访问量由 15 次查询合并为 1 次。
     *
     * @param Request $request
     * @return Response
     * @throws Throwable
     */
    public function dashboard(Request $request): Response
    {
        $cacheFile = runtime_path() . '/dashboard_webniu.json';
        if (is_file($cacheFile) && time() - (int)filemtime($cacheFile) < 60) {
            $cached = json_decode((string)file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return json(['code' => 200, 'data' => $cached, 'msg' => 'ok']);
            }
        }

        $top_data = [];
        $top_data['version'] = $this->versionInfo();
        $top_data['user_num'] = User::count();
        $top_data['manage_num'] = Admin::count();
        $top_data['page_num'] = (int)Statistics::where('model', 'webniu')->sum('count');

        // 已安装插件：卡片数量与饼图同源，避免口径不一致
        $plugins = Plugin::where('installed', '1')->select('identifier', 'name')->get();
        $plugin_total = $plugins ? count($plugins) : 0;
        $top_data['plugin_num'] = $plugin_total;
        $top_data['plugin'] = [];
        if ($plugin_total > 0) {
            $sizes = $this->pluginSizes();
            $base = intval(100 / $plugin_total);
            $index = 0;
            foreach ($plugins as $val) {
                $index++;
                // 取整余数补给最后一项，保证百分比合计为 100
                $percent = $index === $plugin_total ? 100 - $base * ($plugin_total - 1) : $base;
                $bytes = (int)($sizes[$val->identifier] ?? 0);
                $top_data['plugin'][] = [
                    'value' => $percent,
                    'name' => $val->name,
                    'size' => $bytes,
                    'size_text' => $bytes > 0 ? Util::formatBytes($bytes) : '',
                ];
            }
        }

        // 近 15 天访问量：一次查询后按日期聚合补齐
        // 用 getRawOriginal 取数据库原始值，避免 Carbon 序列化按 UTC 转换导致日期偏移
        $rows = Statistics::where('model', 'webniu')
            ->where('created_at', '>=', date('Y-m-d 00:00:00', strtotime('-14 days')))
            ->get(['created_at', 'count']);
        $dayMap = [];
        foreach ($rows as $row) {
            $day = substr((string)$row->getRawOriginal('created_at'), 0, 10);
            $dayMap[$day] = ($dayMap[$day] ?? 0) + (int)$row->count;
        }
        $day15_series = [];
        $day15_labels = [];
        for ($i = 14; $i >= 0; $i--) {
            $date = date('Y-m-d', strtotime("-{$i} days"));
            $day15_series[] = $dayMap[$date] ?? 0;
            $day15_labels[] = substr($date, 5);
        }
        $top_data['day15_detail'] = [
            'series' => $day15_series,
            'labels' => $day15_labels,
        ];

        @file_put_contents($cacheFile, json_encode($top_data, JSON_UNESCAPED_UNICODE), LOCK_EX);

        return json(['code' => 200, 'data' => $top_data, 'msg' => 'ok']);
    }

    /**
     * 各应用目录体积
     *
     * 递归统计 plugin/<标识> 下文件字节数，结果缓存 1 小时，避免每次刷新都遍历磁盘。
     *
     * @return array<string, int>
     */
    protected function pluginSizes(): array
    {
        $cacheFile = runtime_path() . '/plugin_size_webniu.json';
        if (is_file($cacheFile) && time() - (int)filemtime($cacheFile) < 3600) {
            $cached = json_decode((string)file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $sizes = [];
        foreach (glob(base_path('plugin/*'), GLOB_ONLYDIR) ?: [] as $dir) {
            $sizes[basename($dir)] = $this->dirSize($dir);
        }
        @file_put_contents($cacheFile, json_encode($sizes), LOCK_EX);
        return $sizes;
    }

    /**
     * 递归统计目录字节数
     *
     * @param string $dir
     * @return int
     */
    protected function dirSize(string $dir): int
    {
        $total = 0;
        $items = @scandir($dir);
        if (!$items) {
            return 0;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $total += $this->dirSize($path);
            } elseif (is_file($path)) {
                $total += (int)@filesize($path);
            }
        }
        return $total;
    }

    /**
     * 运行环境信息
     *
     * 版本号基本不变，缓存 1 小时，避免重复解析 composer 包信息。
     *
     * @return array
     */
    private function versionInfo(): array
    {
        $cacheFile = runtime_path() . '/dashboard_version.json';
        if (is_file($cacheFile) && time() - (int)filemtime($cacheFile) < 3600) {
            $cached = json_decode((string)file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $version = Util::db()->select('select VERSION() as version');
        $info = [
            'php_version'       => PHP_VERSION,
            'workerman_version' => Worker::VERSION,
            'webman_version'    => Util::getPackageVersion('workerman/webman-framework'),
            'admin_version'     => config('plugin.webniu.app.version'),
            'mysql_version'     => $version[0]->version ?? 'unknown',
            'think_cache'       => Util::getPackageVersion('webman/think-cache'),
            'os'                => PHP_OS,
        ];
        @file_put_contents($cacheFile, json_encode($info, JSON_UNESCAPED_UNICODE), LOCK_EX);

        return $info;
    }
}
